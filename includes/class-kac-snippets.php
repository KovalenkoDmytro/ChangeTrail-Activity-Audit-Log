<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Logs code snippet plugins: snippets created, changed (with a diff of the code), activated, deactivated,
 * trashed, restored and deleted, plus the plugins' own settings and site-wide header/footer code.
 *
 * Supported: Code Snippets (table {prefix}snippets), WPCode / Insert Headers and Footers by WPCode (post type
 * "wpcode" and the ihaf_insert_* options), the legacy Insert Headers and Footers options, Header Footer Code
 * Manager (table {prefix}hfcm_scripts) and Simple Custom CSS and JS (post type "custom-css-js").
 *
 * An integration is loaded only while its plugin is active. Each snippet touched in a request is read once
 * before the first change (from the plugin's own "before save" hook where there is one, else from the post,
 * meta or table write) and once more at the end of the request, and the two states are compared. This catches
 * every way a snippet changes – edit screen, list toggles, bulk actions, REST, imports, WP-CLI – and gives true
 * before/after values even where the plugin's hooks do not pass the old snippet.
 */
final class Kovalenko_Admin_Change_Audit_Snippets
{
    public const SOURCE_CODE_SNIPPETS = 'code_snippets';
    public const SOURCE_WPCODE = 'wpcode';
    public const SOURCE_IHAF = 'ihaf';
    public const SOURCE_HFCM = 'hfcm';
    public const SOURCE_CCJ = 'ccj';

    /** @var array<string, true> Active integrations. */
    private array $sources = [];

    /** @var array<string, string> Post type => source. */
    private array $post_types = [];

    /** @var array<string, array{source: string, key: string}> Table name => source and primary key column. */
    private array $tables = [];

    /** @var array<string, string> Option name => source, for the plugins' settings. */
    private array $setting_options = [];

    /** @var array<string, string> Option name => source, for site-wide header/footer/body code. */
    private array $code_options = [];

    /** @var array<string, array<int, array<string, string>|null>> Source => id => state before the first change (null: did not exist). */
    private array $before = [];

    /** @var array<string, array<string, array<int, array<string, string>>>> Table => id => raw row, read before the first write. */
    private array $table_snapshots = [];

    private bool $reading = false;

    /** A new post of a snippet type is being inserted: its first meta and terms are part of "created". */
    private bool $inserting = false;

    private bool $flushed = false;

    /** @var array<string, string>|null */
    private static ?array $post_type_map = null;

    public function register_hooks(): void
    {
        // Snippet plugins load before or after this one depending on their folder name.
        add_action('plugins_loaded', [$this, 'boot'], 20);
    }

    /** Post types owned by a loaded snippet integration; the generic post logger leaves them alone. */
    public static function handled_post_types(): array
    {
        return self::$post_type_map ?? [];
    }

    public function boot(): void
    {
        global $wpdb;

        if (defined('CODE_SNIPPETS_VERSION') || function_exists('code_snippets')) {
            $this->sources[self::SOURCE_CODE_SNIPPETS] = true;
            $this->tables[$wpdb->prefix . 'snippets'] = ['source' => self::SOURCE_CODE_SNIPPETS, 'key' => 'id'];
            if (is_multisite()) {
                $this->tables[$wpdb->base_prefix . 'ms_snippets'] = ['source' => self::SOURCE_CODE_SNIPPETS, 'key' => 'id'];
            }
            $this->setting_options['code_snippets_settings'] = self::SOURCE_CODE_SNIPPETS;
            // Code Snippets' own hooks: they fire right after each change, so the end-of-request comparison
            // also runs when a change bypasses the table write detection.
            foreach (['create_snippet', 'update_snippet', 'delete_snippet', 'activate_snippet', 'deactivate_snippet', 'trash_snippet', 'restore_snippet', 'activate_snippets'] as $hook) {
                add_action('code_snippets/' . $hook, [$this, 'ensure_flush_hook'], 1, 0);
            }
        }

        if (class_exists('WPCode') || function_exists('wpcode')) {
            $this->sources[self::SOURCE_WPCODE] = true;
            $this->post_types['wpcode'] = self::SOURCE_WPCODE;
            $this->setting_options['wpcode_settings'] = self::SOURCE_WPCODE;
            // WPCode's own hook runs before the post, its terms and meta are saved: the exact "before" state.
            add_action('wpcode_before_snippet_save', [$this, 'on_wpcode_before_save'], 1);
        }

        // WPCode keeps the classic "Headers & Footers" boxes in the options of Insert Headers and Footers 1.x.
        if (isset($this->sources[self::SOURCE_WPCODE]) || class_exists('InsertHeadersAndFooters')) {
            $source = isset($this->sources[self::SOURCE_WPCODE]) ? self::SOURCE_WPCODE : self::SOURCE_IHAF;
            $this->sources[$source] = true;
            foreach (['ihaf_insert_header', 'ihaf_insert_body', 'ihaf_insert_footer'] as $option) {
                $this->code_options[$option] = $source;
            }
        }

        if (class_exists('NNR_HFCM')) {
            $this->sources[self::SOURCE_HFCM] = true;
            $this->tables[$wpdb->prefix . 'hfcm_scripts'] = ['source' => self::SOURCE_HFCM, 'key' => 'script_id'];
            $this->setting_options['hfcm_enforce_disallow_unfiltered_html'] = self::SOURCE_HFCM;
        }

        if (class_exists('CustomCSSandJS')) {
            $this->sources[self::SOURCE_CCJ] = true;
            $this->post_types['custom-css-js'] = self::SOURCE_CCJ;
            $this->setting_options['ccj_settings'] = self::SOURCE_CCJ;
        }

        if ($this->sources === []) {
            return;
        }

        self::$post_type_map = $this->post_types;

        if ($this->post_types !== []) {
            add_filter('wp_insert_post_data', [$this, 'mark_insert'], 1, 4);
            add_action('pre_post_update', [$this, 'capture_post'], 1);
            add_action('wp_trash_post', [$this, 'capture_post'], 1);
            add_action('untrash_post', [$this, 'capture_post'], 1);
            add_action('before_delete_post', [$this, 'capture_post'], 1);
            add_action('wp_insert_post', [$this, 'on_post_inserted'], 1, 3);
            add_action('update_post_meta', [$this, 'capture_post_meta'], 1, 2);
            add_action('add_post_meta', [$this, 'capture_post_meta_added'], 1, 1);
            add_action('delete_post_meta', [$this, 'capture_post_meta'], 1, 2);
        }

        if ($this->tables !== []) {
            add_filter('query', [$this, 'watch_query'], 1);
        }

        if ($this->setting_options !== [] || $this->code_options !== []) {
            add_action('updated_option', [$this, 'on_option_updated'], 10, 3);
            add_action('added_option', [$this, 'on_option_added'], 10, 2);
            add_action('update_site_option', [$this, 'on_site_option_updated'], 10, 3);
        }
    }

    public function ensure_flush_hook(): void
    {
        if (! has_action('shutdown', [$this, 'flush'])) {
            add_action('shutdown', [$this, 'flush'], 5);
        }
    }

    /* ---------------------------------------------------------------------
     * Post type snippets (WPCode, Simple Custom CSS and JS)
     * ------------------------------------------------------------------- */

    /**
     * @param mixed $snippet WPCode_Snippet
     */
    public function on_wpcode_before_save($snippet): void
    {
        $id = is_object($snippet) && method_exists($snippet, 'get_id') ? (int) $snippet->get_id() : 0;
        if ($id > 0) {
            $this->capture_post($id);
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function mark_insert($data, $postarr = [], $unsanitized = [], $update = false)
    {
        unset($postarr, $unsanitized);
        $this->inserting = ! $update && is_array($data) && isset($this->post_types[(string) ($data['post_type'] ?? '')]);

        return $data;
    }

    /**
     * @param int|WP_Post $post_id
     */
    public function capture_post($post_id): void
    {
        if ($this->inserting) {
            return;
        }
        $post_id = $post_id instanceof WP_Post ? (int) $post_id->ID : (int) $post_id;
        $source = $this->post_types[(string) get_post_type($post_id)] ?? '';
        if ($source === '' || array_key_exists($post_id, $this->before[$source] ?? [])) {
            return;
        }

        $this->before[$source][$post_id] = $this->read_post($source, $post_id);
        $this->ensure_flush_hook();
    }

    public function capture_post_meta(mixed $meta_id_or_ids, int $object_id): void
    {
        unset($meta_id_or_ids);
        $this->capture_post($object_id);
    }

    public function capture_post_meta_added(int $object_id): void
    {
        $this->capture_post($object_id);
    }

    public function on_post_inserted(int $post_id, WP_Post $post, bool $update): void
    {
        $this->inserting = false;
        $source = $this->post_types[$post->post_type] ?? '';
        if ($source === '' || $update || array_key_exists($post_id, $this->before[$source] ?? [])) {
            return;
        }

        $this->before[$source][$post_id] = null;
        $this->ensure_flush_hook();
    }

    /**
     * @return array<string, string>|null
     */
    private function read_post(string $source, int $post_id): ?array
    {
        $post = get_post($post_id);
        if (! $post instanceof WP_Post || $post->post_status === 'auto-draft') {
            return null;
        }

        // Read fresh values, not the per-request cache that may already hold the new ones.
        wp_cache_delete($post_id, 'post_meta');

        $title = (string) $post->post_title;
        $status = match (true) {
            $post->post_status === 'trash' => 'trash',
            $source === self::SOURCE_WPCODE => $post->post_status === 'publish' ? 'active' : 'inactive',
            default => get_post_meta($post_id, '_active', true) === 'no' || $post->post_status !== 'publish' ? 'inactive' : 'active',
        };

        if ($source === self::SOURCE_WPCODE) {
            $type = $this->term_names($post_id, 'wpcode_type');
            $location = $this->term_names($post_id, 'wpcode_location');
            $auto_insert = (string) get_post_meta($post_id, '_wpcode_auto_insert', true);

            return [
                'title' => $title,
                'status' => $status,
                'type' => strtoupper($type),
                'location' => $auto_insert === '0' ? __('Shortcode only', 'kovalenko-admin-change-audit') : $location,
                'priority' => (string) get_post_meta($post_id, '_wpcode_priority', true),
                'device' => (string) get_post_meta($post_id, '_wpcode_device_type', true),
                'conditions' => (string) get_post_meta($post_id, '_wpcode_conditional_logic_enabled', true) ? $this->json(get_post_meta($post_id, '_wpcode_conditional_logic', true)) : '',
                'code' => (string) $post->post_content,
            ];
        }

        $options = get_post_meta($post_id, 'options', true);
        $options = is_array($options) ? $options : [];

        return [
            'title' => $title,
            'status' => $status,
            'type' => strtoupper((string) ($options['language'] ?? '')),
            'location' => trim(implode(' · ', array_filter([
                (string) ($options['side'] ?? ''),
                (string) ($options['type'] ?? ''),
                (string) ($options['linking'] ?? ''),
            ]))),
            'priority' => (string) ($options['priority'] ?? ''),
            'code' => (string) $post->post_content,
        ];
    }

    private function term_names(int $post_id, string $taxonomy): string
    {
        clean_object_term_cache($post_id, (string) get_post_type($post_id));
        $terms = get_the_terms($post_id, $taxonomy);

        return is_array($terms) ? implode(', ', wp_list_pluck($terms, 'slug')) : '';
    }

    /* ---------------------------------------------------------------------
     * Table snippets (Code Snippets, Header Footer Code Manager)
     * ------------------------------------------------------------------- */

    /**
     * Before the first INSERT / UPDATE / DELETE / REPLACE on a snippet table in this request, keeps a copy of
     * the table so the end of the request can tell what changed.
     *
     * @param string $query
     *
     * @return string
     */
    public function watch_query($query)
    {
        if ($this->reading || ! is_string($query) || preg_match('/^\s*(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $query) !== 1) {
            return $query;
        }

        foreach ($this->tables as $table => $info) {
            if (isset($this->table_snapshots[$table]) || stripos($query, $table) === false) {
                continue;
            }
            $quoted = preg_quote($table, '/');
            if (preg_match('/^\s*(?:INSERT\s+(?:IGNORE\s+)?INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+`?' . $quoted . '`?(?:\s|\(|$)/i', $query) !== 1) {
                continue;
            }
            $this->table_snapshots[$table] = $this->read_table($table, $info['key']);
            $this->ensure_flush_hook();
        }

        return $query;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function read_table(string $table, string $key): array
    {
        global $wpdb;

        $this->reading = true;
        $suppress = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Another plugin's table, read to compare before/after.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i LIMIT 2000', $table), ARRAY_A);
        $wpdb->suppress_errors($suppress);
        $this->reading = false;

        $by_id = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (isset($row[$key])) {
                $by_id[(int) $row[$key]] = array_map(static fn ($value): string => (string) $value, $row);
            }
        }

        return $by_id;
    }

    /**
     * @param array<string, string> $row
     *
     * @return array<string, string>
     */
    private function normalize_row(string $source, array $row): array
    {
        if ($source === self::SOURCE_HFCM) {
            return [
                'title' => (string) ($row['name'] ?? ''),
                'status' => ($row['status'] ?? '') === 'active' ? 'active' : 'inactive',
                'type' => strtoupper((string) ($row['snippet_type'] ?? '')),
                'location' => trim(implode(' · ', array_filter([(string) ($row['location'] ?? ''), (string) ($row['display_on'] ?? '')]))),
                'device' => (string) ($row['device_type'] ?? ''),
                'code' => (string) ($row['snippet'] ?? ''),
            ];
        }

        $active = (int) ($row['active'] ?? 0);
        $scope = (string) ($row['scope'] ?? '');

        return [
            'title' => (string) ($row['name'] ?? ''),
            'status' => $active < 0 ? 'trash' : ($active === 1 ? 'active' : 'inactive'),
            'type' => self::code_snippets_type($scope),
            'location' => $scope,
            'priority' => (string) ($row['priority'] ?? ''),
            'description' => (string) ($row['description'] ?? ''),
            'tags' => (string) ($row['tags'] ?? ''),
            'code' => (string) ($row['code'] ?? ''),
        ];
    }

    /** Code Snippets derives the language from the scope: "site-css", "site-head-js", "content", "global"… */
    private static function code_snippets_type(string $scope): string
    {
        return match (true) {
            str_ends_with($scope, '-css') => 'CSS',
            str_ends_with($scope, '-js') => 'JS',
            str_contains($scope, 'content') => 'HTML',
            $scope === 'condition' => __('Condition', 'kovalenko-admin-change-audit'),
            default => 'PHP',
        };
    }

    /* ---------------------------------------------------------------------
     * Options: plugin settings and site-wide header/footer code
     * ------------------------------------------------------------------- */

    public function on_option_added(string $option, mixed $value): void
    {
        $this->on_option_updated($option, '', $value);
    }

    public function on_site_option_updated(string $option, mixed $value, mixed $old_value): void
    {
        $this->on_option_updated($option, $old_value, $value);
    }

    public function on_option_updated(string $option, mixed $old_value, mixed $value): void
    {
        if (wp_installing()) {
            return;
        }

        if (isset($this->code_options[$option])) {
            $before = $this->scalar($old_value);
            $after = $this->scalar($value);
            if ($before === $after) {
                return;
            }
            $source = $this->code_options[$option];
            $labels = [
                'ihaf_insert_header' => __('Site-wide header code', 'kovalenko-admin-change-audit'),
                'ihaf_insert_body' => __('Site-wide body code', 'kovalenko-admin-change-audit'),
                'ihaf_insert_footer' => __('Site-wide footer code', 'kovalenko-admin-change-audit'),
            ];
            $this->record('snippet_updated', [
                'object_type' => 'snippet_option',
                'object_label' => sprintf('%s: %s', self::source_name($source), $labels[$option] ?? $option),
                'details' => [
                    ['label' => __('Plugin', 'kovalenko-admin-change-audit'), 'before' => '', 'after' => self::source_name($source)],
                    ['label' => __('Location', 'kovalenko-admin-change-audit'), 'before' => '', 'after' => $labels[$option] ?? $option],
                    ['label' => __('Code', 'kovalenko-admin-change-audit'), 'before' => $before, 'after' => $after],
                ],
            ]);

            return;
        }

        if (! isset($this->setting_options[$option])) {
            return;
        }

        $before = $this->flatten(is_array($old_value) ? $old_value : ($old_value === '' || $old_value === false ? [] : ['value' => $old_value]));
        $after = $this->flatten(is_array($value) ? $value : ($value === '' || $value === false ? [] : ['value' => $value]));
        $details = [];
        $keys = array_unique(array_merge(array_keys($before), array_keys($after)));
        foreach ($keys as $key) {
            $old = $this->scalar($before[$key] ?? '');
            $new = $this->scalar($after[$key] ?? '');
            if ($old !== $new) {
                $details[] = ['label' => (string) $key, 'before' => $old, 'after' => $new];
            }
        }
        if ($details === []) {
            return;
        }

        $this->record('snippet_settings_updated', [
            'object_type' => 'snippet_option',
            'object_label' => self::source_name($this->setting_options[$option]),
            'details' => array_slice($details, 0, 40),
        ]);
    }

    /* ---------------------------------------------------------------------
     * End of request: compare and log
     * ------------------------------------------------------------------- */

    public function flush(): void
    {
        if ($this->flushed) {
            return;
        }
        $this->flushed = true;

        foreach ($this->before as $source => $items) {
            foreach ($items as $id => $before) {
                $this->log_changes($source, (int) $id, $before, $this->read_post($source, (int) $id));
            }
        }

        foreach ($this->table_snapshots as $table => $old_rows) {
            $info = $this->tables[$table];
            $new_rows = $this->read_table($table, $info['key']);
            foreach (array_unique(array_merge(array_keys($old_rows), array_keys($new_rows))) as $id) {
                $before = isset($old_rows[$id]) ? $this->normalize_row($info['source'], $old_rows[$id]) : null;
                $after = isset($new_rows[$id]) ? $this->normalize_row($info['source'], $new_rows[$id]) : null;
                $this->log_changes($info['source'], (int) $id, $before, $after);
            }
        }

        $this->before = [];
        $this->table_snapshots = [];
    }

    /**
     * @param array<string, string>|null $before
     * @param array<string, string>|null $after
     */
    private function log_changes(string $source, int $id, ?array $before, ?array $after): void
    {
        if ($before === null && $after === null) {
            return;
        }

        $state = $after ?? $before;
        $args = [
            'object_type' => 'snippet_' . $source,
            'object_id' => $id,
            'object_label' => sprintf(
                /* translators: 1: plugin name, 2: snippet title, 3: snippet ID */
                __('%1$s “%2$s” (#%3$d)', 'kovalenko-admin-change-audit'),
                self::source_name($source),
                $state['title'] !== '' ? $state['title'] : __('(no title)', 'kovalenko-admin-change-audit'),
                $id
            ),
        ];

        if ($before === null) {
            $this->record('snippet_created', $args + ['details' => $this->describe(null, $after, $source)]);

            return;
        }
        if ($after === null) {
            $this->record('snippet_deleted', $args + ['details' => $this->describe($before, null, $source)]);

            return;
        }

        $changes = [];
        foreach ($this->field_labels() as $field => $label) {
            if ($field === 'status') {
                continue;
            }
            $old = (string) ($before[$field] ?? '');
            $new = (string) ($after[$field] ?? '');
            if ($old !== $new) {
                $changes[] = ['label' => $label, 'before' => $old, 'after' => $new];
            }
        }
        if ($changes !== []) {
            $changed = array_column($changes, 'label');
            $context = array_values(array_filter($this->context($after, $source), static fn (array $row): bool => ! in_array($row['label'], $changed, true)));
            $this->record('snippet_updated', $args + ['details' => array_merge($context, $changes)]);
        }

        if ($before['status'] !== $after['status']) {
            $event = match (true) {
                $after['status'] === 'trash' => 'snippet_trashed',
                $before['status'] === 'trash' => 'snippet_restored',
                $after['status'] === 'active' => 'snippet_activated',
                default => 'snippet_deactivated',
            };
            $this->record($event, $args + ['details' => array_merge($this->context($after, $source, false), [[
                'label' => __('Status', 'kovalenko-admin-change-audit'),
                'before' => self::status_label($before['status']),
                'after' => self::status_label($after['status']),
            ]])]);
        }
    }

    /** @return array<string, string> */
    private function field_labels(): array
    {
        return [
            'title' => __('Title', 'kovalenko-admin-change-audit'),
            'status' => __('Status', 'kovalenko-admin-change-audit'),
            'type' => __('Type', 'kovalenko-admin-change-audit'),
            'location' => __('Location', 'kovalenko-admin-change-audit'),
            'priority' => __('Priority', 'kovalenko-admin-change-audit'),
            'device' => __('Devices', 'kovalenko-admin-change-audit'),
            'conditions' => __('Conditions', 'kovalenko-admin-change-audit'),
            'description' => __('Description', 'kovalenko-admin-change-audit'),
            'tags' => __('Tags', 'kovalenko-admin-change-audit'),
            'code' => __('Code', 'kovalenko-admin-change-audit'),
        ];
    }

    /**
     * Plugin, type, location and status of the snippet, shown above the changes.
     *
     * @param array<string, string> $state
     *
     * @return list<array{label: string, before: string, after: string}>
     */
    private function context(array $state, string $source, bool $with_status = true): array
    {
        $rows = [['label' => __('Plugin', 'kovalenko-admin-change-audit'), 'before' => '', 'after' => self::source_name($source)]];
        foreach (['type' => __('Type', 'kovalenko-admin-change-audit'), 'location' => __('Location', 'kovalenko-admin-change-audit')] as $field => $label) {
            if (($state[$field] ?? '') !== '') {
                $rows[] = ['label' => $label, 'before' => '', 'after' => $state[$field]];
            }
        }
        if ($with_status) {
            $rows[] = ['label' => __('Active', 'kovalenko-admin-change-audit'), 'before' => '', 'after' => self::status_label($state['status'])];
        }

        return $rows;
    }

    /**
     * Full description for a created (before null) or deleted (after null) snippet.
     *
     * @param array<string, string>|null $before
     * @param array<string, string>|null $after
     *
     * @return list<array{label: string, before: string, after: string}>
     */
    private function describe(?array $before, ?array $after, string $source): array
    {
        $state = $after ?? $before ?? [];
        $rows = $this->context($state, $source);
        foreach (['priority', 'device', 'conditions', 'description', 'tags'] as $field) {
            if (($state[$field] ?? '') !== '') {
                $rows[] = ['label' => $this->field_labels()[$field], 'before' => $before !== null ? $state[$field] : '', 'after' => $after !== null ? $state[$field] : ''];
            }
        }
        $code = (string) ($state['code'] ?? '');
        if ($code !== '') {
            $rows[] = ['label' => __('Code', 'kovalenko-admin-change-audit'), 'before' => $before !== null ? $code : '', 'after' => $after !== null ? $code : ''];
        }

        return $rows;
    }

    private static function status_label(string $status): string
    {
        return match ($status) {
            'active' => __('Active', 'kovalenko-admin-change-audit'),
            'trash' => __('In the trash', 'kovalenko-admin-change-audit'),
            default => __('Inactive', 'kovalenko-admin-change-audit'),
        };
    }

    public static function source_name(string $source): string
    {
        return match ($source) {
            self::SOURCE_CODE_SNIPPETS => 'Code Snippets',
            self::SOURCE_WPCODE => 'WPCode',
            self::SOURCE_IHAF => 'Insert Headers and Footers',
            self::SOURCE_HFCM => 'Header Footer Code Manager',
            self::SOURCE_CCJ => 'Simple Custom CSS and JS',
            default => $source,
        };
    }

    /**
     * Settings arrays as "section › key" => value, two levels deep (deeper values are compared as JSON).
     *
     * @param array<mixed> $values
     *
     * @return array<string, mixed>
     */
    private function flatten(array $values, string $prefix = '', int $depth = 0): array
    {
        $flat = [];
        foreach ($values as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix . ' › ' . $key;
            if (is_array($value) && $value !== [] && $depth < 1 && array_values($value) !== $value) {
                $flat += $this->flatten($value, $name, $depth + 1);
            } else {
                $flat[$name] = $value;
            }
        }

        return $flat;
    }

    private function scalar(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return is_scalar($value) || $value === null ? (string) $value : $this->json($value);
    }

    private function json(mixed $value): string
    {
        if ($value === '' || $value === null || $value === []) {
            return '';
        }
        $encoded = wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : '';
    }

    /**
     * @param array<string, mixed> $args
     */
    private function record(string $event, array $args): void
    {
        if (! Kovalenko_Admin_Change_Audit_Settings::is_group_enabled(Kovalenko_Admin_Change_Audit_Events::group_of($event))) {
            return;
        }

        kovalenko_admin_change_audit_record_event($event, $args);
    }
}
