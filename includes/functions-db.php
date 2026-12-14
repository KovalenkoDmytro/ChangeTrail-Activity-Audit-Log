<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/*
 * Data access for the activity log table ({prefix}activity_logs). The table name is kept from earlier
 * versions so existing logs stay in place.
 *
 * Every query in this file runs against the plugin's own table, which has no core API; reads are live
 * audit data and are intentionally not cached. All dynamic parts use $wpdb->prepare() placeholders.
 */

const KOVALENKO_ADMIN_CHANGE_AUDIT_MAX_VALUE_BYTES = 2048;

function kovalenko_admin_change_audit_table(): string
{
    global $wpdb;

    return $wpdb->prefix . 'activity_logs';
}

function kovalenko_admin_change_audit_install(): void
{
    global $wpdb;

    $table_name = kovalenko_admin_change_audit_table();
    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table_name} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        user_id bigint(20) unsigned NOT NULL,
        user_login varchar(60) NOT NULL DEFAULT '',
        event varchar(64) NOT NULL DEFAULT '',
        object_type varchar(32) NOT NULL DEFAULT '',
        object_id bigint(20) unsigned NOT NULL DEFAULT 0,
        object_label varchar(255) NOT NULL DEFAULT '',
        activity text NOT NULL,
        details longtext NULL,
        ip_address varchar(45) NOT NULL,
        proxy_ip varchar(45) NOT NULL DEFAULT '',
        session_hash varchar(16) NOT NULL DEFAULT '',
        device_id varchar(32) NOT NULL DEFAULT '',
        user_agent varchar(255) NOT NULL DEFAULT '',
        created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        KEY user_login (user_id,user_login),
        KEY created_at (created_at),
        KEY event (event),
        KEY object_date (object_type,object_id,created_at),
        KEY device_id (device_id),
        KEY session_date (session_hash,created_at)
    ) {$charset_collate};";

    kovalenko_admin_change_audit_migrate_indexes();

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    Kovalenko_Admin_Change_Audit_Devices::install_table();
}

/**
 * 3.1.1 index changes on an existing log table, in one ALTER TABLE so a large table is rebuilt once:
 * user_id -> (user_id, user_login), object -> (object_type, object_id, created_at) and
 * session_hash -> (session_hash, created_at). Each old index is a prefix of its replacement, so nothing
 * is lost; rows are not touched. dbDelta() only adds indexes, it never replaces them, hence this step.
 */
function kovalenko_admin_change_audit_migrate_indexes(): void
{
    global $wpdb;

    $table = kovalenko_admin_change_audit_table();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
        return;
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $rows = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i', $table));
    $existing = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        $existing[(string) $row->Key_name] = true;
    }

    $changes = [];
    $replacements = [
        'user_login' => ['user_id', 'ADD INDEX user_login (user_id, user_login)'],
        'object_date' => ['object', 'ADD INDEX object_date (object_type, object_id, created_at)'],
        'session_date' => ['session_hash', 'ADD INDEX session_date (session_hash, created_at)'],
    ];
    foreach ($replacements as $new => [$old, $add]) {
        if (! isset($existing[$new])) {
            $changes[] = $add;
        }
        if (isset($existing[$old])) {
            $changes[] = 'DROP INDEX ' . $old;
        }
    }
    if ($changes === []) {
        return;
    }

    // Building indexes on a big log can take a while; let it finish even if the browser gives up.
    if (function_exists('set_time_limit')) {
        set_time_limit(0); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- One-time index rebuild during the upgrade.
    }
    if (function_exists('ignore_user_abort')) {
        ignore_user_abort(true);
    }

    $changes_sql = implode(', ', $changes);
    // $changes_sql is built only from the fixed strings above.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    $wpdb->query($wpdb->prepare("ALTER TABLE %i {$changes_sql}", $table));
}

/**
 * The visitor's IP address. Behind Cloudflare or a trusted proxy this is the real client address taken from
 * CF-Connecting-IP / X-Forwarded-For (see Kovalenko_Admin_Change_Audit_Proxy); otherwise REMOTE_ADDR.
 */
function kovalenko_admin_change_audit_client_ip(): string
{
    $ip_address = Kovalenko_Admin_Change_Audit_Proxy::resolve()['ip'];
    $ip_address = (string) apply_filters('kovalenko_admin_change_audit_ip_address', $ip_address);

    return filter_var($ip_address, FILTER_VALIDATE_IP) !== false ? $ip_address : '';
}

/**
 * Address of the proxy the request came through (for example a Cloudflare server), or an empty string.
 */
function kovalenko_admin_change_audit_proxy_ip(): string
{
    $proxy = Kovalenko_Admin_Change_Audit_Proxy::resolve()['proxy'];

    return $proxy !== '' && $proxy !== kovalenko_admin_change_audit_client_ip() ? $proxy : '';
}

/**
 * Prepares a field value for the log. Long values are kept (up to the diff input limit) so the stored
 * diff can show what changed; short values are cut to the normal stored size later.
 */
function kovalenko_admin_change_audit_capture_value(string $value): string
{
    if (strlen($value) <= KOVALENKO_ADMIN_CHANGE_AUDIT_MAX_VALUE_BYTES) {
        return $value;
    }

    return function_exists('mb_strcut')
        ? mb_strcut($value, 0, Kovalenko_Admin_Change_Audit_Diff::MAX_INPUT_BYTES, 'UTF-8')
        : substr($value, 0, Kovalenko_Admin_Change_Audit_Diff::MAX_INPUT_BYTES);
}

/**
 * Cuts a value to the maximum stored size (2 KB) on a UTF-8 boundary.
 */
function kovalenko_admin_change_audit_truncate(string $value, int $max_bytes = KOVALENKO_ADMIN_CHANGE_AUDIT_MAX_VALUE_BYTES): string
{
    $value = wp_check_invalid_utf8($value);
    $value = trim(str_replace(["\r\n", "\r"], "\n", $value));

    if (strlen($value) <= $max_bytes) {
        return $value;
    }

    $cut = function_exists('mb_strcut') ? mb_strcut($value, 0, $max_bytes, 'UTF-8') : substr($value, 0, $max_bytes);

    return rtrim($cut) . ' […]';
}

/**
 * Writes one event row.
 *
 * @param array{object_type?: string, object_id?: int, object_label?: string, details?: list<array{label: string, before: string, after: string}>, user_id?: int|null, user_login?: string, device_id?: string, summary_second?: string} $args
 */
function kovalenko_admin_change_audit_record_event(string $event, array $args = []): void
{
    global $wpdb;

    if (! Kovalenko_Admin_Change_Audit_Events::exists($event)) {
        return;
    }

    $user_id = array_key_exists('user_id', $args) && $args['user_id'] !== null ? (int) $args['user_id'] : get_current_user_id();
    $user_id = max(0, $user_id);
    $user_login = (string) ($args['user_login'] ?? '');
    if ($user_login === '' && $user_id > 0) {
        $user = get_userdata($user_id);
        $user_login = $user instanceof WP_User ? $user->user_login : '';
    }

    $object_label = kovalenko_admin_change_audit_truncate((string) ($args['object_label'] ?? ''), 250);
    $details = kovalenko_admin_change_audit_encode_details($args['details'] ?? []);

    $ip_address = kovalenko_admin_change_audit_client_ip();
    $device_id = (string) ($args['device_id'] ?? Kovalenko_Admin_Change_Audit_Devices::current_id($user_id > 0));
    $is_browser = $device_id !== '';

    $user_agent = $is_browser || $user_id === 0 ? Kovalenko_Admin_Change_Audit_Devices::user_agent() : '';
    if ($user_agent === '' && defined('WP_CLI') && WP_CLI) {
        // Lets the log tell WP-CLI apart from cron and visitors.
        $user_agent = 'WP-CLI' . (defined('WP_CLI_VERSION') ? ' ' . (string) WP_CLI_VERSION : '');
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Writing to the plugin's own log table.
    $wpdb->insert(
        kovalenko_admin_change_audit_table(),
        [
            'user_id' => $user_id,
            'user_login' => substr($user_login, 0, 60),
            'event' => $event,
            'object_type' => substr((string) ($args['object_type'] ?? ''), 0, 32),
            'object_id' => max(0, (int) ($args['object_id'] ?? 0)),
            'object_label' => $object_label,
            'activity' => Kovalenko_Admin_Change_Audit_Events::summary($event, $object_label, (string) ($args['summary_second'] ?? '')),
            'details' => $details,
            'ip_address' => $ip_address,
            'proxy_ip' => kovalenko_admin_change_audit_proxy_ip(),
            'session_hash' => $is_browser ? Kovalenko_Admin_Change_Audit_Devices::session_hash() : '',
            'device_id' => $device_id,
            'user_agent' => substr($user_agent, 0, 255),
            'created_at' => current_time('mysql', true),
        ],
        ['%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
    );

    // Keep the device registry current; this also logs "New device" the first time a user is seen on it.
    if ($user_id > 0 && $device_id !== '' && ! str_starts_with($event, 'device_')) {
        Kovalenko_Admin_Change_Audit_Devices::touch($user_id, $device_id);
    }
}

/**
 * @param mixed $details
 */
function kovalenko_admin_change_audit_encode_details($details): string
{
    $prepared = [];
    foreach (is_array($details) ? $details : [] as $detail) {
        if (! is_array($detail)) {
            continue;
        }
        $before = (string) ($detail['before'] ?? '');
        $after = (string) ($detail['after'] ?? '');

        // Long or multi-line values: store only a compact diff of what changed, not both full texts.
        if (! isset($detail['diff']) && Kovalenko_Admin_Change_Audit_Diff::is_long($before, $after)) {
            $diff = Kovalenko_Admin_Change_Audit_Diff::unified($before, $after);
            if ($diff === '') {
                continue;
            }
            $detail = ['label' => (string) ($detail['label'] ?? ''), 'before' => '', 'after' => '', 'diff' => $diff];
        }
        $prepared[] = $detail;
    }

    $normalized = kovalenko_admin_change_audit_normalize_details($prepared);
    if ($normalized === []) {
        return '';
    }

    $encoded = wp_json_encode($normalized);

    return is_string($encoded) ? $encoded : '';
}

/**
 * Decoded details. An entry with a "diff" key (3.1+) holds a compact unified diff instead of full texts.
 *
 * @return list<array{label: string, before: string, after: string, diff?: string}>
 */
function kovalenko_admin_change_audit_decode_details(?string $json): array
{
    if ($json === null || $json === '') {
        return [];
    }

    $decoded = json_decode($json, true);

    return is_array($decoded) ? kovalenko_admin_change_audit_normalize_details($decoded) : [];
}

/**
 * @param array<mixed> $details
 *
 * @return list<array{label: string, before: string, after: string}>
 */
function kovalenko_admin_change_audit_normalize_details(array $details): array
{
    $normalized = [];

    foreach ($details as $detail) {
        if (! is_array($detail)) {
            continue;
        }

        $label = trim((string) ($detail['label'] ?? ''));
        if ($label === '') {
            continue;
        }

        $entry = [
            'label' => kovalenko_admin_change_audit_truncate($label, 200),
            'before' => kovalenko_admin_change_audit_truncate((string) ($detail['before'] ?? '')),
            'after' => kovalenko_admin_change_audit_truncate((string) ($detail['after'] ?? '')),
        ];
        $diff = isset($detail['diff']) && is_string($detail['diff']) ? $detail['diff'] : '';
        if (Kovalenko_Admin_Change_Audit_Diff::is_diff($diff)) {
            $entry['before'] = '';
            $entry['after'] = '';
            $entry['diff'] = substr($diff, 0, Kovalenko_Admin_Change_Audit_Diff::MAX_DIFF_BYTES + 1024);
        }
        $normalized[] = $entry;
    }

    return $normalized;
}

/**
 * Normalizes list filters from a request array (already unslashed).
 *
 * @param array<string, mixed> $source
 *
 * @return array{group: string, event: string, user_id: int, device: string, person: string, object_type: string, object_id: int, start_date: string, end_date: string, search: string, orderby: string, order: string, paged: int, per_page: int}
 */
function kovalenko_admin_change_audit_normalize_filters(array $source): array
{
    $group = sanitize_key((string) ($source['group'] ?? ''));
    if (! isset(Kovalenko_Admin_Change_Audit_Events::groups()[$group])) {
        $group = '';
    }

    $event = sanitize_key((string) ($source['event'] ?? ''));
    if (! Kovalenko_Admin_Change_Audit_Events::exists($event) && $event !== Kovalenko_Admin_Change_Audit_Events::LEGACY) {
        $event = '';
    }

    $date = static function (string $value): string {
        $value = sanitize_text_field($value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';
    };

    $orderby = sanitize_key((string) ($source['orderby'] ?? 'date'));
    $order = strtolower(sanitize_key((string) ($source['order'] ?? 'desc')));

    return [
        'group' => $group,
        'event' => $event,
        'user_id' => isset($source['user']) && $source['user'] !== '' ? absint($source['user']) : -1,
        'device' => Kovalenko_Admin_Change_Audit_Devices::is_valid_id(sanitize_key((string) ($source['device'] ?? ''))) ? sanitize_key((string) $source['device']) : '',
        'person' => substr(sanitize_text_field((string) ($source['person'] ?? '')), 0, 100),
        'object_type' => sanitize_key((string) ($source['object_type'] ?? '')),
        'object_id' => absint($source['object_id'] ?? 0),
        'start_date' => $date((string) ($source['start_date'] ?? '')),
        'end_date' => $date((string) ($source['end_date'] ?? '')),
        'search' => sanitize_text_field((string) ($source['s'] ?? '')),
        'orderby' => in_array($orderby, ['date', 'user'], true) ? $orderby : 'date',
        'order' => $order === 'asc' ? 'asc' : 'desc',
        'paged' => max(1, absint($source['paged'] ?? 1)),
        'from' => absint($source['from'] ?? 0),
        'per_page' => max(1, min(500, absint($source['per_page'] ?? 20))),
    ];
}

/**
 * Builds a prepared WHERE clause for the given filters.
 *
 * @param array<string, mixed> $filters
 */
function kovalenko_admin_change_audit_where_sql(array $filters): string
{
    global $wpdb;

    $clauses = ['1=1'];

    if (($filters['event'] ?? '') !== '') {
        $clauses[] = $wpdb->prepare('event = %s', $filters['event']);
    } elseif (($filters['group'] ?? '') !== '') {
        $events = Kovalenko_Admin_Change_Audit_Events::in_group((string) $filters['group']);
        $clauses[] = $wpdb->prepare('event IN (' . implode(',', array_fill(0, count($events), '%s')) . ')', ...$events);
    }

    if (($filters['user_id'] ?? -1) >= 0) {
        $clauses[] = $wpdb->prepare('user_id = %d', $filters['user_id']);
    }

    if (($filters['device'] ?? '') !== '') {
        $clauses[] = $wpdb->prepare('device_id = %s', $filters['device']);
    }

    if (($filters['person'] ?? '') !== '') {
        $person_devices = Kovalenko_Admin_Change_Audit_Devices::ids_for_person((string) $filters['person']);
        $clauses[] = $person_devices === []
            ? '1=0'
            : $wpdb->prepare('device_id IN (' . implode(',', array_fill(0, count($person_devices), '%s')) . ')', ...$person_devices);
    }

    if (($filters['object_type'] ?? '') !== '') {
        $clauses[] = $wpdb->prepare('object_type = %s AND object_id = %d', $filters['object_type'], $filters['object_id'] ?? 0);
    }

    $start = kovalenko_admin_change_audit_utc_boundary((string) ($filters['start_date'] ?? ''), false);
    if ($start !== null) {
        $clauses[] = $wpdb->prepare('created_at >= %s', $start);
    }

    $end = kovalenko_admin_change_audit_utc_boundary((string) ($filters['end_date'] ?? ''), true);
    if ($end !== null) {
        $clauses[] = $wpdb->prepare('created_at <= %s', $end);
    }

    if (($filters['search'] ?? '') !== '') {
        $like = '%' . $wpdb->esc_like((string) $filters['search']) . '%';
        $clauses[] = $wpdb->prepare('(activity LIKE %s OR object_label LIKE %s OR user_login LIKE %s OR ip_address LIKE %s OR proxy_ip LIKE %s OR user_agent LIKE %s)', $like, $like, $like, $like, $like, $like);
    }

    return implode(' AND ', $clauses);
}

/**
 * @param array<string, mixed> $filters
 *
 * @return array{items: list<object>, total: int}
 */
function kovalenko_admin_change_audit_query_logs(array $filters, bool $with_total = true): array
{
    global $wpdb;

    $table = kovalenko_admin_change_audit_table();
    $where = kovalenko_admin_change_audit_where_sql($filters);
    $direction = ($filters['order'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
    $order_sql = ($filters['orderby'] ?? 'date') === 'user'
        ? "user_login {$direction}, id {$direction}"
        : "created_at {$direction}, id {$direction}";
    $per_page = (int) ($filters['per_page'] ?? 20);
    $offset = (max(1, (int) ($filters['paged'] ?? 1)) - 1) * $per_page;

    // $where is assembled only from $wpdb->prepare() fragments above; $order_sql is a fixed whitelist.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    $items = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE {$where} ORDER BY {$order_sql} LIMIT %d OFFSET %d", $table, $per_page, $offset));

    $total = 0;
    if ($with_total) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE {$where}", $table));
    }

    return [
        'items' => is_array($items) ? $items : [],
        'total' => $total,
    ];
}

/**
 * WHERE clause for the log screen: the normal filters plus display rules that do not apply to the CSV export.
 * "New device" shows only once per device (the first one), and device events can be hidden entirely.
 * Column references are qualified with the kac_log alias so the correlated subquery stays unambiguous.
 *
 * @param array<string, mixed> $filters
 */
function kovalenko_admin_change_audit_list_where_sql(array $filters): string
{
    $clauses = [kovalenko_admin_change_audit_where_sql($filters)];
    if (! empty($filters['hide_device_events'])) {
        $clauses[] = "kac_log.event NOT IN ('device_new', 'device_matched')";
    } else {
        $repeats = kovalenko_admin_change_audit_repeat_device_notes();
        if ($repeats !== []) {
            $clauses[] = 'kac_log.id NOT IN (' . implode(',', array_map('intval', $repeats)) . ')';
        }
    }

    return implode(' AND ', $clauses);
}

/**
 * IDs of "Used a new device" entries that are not the first one for their device. There are only a few
 * (one note per device cookie), so they are looked up once per request instead of with a correlated
 * subquery on every row.
 *
 * @return list<int>
 */
function kovalenko_admin_change_audit_repeat_device_notes(): array
{
    global $wpdb;
    static $ids = null;

    if ($ids === null) {
        $table = kovalenko_admin_change_audit_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT kac_note.id FROM %i AS kac_note WHERE kac_note.event = 'device_new' AND kac_note.device_id <> ''
            AND kac_note.id NOT IN (SELECT first_id FROM (SELECT MIN(kac_first.id) AS first_id FROM %i AS kac_first WHERE kac_first.event = 'device_new' AND kac_first.device_id <> '' GROUP BY kac_first.device_id) AS kac_firsts)
            LIMIT 5000",
            $table,
            $table
        )));
    }

    return $ids;
}

/**
 * Log entries for the flat list view (paginated by entry).
 *
 * @param array<string, mixed> $filters
 *
 * @return array{items: list<object>, total: int}
 */
function kovalenko_admin_change_audit_query_list(array $filters): array
{
    global $wpdb;

    $table = kovalenko_admin_change_audit_table();
    $where = kovalenko_admin_change_audit_list_where_sql($filters);
    $direction = ($filters['order'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
    $order_sql = ($filters['orderby'] ?? 'date') === 'user'
        ? "kac_log.user_login {$direction}, kac_log.id {$direction}"
        : "kac_log.created_at {$direction}, kac_log.id {$direction}";
    $per_page = (int) ($filters['per_page'] ?? 20);
    $offset = (max(1, (int) ($filters['paged'] ?? 1)) - 1) * $per_page;

    // $where is assembled only from $wpdb->prepare() fragments and fixed SQL; $order_sql is a fixed whitelist.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    $items = $wpdb->get_results($wpdb->prepare("SELECT kac_log.* FROM %i AS kac_log WHERE {$where} ORDER BY {$order_sql} LIMIT %d OFFSET %d", $table, $per_page, $offset));
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i AS kac_log WHERE {$where}", $table));

    return [
        'items' => is_array($items) ? $items : [],
        'total' => $total,
    ];
}

/**
 * Log entries grouped by login session, newest session first. Entries without a session (WP-CLI, cron,
 * visitors) form a group of their own. Filters and search apply to the entries inside the groups.
 *
 * Sessions are found by walking the log in date order through an index, in small batches, until a page of
 * sessions is complete; a session's place is its newest matching entry. Pages are linked with a cursor
 * ($filters['from'], the ID of the entry the page starts at) instead of page numbers, so no query has to
 * group or count the whole log, however large it is.
 *
 * @param array<string, mixed> $filters
 *
 * @return array{groups: list<array{key: string, started: string, ended: string, items: list<object>}>, next: int, first: bool}
 */
function kovalenko_admin_change_audit_query_sessions(array $filters): array
{
    global $wpdb;

    $table = kovalenko_admin_change_audit_table();
    $where = kovalenko_admin_change_audit_list_where_sql($filters);
    $asc = ($filters['order'] ?? 'desc') === 'asc';
    $direction = $asc ? 'ASC' : 'DESC';
    $per_page = max(1, (int) ($filters['per_page'] ?? 20));
    $batch_size = 500;
    $max_scanned = 20000;

    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where is built from prepare() fragments; the other interpolated parts are fixed SQL or generated placeholders.

    // The page starts at this entry (inclusive).
    $cursor = null;
    $from = (int) ($filters['from'] ?? 0);
    if ($from > 0) {
        $row = $wpdb->get_row($wpdb->prepare('SELECT id, created_at FROM %i WHERE id = %d', $table, $from));
        if ($row !== null) {
            $cursor = [(string) $row->created_at, (int) $row->id];
        }
    }

    // "At or after the position" in walking order; "before the cursor" is the part of the log shown on earlier pages.
    $at_or_after = static function (array $position, bool $inclusive) use ($wpdb, $asc): string {
        $strict = $asc ? '>' : '<';
        $edge = $inclusive ? $strict . '=' : $strict;

        return $wpdb->prepare(
            "kac_log.created_at {$strict}= %s AND (kac_log.created_at {$strict} %s OR kac_log.id {$edge} %d)",
            $position[0],
            $position[0],
            $position[1]
        );
    };
    $before_cursor = static function (array $position) use ($wpdb, $asc): string {
        $strict = $asc ? '<' : '>';

        return $wpdb->prepare(
            "kac_log.created_at {$strict}= %s AND (kac_log.created_at {$strict} %s OR kac_log.id {$strict} %d)",
            $position[0],
            $position[0],
            $position[1]
        );
    };

    $order = []; // group key => true, in page order
    $sessions = [];
    $solos = [];
    $skip = [];
    $next = 0;
    $position = $cursor;
    $inclusive = true;
    $scanned = 0;

    while (true) {
        $range = $position !== null ? ' AND ' . $at_or_after($position, $inclusive) : '';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT kac_log.id, kac_log.session_hash, kac_log.created_at FROM %i AS kac_log WHERE {$where}{$range} ORDER BY kac_log.created_at {$direction}, kac_log.id {$direction} LIMIT %d",
            $table,
            $batch_size
        ));
        $rows = is_array($rows) ? $rows : [];
        $scanned += count($rows);

        // Sessions that also have entries before the cursor were already shown on an earlier page.
        if ($cursor !== null) {
            $new_hashes = [];
            foreach ($rows as $row) {
                $hash = (string) $row->session_hash;
                if ($hash !== '' && ! isset($sessions[$hash]) && ! isset($skip[$hash])) {
                    $new_hashes[$hash] = true;
                }
            }
            if ($new_hashes !== []) {
                $hashes = array_keys($new_hashes);
                $hash_placeholders = implode(',', array_fill(0, count($hashes), '%s'));
                $earlier = $before_cursor($cursor);
                $shown = $wpdb->get_col($wpdb->prepare(
                    "SELECT DISTINCT kac_log.session_hash FROM %i AS kac_log WHERE {$where} AND kac_log.session_hash IN ({$hash_placeholders}) AND {$earlier}",
                    $table,
                    ...$hashes
                ));
                foreach ((array) $shown as $hash) {
                    $skip[(string) $hash] = true;
                }
            }
        }

        foreach ($rows as $row) {
            $hash = (string) $row->session_hash;
            $key = $hash !== '' ? 's:' . $hash : 'e:' . (int) $row->id;
            if (isset($order[$key]) || ($hash !== '' && isset($skip[$hash]))) {
                continue;
            }
            if (count($order) >= $per_page) {
                // First entry of the next page's first session.
                $next = (int) $row->id;
                break 2;
            }
            $order[$key] = true;
            if ($hash !== '') {
                $sessions[$hash] = true;
            } else {
                $solos[] = (int) $row->id;
            }
        }

        if (count($rows) < $batch_size) {
            break;
        }
        $last = end($rows);
        $position = [(string) $last->created_at, (int) $last->id];
        $inclusive = false;

        if ($scanned >= $max_scanned) {
            // A filter that matches little: show what was found and continue from here on the next page.
            $later = $at_or_after($position, false);
            $more = $wpdb->get_var($wpdb->prepare(
                "SELECT kac_log.id FROM %i AS kac_log WHERE {$where} AND {$later} ORDER BY kac_log.created_at {$direction}, kac_log.id {$direction} LIMIT 1",
                $table
            ));
            $next = (int) $more;
            break;
        }
    }

    $groups = [];
    foreach (array_keys($order) as $key) {
        $groups[$key] = ['key' => $key, 'started' => '', 'ended' => '', 'items' => []];
    }

    if ($groups !== []) {
        $in = [];
        $args = [$table];
        if ($sessions !== []) {
            $in[] = 'kac_log.session_hash IN (' . implode(',', array_fill(0, count($sessions), '%s')) . ')';
            $args = array_merge($args, array_map('strval', array_keys($sessions)));
        }
        if ($solos !== []) {
            $in[] = 'kac_log.id IN (' . implode(',', array_fill(0, count($solos), '%d')) . ')';
            $args = array_merge($args, $solos);
        }
        $in_sql = implode(' OR ', $in);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT kac_log.* FROM %i AS kac_log WHERE {$where} AND ({$in_sql}) ORDER BY kac_log.created_at {$direction}, kac_log.id {$direction} LIMIT 2000",
            ...$args
        ));
        foreach (is_array($rows) ? $rows : [] as $row) {
            $key = (string) $row->session_hash !== '' ? 's:' . (string) $row->session_hash : 'e:' . (int) $row->id;
            if (! isset($groups[$key])) {
                continue;
            }
            $groups[$key]['items'][] = $row;
            $time = (string) $row->created_at;
            if ($groups[$key]['started'] === '' || strcmp($time, $groups[$key]['started']) < 0) {
                $groups[$key]['started'] = $time;
            }
            if (strcmp($time, $groups[$key]['ended']) > 0) {
                $groups[$key]['ended'] = $time;
            }
        }
    }
    // phpcs:enable

    return [
        'groups' => array_values($groups),
        'next' => $next,
        'first' => $cursor === null,
    ];
}

/**
 * Folds consecutive "logged in" entries from the same device and account within five minutes into one
 * entry with ->kac_repeat (count) and ->kac_first / ->kac_last (UTC times). Works on one page of entries.
 *
 * @param list<object> $items
 *
 * @return list<object>
 */
function kovalenko_admin_change_audit_collapse_logins(array $items): array
{
    $result = [];
    $previous = null;
    foreach ($items as $item) {
        $is_login = (string) $item->event === 'user_login' && (string) $item->device_id !== '';
        if ($is_login && $previous !== null && (string) $previous->event === 'user_login'
            && (string) $previous->device_id === (string) $item->device_id
            && (int) $previous->user_id === (int) $item->user_id) {
            $edge = strtotime((string) ($previous->kac_edge ?? $previous->created_at) . ' UTC');
            $time = strtotime((string) $item->created_at . ' UTC');
            if ($edge !== false && $time !== false && abs($edge - $time) <= 5 * MINUTE_IN_SECONDS) {
                $previous->kac_repeat = (int) ($previous->kac_repeat ?? 1) + 1;
                $previous->kac_edge = (string) $item->created_at;
                $times = [(string) $previous->kac_first, (string) $previous->kac_last, (string) $item->created_at];
                sort($times);
                $previous->kac_first = $times[0];
                $previous->kac_last = $times[2];
                continue;
            }
        }

        if ($is_login) {
            $item->kac_first = (string) $item->created_at;
            $item->kac_last = (string) $item->created_at;
        }
        $result[] = $item;
        // The "new device" note written right after a login must not break a run of logins.
        $is_device_note = in_array((string) $item->event, ['device_new', 'device_matched'], true)
            && $previous !== null && (string) $previous->device_id === (string) $item->device_id;
        if (! $is_device_note) {
            $previous = $item;
        }
    }

    return $result;
}

/**
 * Number of rows per event, used for the view counts.
 *
 * @return array<string, int>
 */
function kovalenko_admin_change_audit_event_counts(): array
{
    global $wpdb;

    $table = kovalenko_admin_change_audit_table();
    $cache_key = 'kovalenko_admin_change_audit_event_counts';
    $cached = get_transient($cache_key);

    // Counting a large log on every page view is slow, so the counts are cached with the highest ID they
    // include; only newer entries are counted (a primary-key range) on the next view. Deleting entries or
    // backfilling old ones clears the cache.
    $counts = [];
    $max_id = 0;
    if (is_array($cached) && isset($cached['counts'], $cached['max_id']) && is_array($cached['counts'])) {
        $counts = array_map('intval', $cached['counts']);
        $max_id = (int) $cached['max_id'];
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $rows = $wpdb->get_results($wpdb->prepare('SELECT event, COUNT(*) AS total, MAX(id) AS max_id FROM %i WHERE id > %d GROUP BY event', $table, $max_id));
    $changed = ! is_array($cached);
    foreach ((array) $rows as $row) {
        $event = (string) $row->event;
        $counts[$event] = ($counts[$event] ?? 0) + (int) $row->total;
        $max_id = max($max_id, (int) $row->max_id);
        $changed = true;
    }

    if ($changed) {
        set_transient($cache_key, ['counts' => $counts, 'max_id' => $max_id], DAY_IN_SECONDS);
    }

    return array_filter($counts, static fn (int $count): bool => $count > 0);
}

function kovalenko_admin_change_audit_flush_counts(): void
{
    delete_transient('kovalenko_admin_change_audit_event_counts');
}

/**
 * Users that appear in the log, for the user filter.
 *
 * @return array<int, string>
 */
function kovalenko_admin_change_audit_logged_users(): array
{
    global $wpdb;

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $rows = $wpdb->get_results($wpdb->prepare('SELECT user_id, MAX(user_login) AS user_login FROM %i GROUP BY user_id ORDER BY user_login LIMIT 300', kovalenko_admin_change_audit_table()));

    $users = [];
    foreach ((array) $rows as $row) {
        $user_id = (int) $row->user_id;
        $users[$user_id] = $user_id === 0
            ? __('System / visitors', 'kovalenko-admin-change-audit')
            : ((string) $row->user_login !== '' ? (string) $row->user_login : sprintf('#%d', $user_id));
    }

    return $users;
}

function kovalenko_admin_change_audit_delete_expired_logs(int $retention_days): void
{
    global $wpdb;

    if ($retention_days <= 0) {
        return;
    }

    $cutoff = gmdate('Y-m-d H:i:s', time() - ($retention_days * DAY_IN_SECONDS));

    // Delete in chunks so a large backlog never locks the table for long.
    for ($i = 0; $i < 50; $i++) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < %s LIMIT 5000', kovalenko_admin_change_audit_table(), $cutoff));
        if (is_int($deleted) && $deleted > 0) {
            kovalenko_admin_change_audit_flush_counts();
        }
        if (! is_int($deleted) || $deleted < 5000) {
            break;
        }
    }
}

function kovalenko_admin_change_audit_delete_all_logs(): void
{
    global $wpdb;

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', kovalenko_admin_change_audit_table()));
    kovalenko_admin_change_audit_flush_counts();
}

function kovalenko_admin_change_audit_pending_backfill_count(): int
{
    global $wpdb;

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE event = ''", kovalenko_admin_change_audit_table()));
}

/**
 * Maps a batch of pre-3.0 rows (free text only) to structured events. Returns the number of rows handled.
 */
function kovalenko_admin_change_audit_backfill_batch(int $limit = 500): int
{
    global $wpdb;

    $table = kovalenko_admin_change_audit_table();

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $rows = $wpdb->get_results($wpdb->prepare("SELECT id, user_id, user_login, activity FROM %i WHERE event = '' ORDER BY id ASC LIMIT %d", $table, $limit));

    if (! is_array($rows) || $rows === []) {
        return 0;
    }

    foreach ($rows as $row) {
        $parsed = kovalenko_admin_change_audit_parse_legacy_activity((string) $row->activity);
        $user_login = (string) $row->user_login;
        if ($user_login === '') {
            $user = (int) $row->user_id > 0 ? get_userdata((int) $row->user_id) : false;
            if ($user instanceof WP_User) {
                $user_login = $user->user_login;
            } elseif (preg_match("/^User '([^']+)'/", (string) $row->activity, $matches) === 1) {
                $user_login = $matches[1];
            }
        }

        if ($parsed['object_type'] === 'user' && $parsed['object_id'] === 0) {
            $parsed['object_id'] = (int) $row->user_id;
            $parsed['object_label'] = $user_login;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update(
            $table,
            [
                'event' => $parsed['event'],
                'object_type' => $parsed['object_type'],
                'object_id' => $parsed['object_id'],
                'object_label' => substr($parsed['object_label'], 0, 250),
                'user_login' => substr($user_login, 0, 60),
            ],
            ['id' => (int) $row->id],
            ['%s', '%s', '%d', '%s', '%s'],
            ['%d']
        );
    }

    if ($rows !== []) {
        kovalenko_admin_change_audit_flush_counts();
    }

    return count($rows);
}

/**
 * @return array{event: string, object_type: string, object_id: int, object_label: string}
 */
function kovalenko_admin_change_audit_parse_legacy_activity(string $activity): array
{
    $result = static fn (string $event, string $type = '', int $id = 0, string $label = ''): array => [
        'event' => $event,
        'object_type' => $type,
        'object_id' => $id,
        'object_label' => $label,
    ];

    $post_label = static function (int $post_id, string $fallback): string {
        $post = get_post($post_id);
        $title = $post instanceof WP_Post ? $post->post_title : '';
        $title = $title !== '' ? $title : ($fallback !== '' ? $fallback : sprintf('#%d', $post_id));
        $type = $post instanceof WP_Post ? get_post_type_object($post->post_type) : null;

        return $type instanceof WP_Post_Type ? sprintf('%s “%s”', $type->labels->singular_name, $title) : $title;
    };

    if (preg_match('/ logged in\.$/', $activity) === 1) {
        return $result('user_login', 'user');
    }
    if (preg_match('/ logged out\.$/', $activity) === 1) {
        return $result('user_logout', 'user');
    }
    if (preg_match("/ deactivated plugin '([^']+)'/", $activity, $m) === 1) {
        return $result('plugin_deactivated', 'plugin', 0, $m[1]);
    }
    if (preg_match("/ activated plugin '([^']+)'/", $activity, $m) === 1) {
        return $result('plugin_activated', 'plugin', 0, $m[1]);
    }
    if (preg_match('/ deleted plugin\(s\): (.+)\.$/', $activity, $m) === 1) {
        return $result('plugin_deleted', 'plugin', 0, $m[1]);
    }
    if (preg_match("/ created post ID (\\d+) \\(.*?\\) with title '(.*)'\\.$/s", $activity, $m) === 1) {
        return $result('post_created', 'post', (int) $m[1], $post_label((int) $m[1], $m[2]));
    }
    if (preg_match("/ moved post ID (\\d+) with title '(.*)' to the trash/s", $activity, $m) === 1) {
        return $result('post_trashed', 'post', (int) $m[1], $post_label((int) $m[1], $m[2]));
    }
    if (preg_match("/ permanently deleted post ID (\\d+) \\(.*?\\) with title '(.*)'/s", $activity, $m) === 1) {
        return $result('post_deleted', 'post', (int) $m[1], $m[2] !== '' ? $m[2] : sprintf('#%d', (int) $m[1]));
    }
    if (preg_match('/ updated post ID (\d+) \(.*?\): (?:updated post meta|post metadata updated)/s', $activity, $m) === 1) {
        return $result('post_meta_updated', 'post', (int) $m[1], $post_label((int) $m[1], ''));
    }
    if (preg_match("/ updated post ID (\\d+) \\(.*?\\) [^:]+: from '/s", $activity, $m) === 1) {
        return $result('post_terms_updated', 'post', (int) $m[1], $post_label((int) $m[1], ''));
    }
    if (preg_match('/ updated post ID (\d+)/', $activity, $m) === 1) {
        return $result('post_updated', 'post', (int) $m[1], $post_label((int) $m[1], ''));
    }

    return $result(Kovalenko_Admin_Change_Audit_Events::LEGACY);
}

function kovalenko_admin_change_audit_format_timestamp(string $utc_mysql): string
{
    try {
        $date = new DateTimeImmutable($utc_mysql, new DateTimeZone('UTC'));
    } catch (Exception) {
        return $utc_mysql;
    }

    $format = trim(get_option('date_format') . ' ' . get_option('time_format'));

    return wp_date($format, $date->getTimestamp(), Kovalenko_Admin_Change_Audit_Settings::timezone()) ?: $utc_mysql;
}

function kovalenko_admin_change_audit_utc_boundary(string $date, bool $end_of_day): ?string
{
    if ($date === '') {
        return null;
    }

    try {
        $local = new DateTimeImmutable($date . ($end_of_day ? ' 23:59:59' : ' 00:00:00'), Kovalenko_Admin_Change_Audit_Settings::timezone());
    } catch (Exception) {
        return null;
    }

    return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function kovalenko_admin_change_audit_next_maintenance_timestamp(): int
{
    $next = (new DateTimeImmutable('now', Kovalenko_Admin_Change_Audit_Settings::timezone()))->setTime(2, 0);
    if ($next->getTimestamp() <= time()) {
        $next = $next->modify('+1 day');
    }

    return $next->getTimestamp();
}
