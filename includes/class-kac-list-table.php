<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

if (! class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The activity log table, built on the core list table so it looks and behaves like Posts or Users.
 */
final class Kovalenko_Admin_Change_Audit_List_Table extends WP_List_Table
{
    /** @var array{group: string, event: string, user_id: int, device: string, person: string, object_type: string, object_id: int, start_date: string, end_date: string, search: string, orderby: string, order: string, paged: int, per_page: int} */
    private array $filters;

    /** @var array<string, int> */
    private array $event_counts = [];

    /** @var array<string, object> */
    private array $devices = [];

    public const VIEW_META = 'kovalenko_admin_change_audit_view';
    public const DEVICE_EVENTS_META = 'kovalenko_admin_change_audit_hide_device_events';

    /** 'list' or 'sessions'. */
    private string $view = 'list';

    /** @var list<array{key: string, started: string, ended: string, items: list<object>}> */
    private array $groups = [];

    /** Session view: ID of the entry the next page starts at (0 = no more), and whether this is the first page. */
    private int $next_from = 0;

    private bool $first_page = true;

    public function __construct()
    {
        parent::__construct([
            'singular' => 'activity',
            'plural' => 'activities',
            'ajax' => false,
            'screen' => get_current_screen(),
        ]);

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filters from the URL.
        $this->filters = kovalenko_admin_change_audit_normalize_filters(wp_unslash($_GET));

        // View mode and "hide device events" are remembered per user.
        $user_id = get_current_user_id();
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display preferences from the URL.
        $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : '';
        if (in_array($view, ['list', 'sessions'], true)) {
            update_user_meta($user_id, self::VIEW_META, $view);
        } else {
            $view = (string) get_user_meta($user_id, self::VIEW_META, true);
        }
        $this->view = $view === 'sessions' ? 'sessions' : 'list';

        $device_events = isset($_GET['device_events']) ? sanitize_key(wp_unslash($_GET['device_events'])) : '';
        if (in_array($device_events, ['show', 'hide'], true)) {
            update_user_meta($user_id, self::DEVICE_EVENTS_META, $device_events === 'hide' ? '1' : '');
        }
        // phpcs:enable
        $this->filters['hide_device_events'] = (string) get_user_meta($user_id, self::DEVICE_EVENTS_META, true) === '1';
    }

    public function view(): string
    {
        return $this->view;
    }

    /**
     * @return array<string, string>
     */
    public function get_columns(): array
    {
        return [
            'event' => __('Activity', 'kovalenko-admin-change-audit'),
            'user' => __('User', 'kovalenko-admin-change-audit'),
            'device' => __('Person / device', 'kovalenko-admin-change-audit'),
            'ip' => __('IP address', 'kovalenko-admin-change-audit'),
            'date' => __('Date', 'kovalenko-admin-change-audit'),
        ];
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    protected function get_sortable_columns(): array
    {
        return [
            'user' => ['user', false],
            'date' => ['date', true],
        ];
    }

    protected function get_default_primary_column_name(): string
    {
        return 'event';
    }

    public function prepare_items(): void
    {
        $this->filters['per_page'] = $this->get_items_per_page(Kovalenko_Admin_Change_Audit_Admin::PER_PAGE_OPTION, 20);
        $this->event_counts = kovalenko_admin_change_audit_event_counts();

        if ($this->view === 'sessions') {
            $result = kovalenko_admin_change_audit_query_sessions($this->filters);
            $this->groups = $result['groups'];
            $this->next_from = $result['next'];
            $this->first_page = $result['first'];
            $result['total'] = count($result['groups']);
            $this->items = [];
            foreach ($this->groups as $index => $group) {
                $this->groups[$index]['items'] = kovalenko_admin_change_audit_collapse_logins($group['items']);
                foreach ($this->groups[$index]['items'] as $item) {
                    $this->items[] = $item;
                }
            }
        } else {
            $result = kovalenko_admin_change_audit_query_list($this->filters);
            $this->items = kovalenko_admin_change_audit_collapse_logins($result['items']);
        }
        $this->devices = Kovalenko_Admin_Change_Audit_Devices::get_many(array_map(static fn (object $item): string => (string) $item->device_id, $this->items));

        $this->set_pagination_args([
            'total_items' => $result['total'],
            'per_page' => $this->filters['per_page'],
            'total_pages' => $this->view === 'sessions' ? 1 : (int) ceil($result['total'] / max(1, $this->filters['per_page'])),
        ]);

        $this->_column_headers = [$this->get_columns(), get_hidden_columns($this->screen), $this->get_sortable_columns(), 'event'];
    }

    public function no_items(): void
    {
        esc_html_e('No activity found.', 'kovalenko-admin-change-audit');
    }

    /**
     * @return array<string, string>
     */
    protected function get_views(): array
    {
        $base = kovalenko_admin_change_audit()->admin()->page_url();
        $current = $this->filters['group'];
        $total = array_sum($this->event_counts);

        $views = [
            'all' => sprintf(
                '<a href="%s"%s>%s <span class="count">(%s)</span></a>',
                esc_url($base),
                $current === '' ? ' class="current" aria-current="page"' : '',
                esc_html__('All', 'kovalenko-admin-change-audit'),
                esc_html(number_format_i18n($total))
            ),
        ];

        foreach (Kovalenko_Admin_Change_Audit_Events::groups() as $group => $definition) {
            $count = 0;
            foreach (Kovalenko_Admin_Change_Audit_Events::in_group($group) as $event) {
                $count += $this->event_counts[$event] ?? 0;
            }

            $views[$group] = sprintf(
                '<a href="%s"%s>%s <span class="count">(%s)</span></a>',
                esc_url(add_query_arg('group', $group, $base)),
                $current === $group ? ' class="current" aria-current="page"' : '',
                esc_html($definition['label']),
                esc_html(number_format_i18n($count))
            );
        }

        return $views;
    }

    /**
     * @param string $which
     */
    protected function extra_tablenav($which): void
    {
        if ($which !== 'top') {
            return;
        }

        echo '<div class="alignleft actions">';

        echo '<label for="kac-filter-user" class="screen-reader-text">' . esc_html__('Filter by user', 'kovalenko-admin-change-audit') . '</label>';
        echo '<select name="user" id="kac-filter-user">';
        echo '<option value="">' . esc_html__('All users', 'kovalenko-admin-change-audit') . '</option>';
        foreach (kovalenko_admin_change_audit_logged_users() as $user_id => $label) {
            $style = $user_id > 0 ? ' class="kac-option" style="' . esc_attr(kovalenko_admin_change_audit_hue_style(kovalenko_admin_change_audit_user_key((int) $user_id))) . '"' : '';
            echo '<option value="' . esc_attr((string) $user_id) . '"' . $style . selected($this->filters['user_id'], $user_id, false) . '>' . esc_html($label) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $style is escaped above.
        }
        echo '</select>';

        $persons = Kovalenko_Admin_Change_Audit_Devices::persons();
        if ($persons !== [] || $this->filters['person'] !== '') {
            echo '<label for="kac-filter-person" class="screen-reader-text">' . esc_html__('Filter by person', 'kovalenko-admin-change-audit') . '</label>';
            echo '<select name="person" id="kac-filter-person">';
            echo '<option value="">' . esc_html__('All people', 'kovalenko-admin-change-audit') . '</option>';
            if ($this->filters['person'] !== '' && ! in_array($this->filters['person'], $persons, true)) {
                $persons[] = $this->filters['person'];
            }
            foreach ($persons as $person) {
                echo '<option value="' . esc_attr($person) . '" class="kac-option" style="' . esc_attr('--kac-hue:' . kovalenko_admin_change_audit_hue('person:' . strtolower($person))) . '"' . selected($this->filters['person'], $person, false) . '>' . esc_html($person) . '</option>';
            }
            echo '</select>';
        }

        $devices = Kovalenko_Admin_Change_Audit_Devices::all();
        if ($devices !== [] || $this->filters['device'] !== '') {
            echo '<label for="kac-filter-device" class="screen-reader-text">' . esc_html__('Filter by device', 'kovalenko-admin-change-audit') . '</label>';
            echo '<select name="device" id="kac-filter-device">';
            echo '<option value="">' . esc_html__('All devices', 'kovalenko-admin-change-audit') . '</option>';
            $listed = false;
            foreach ($devices as $device) {
                $device_id = (string) $device->device_id;
                $listed = $listed || $device_id === $this->filters['device'];
                $agent = Kovalenko_Admin_Change_Audit_Devices::parse_user_agent((string) $device->last_user_agent);
                $name = Kovalenko_Admin_Change_Audit_Devices::display_name($device);
                $browser = implode(' · ', array_filter([$agent['browser'], $agent['os']]));
                $text = $name !== ''
                    ? $name . ($browser !== '' ? ' (' . $browser . ')' : '')
                    : trim(sprintf(
                        /* translators: 1: device code, 2: browser and OS */
                        __('Unnamed %1$s %2$s', 'kovalenko-admin-change-audit'),
                        Kovalenko_Admin_Change_Audit_Devices::code($device_id),
                        $browser !== '' ? '(' . $browser . ')' : ''
                    ));
                echo '<option value="' . esc_attr($device_id) . '" class="kac-option" style="' . esc_attr('--kac-hue:' . Kovalenko_Admin_Change_Audit_Devices::hue($device, $device_id)) . '"' . selected($this->filters['device'], $device_id, false) . '>' . esc_html($text) . '</option>';
            }
            if (! $listed && $this->filters['device'] !== '') {
                echo '<option value="' . esc_attr($this->filters['device']) . '" selected>' . esc_html(Kovalenko_Admin_Change_Audit_Devices::code($this->filters['device'])) . '</option>';
            }
            echo '</select>';
        }

        echo '<label for="kac-filter-event" class="screen-reader-text">' . esc_html__('Filter by activity type', 'kovalenko-admin-change-audit') . '</label>';
        echo '<select name="event" id="kac-filter-event">';
        echo '<option value="">' . esc_html__('All activity types', 'kovalenko-admin-change-audit') . '</option>';
        $events = Kovalenko_Admin_Change_Audit_Events::all();
        foreach (Kovalenko_Admin_Change_Audit_Events::groups() as $group => $definition) {
            echo '<optgroup label="' . esc_attr($definition['label']) . '">';
            foreach ($events as $event => $event_definition) {
                if ($event_definition['group'] === $group) {
                    echo '<option value="' . esc_attr($event) . '"' . selected($this->filters['event'], $event, false) . '>' . esc_html($event_definition['name']) . '</option>';
                }
            }
            echo '</optgroup>';
        }
        if (($this->event_counts[Kovalenko_Admin_Change_Audit_Events::LEGACY] ?? 0) > 0) {
            echo '<option value="' . esc_attr(Kovalenko_Admin_Change_Audit_Events::LEGACY) . '"' . selected($this->filters['event'], Kovalenko_Admin_Change_Audit_Events::LEGACY, false) . '>' . esc_html__('Older entries (before 3.0)', 'kovalenko-admin-change-audit') . '</option>';
        }
        echo '</select>';

        echo '<label for="kac-filter-from" class="screen-reader-text">' . esc_html__('From date', 'kovalenko-admin-change-audit') . '</label>';
        echo '<input type="date" id="kac-filter-from" name="start_date" value="' . esc_attr($this->filters['start_date']) . '" title="' . esc_attr__('From date', 'kovalenko-admin-change-audit') . '">';
        echo '<label for="kac-filter-to" class="screen-reader-text">' . esc_html__('To date', 'kovalenko-admin-change-audit') . '</label>';
        echo '<input type="date" id="kac-filter-to" name="end_date" value="' . esc_attr($this->filters['end_date']) . '" title="' . esc_attr__('To date', 'kovalenko-admin-change-audit') . '">';

        echo '<input type="hidden" name="device_events" value="show">';
        echo '<label class="kac-hide-device-events" for="kac-hide-device-events"><input type="checkbox" id="kac-hide-device-events" name="device_events" value="hide"' . checked($this->filters['hide_device_events'], true, false) . '> ' . esc_html__('Hide device events', 'kovalenko-admin-change-audit') . '</label>';

        submit_button(__('Filter', 'kovalenko-admin-change-audit'), '', 'filter_action', false, ['id' => 'kac-query-submit']);

        if ($this->has_active_filters()) {
            echo ' <a class="button-link" href="' . esc_url(kovalenko_admin_change_audit()->admin()->page_url()) . '">' . esc_html__('Clear filters', 'kovalenko-admin-change-audit') . '</a>';
        }

        echo '</div>';

        $this->render_view_switch();
    }

    /**
     * List / Sessions toggle, styled as a core button group.
     */
    private function render_view_switch(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only used to rebuild the current URL, escaped below.
        $current = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : kovalenko_admin_change_audit()->admin()->page_url();
        $current = remove_query_arg(['paged', 'from', 'view', '_wp_http_referer', '_wpnonce', 'filter_action'], $current);

        $views = [
            'list' => ['dashicons-list-view', __('List', 'kovalenko-admin-change-audit')],
            'sessions' => ['dashicons-groups', __('Sessions', 'kovalenko-admin-change-audit')],
        ];
        echo '<div class="alignleft actions kac-view-switch"><span class="screen-reader-text" id="kac-view-label">' . esc_html__('Show the log as', 'kovalenko-admin-change-audit') . '</span>';
        echo '<div class="button-group" role="group" aria-labelledby="kac-view-label">';
        foreach ($views as $view => [$icon, $label]) {
            $active = $this->view === $view;
            echo '<a href="' . esc_url(add_query_arg('view', $view, $current)) . '" class="button' . ($active ? ' active' : '') . '"' . ($active ? ' aria-current="true"' : '') . '><span class="dashicons ' . esc_attr($icon) . '" aria-hidden="true"></span> ' . esc_html($label) . '</a>';
        }
        echo '</div>';
        if ($this->view === 'sessions' && $this->groups !== []) {
            echo ' <button type="button" class="button-link kac-groups-all" data-kac-expand="' . esc_attr__('Expand all', 'kovalenko-admin-change-audit') . '" data-kac-collapse="' . esc_attr__('Collapse all', 'kovalenko-admin-change-audit') . '">' . esc_html__('Expand all', 'kovalenko-admin-change-audit') . '</button>';
        }
        echo '</div>';
    }

    /**
     * The session view pages with "Newest" / "Older sessions" links (a cursor), so large logs never need
     * a count of all sessions.
     *
     * @param string $which
     */
    protected function pagination($which): void
    {
        if ($this->view !== 'sessions') {
            parent::pagination($which);

            return;
        }

        if ($this->first_page && $this->next_from === 0) {
            return;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only used to rebuild the current URL, escaped below.
        $current = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : kovalenko_admin_change_audit()->admin()->page_url();
        $current = remove_query_arg(['paged', 'from', '_wp_http_referer', '_wpnonce', 'filter_action'], $current);
        $oldest_first = ($this->filters['order'] ?? 'desc') === 'asc';

        echo '<div class="tablenav-pages"><span class="pagination-links">';
        if ($this->first_page) {
            echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&laquo;</span> ';
        } else {
            echo '<a class="first-page button" href="' . esc_url($current) . '"><span aria-hidden="true">&laquo;</span> '
                . esc_html($oldest_first ? __('Oldest', 'kovalenko-admin-change-audit') : __('Newest', 'kovalenko-admin-change-audit')) . '</a> ';
        }
        if ($this->next_from > 0) {
            echo '<a class="next-page button" href="' . esc_url(add_query_arg('from', $this->next_from, $current)) . '">'
                . esc_html($oldest_first ? __('Newer sessions', 'kovalenko-admin-change-audit') : __('Older sessions', 'kovalenko-admin-change-audit')) . ' <span aria-hidden="true">&rsaquo;</span></a>';
        } else {
            echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&rsaquo;</span>';
        }
        echo '</span></div>';
    }

    /**
     * Session view: one header row per session, followed by its entries (collapsed until opened).
     */
    public function display_rows(): void
    {
        if ($this->view !== 'sessions') {
            parent::display_rows();

            return;
        }

        foreach ($this->groups as $index => $group) {
            $items = $group['items'];
            if ($items === []) {
                continue;
            }

            // Entries without a session (WP-CLI, cron, visitors) are shown as plain rows.
            if (str_starts_with($group['key'], 'e:')) {
                foreach ($items as $item) {
                    $this->single_row($item);
                }
                continue;
            }

            $group_id = 'kac-g' . ($index + 1);
            $row_ids = [];
            foreach ($items as $position => $item) {
                $row_ids[] = $group_id . '-' . ($position + 1);
            }

            $this->render_group_header($group, $group_id, $row_ids);
            foreach ($items as $position => $item) {
                $item->kac_group = $group_id;
                $item->kac_row_id = $row_ids[$position];
                $this->single_row($item);
            }
        }
    }

    /**
     * @param object $item
     */
    public function single_row($item): void
    {
        if (isset($item->kac_group)) {
            echo '<tr id="' . esc_attr((string) $item->kac_row_id) . '" class="kac-group-child" data-kac-group="' . esc_attr((string) $item->kac_group) . '" hidden>';
        } else {
            echo '<tr>';
        }
        $this->single_row_columns($item);
        echo '</tr>';
    }

    /**
     * @param array{key: string, started: string, ended: string, items: list<object>} $group
     * @param list<string>                                                             $row_ids
     */
    private function render_group_header(array $group, string $group_id, array $row_ids): void
    {
        $items = $group['items'];
        $latest = $items[0];
        $device_id = '';
        foreach ($items as $item) {
            if ((string) $item->device_id !== '') {
                $device_id = (string) $item->device_id;
                break;
            }
        }

        $changes = 0;
        $logins = 0;
        $ips = [];
        foreach ($items as $item) {
            $event = (string) $item->event;
            if ($event === 'user_login') {
                $logins += (int) ($item->kac_repeat ?? 1);
            } elseif (! in_array($event, ['user_logout', 'device_new', 'device_matched'], true)) {
                ++$changes;
            }
            if ((string) $item->ip_address !== '') {
                $ips[(string) $item->ip_address] = true;
            }
        }

        $timezone = Kovalenko_Admin_Change_Audit_Settings::timezone();
        $start = strtotime($group['started'] . ' UTC');
        $end = strtotime($group['ended'] . ' UTC');
        $time_format = (string) get_option('time_format');
        $range = '';
        if ($start !== false && $end !== false) {
            $from = (string) wp_date($time_format, $start, $timezone);
            $to = (string) wp_date($time_format, $end, $timezone);
            $range = $from === $to ? $from : $from . '–' . $to;
            $day = (string) wp_date((string) get_option('date_format'), $end, $timezone);
        }

        $summary = $changes > 0
            /* translators: %s: number of changes */
            ? sprintf(_n('%s change', '%s changes', $changes, 'kovalenko-admin-change-audit'), number_format_i18n($changes))
            : __('No changes', 'kovalenko-admin-change-audit');
        if ($logins > 0) {
            $summary .= ' · ' . ($logins === 1
                ? __('logged in', 'kovalenko-admin-change-audit')
                /* translators: %s: number of logins */
                : sprintf(__('logged in ×%s', 'kovalenko-admin-change-audit'), number_format_i18n($logins)));
        }

        $device = $this->devices[$device_id] ?? null;
        $user_id = (int) $latest->user_id;
        $user = $user_id > 0 ? get_userdata($user_id) : false;
        $account = $user instanceof WP_User ? $user->user_login : (string) $latest->user_login;
        $browser = Kovalenko_Admin_Change_Audit_Devices::describe_user_agent((string) $latest->user_agent);
        $ip_list = array_keys($ips);

        echo '<tr class="kac-group" data-kac-group-header="' . esc_attr($group_id) . '"><td colspan="' . esc_attr((string) $this->get_column_count()) . '">';
        echo '<div class="kac-group-line">';
        echo '<button type="button" class="kac-group-toggle" aria-expanded="false" aria-controls="' . esc_attr(implode(' ', $row_ids)) . '">'
            . '<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>'
            . '<span class="kac-group-time">' . esc_html($range) . '</span>'
            . '<span class="kac-group-summary">' . esc_html($summary) . '</span>'
            . '<span class="screen-reader-text"> ' . esc_html(sprintf(
                /* translators: %s: number of entries */
                _n('Show %s entry of this session', 'Show %s entries of this session', count($items), 'kovalenko-admin-change-audit'),
                number_format_i18n(count($items))
            )) . '</span></button>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The badge is built from escaped parts.
        echo '<span class="kac-group-who">' . ($device_id !== '' ? kovalenko_admin_change_audit_device_badge($device_id, $device) : '') . '</span>';
        echo '<span class="kac-group-meta">';
        if ($account !== '') {
            echo '<span>' . esc_html($account) . '</span>';
        }
        if ($browser !== '') {
            echo '<span>' . esc_html($browser) . '</span>';
        }
        if ($ip_list !== []) {
            echo '<span><code>' . esc_html($ip_list[0]) . '</code>' . (count($ip_list) > 1 ? ' ' . esc_html(sprintf('+%d', count($ip_list) - 1)) : '') . '</span>';
        }
        if (isset($day)) {
            echo '<span>' . esc_html($day) . '</span>';
        }
        echo '</span></div></td></tr>';
    }

    private function has_active_filters(): bool
    {
        return $this->filters['group'] !== ''
            || $this->filters['event'] !== ''
            || $this->filters['user_id'] >= 0
            || $this->filters['device'] !== ''
            || $this->filters['person'] !== ''
            || $this->filters['object_type'] !== ''
            || $this->filters['start_date'] !== ''
            || $this->filters['end_date'] !== ''
            || $this->filters['search'] !== '';
    }

    /**
     * @return array<string, mixed>
     */
    public function get_filters(): array
    {
        return $this->filters;
    }

    /**
     * @param object $item
     */
    protected function column_event($item): string
    {
        $event = (string) $item->event;
        $output = '<span class="dashicons ' . esc_attr(Kovalenko_Admin_Change_Audit_Events::icon($event)) . '" aria-hidden="true"></span> ';
        $output .= '<strong class="kac-summary">' . kovalenko_admin_change_audit_render_summary($item) . '</strong>';
        $repeat = (int) ($item->kac_repeat ?? 1);
        if ($repeat > 1) {
            $first = strtotime((string) $item->kac_first . ' UTC');
            $last = strtotime((string) $item->kac_last . ' UTC');
            $format = (string) get_option('time_format');
            $timezone = Kovalenko_Admin_Change_Audit_Settings::timezone();
            $output .= ' <span class="kac-repeat">×' . esc_html(number_format_i18n($repeat)) . '</span>';
            if ($first !== false && $last !== false) {
                $output .= '<br><span class="description">' . esc_html(sprintf(
                    /* translators: 1: number of logins, 2: first time, 3: last time */
                    __('%1$s logins between %2$s and %3$s', 'kovalenko-admin-change-audit'),
                    number_format_i18n($repeat),
                    (string) wp_date($format, $first, $timezone),
                    (string) wp_date($format, $last, $timezone)
                )) . '</span>';
            }
        }

        $details = kovalenko_admin_change_audit_decode_details(is_string($item->details) ? $item->details : null);
        if ($details !== []) {
            $labels = array_unique(array_column($details, 'label'));
            $output .= '<details class="kac-details"><summary>';
            $output .= esc_html(sprintf(
                /* translators: %s: comma-separated list of changed fields */
                __('Changed: %s', 'kovalenko-admin-change-audit'),
                implode(', ', $labels)
            ));
            $output .= '</summary>' . kovalenko_admin_change_audit_render_details($details) . '</details>';
        }

        $output .= $this->device_details($item);

        return $output . $this->row_actions($this->get_row_actions($item));
    }

    /**
     * @param object $item
     *
     * @return array<string, string>
     */
    private function get_row_actions($item): array
    {
        $actions = [];
        $object_type = (string) $item->object_type;
        $object_id = (int) $item->object_id;

        if ($object_type === 'post' && $object_id > 0 && get_post($object_id) instanceof WP_Post) {
            $edit = get_edit_post_link($object_id);
            if (is_string($edit) && $edit !== '') {
                $actions['edit'] = '<a href="' . esc_url($edit) . '">' . esc_html__('Edit', 'kovalenko-admin-change-audit') . '</a>';
            }
        } elseif ($object_type === 'user' && $object_id > 0 && get_userdata($object_id) instanceof WP_User) {
            $actions['edit'] = '<a href="' . esc_url(get_edit_user_link($object_id)) . '">' . esc_html__('Edit user', 'kovalenko-admin-change-audit') . '</a>';
        }

        if ($object_type !== '' && $object_id > 0) {
            $url = add_query_arg(
                ['object_type' => $object_type, 'object_id' => $object_id],
                kovalenko_admin_change_audit()->admin()->page_url()
            );
            $actions['history'] = '<a href="' . esc_url($url) . '">' . esc_html__('Full history', 'kovalenko-admin-change-audit') . '</a>';
        }

        return $actions;
    }

    /**
     * @param object $item
     */
    protected function column_user($item): string
    {
        $user_id = (int) $item->user_id;
        $filter_url = add_query_arg('user', $user_id, kovalenko_admin_change_audit()->admin()->page_url());

        if ($user_id === 0) {
            [$label, $note] = kovalenko_admin_change_audit_anonymous_actor($item);

            return '<span class="kac-user">' . get_avatar(0, 32, 'mystery', '', ['force_default' => true]) . '<a href="' . esc_url($filter_url) . '">' . esc_html($label) . '</a>'
                . ($note !== '' ? '<br><span class="kac-tag">' . esc_html($note) . '</span>' : '') . '</span>';
        }

        $user = get_userdata($user_id);
        if (! $user instanceof WP_User) {
            $login = (string) $item->user_login !== '' ? (string) $item->user_login : sprintf('#%d', $user_id);

            return '<span class="kac-user">' . get_avatar(0, 32, 'mystery', '', ['force_default' => true])
                . kovalenko_admin_change_audit_pill('<a href="' . esc_url($filter_url) . '">' . esc_html($login) . '</a>', kovalenko_admin_change_audit_user_key($user_id)) . '<br><span class="description">' . esc_html__('Deleted user', 'kovalenko-admin-change-audit') . '</span></span>';
        }

        $roles = wp_roles()->get_names();
        $role = $user->roles !== [] && isset($roles[reset($user->roles)]) ? translate_user_role($roles[reset($user->roles)]) : '';

        return '<span class="kac-user">' . get_avatar($user, 32)
            . kovalenko_admin_change_audit_pill('<a href="' . esc_url($filter_url) . '">' . esc_html($user->display_name) . '</a>', kovalenko_admin_change_audit_user_key($user_id))
            . ($role !== '' ? '<br><span class="description">' . esc_html($role) . '</span>' : '')
            . '</span>';
    }

    /**
     * @param object $item
     */
    protected function column_device($item): string
    {
        $device_id = (string) ($item->device_id ?? '');
        $agent = (string) ($item->user_agent ?? '');
        $none = '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__('Unknown', 'kovalenko-admin-change-audit') . '</span>';

        if ($device_id === '' && $agent === '') {
            return $none;
        }

        $device = $this->devices[$device_id] ?? null;
        $output = '';
        if ($device_id !== '') {
            $output .= kovalenko_admin_change_audit_device_badge($device_id, $device);
        }

        // Parsed browser only; the raw user agent is in the technical details.
        $browser = Kovalenko_Admin_Change_Audit_Devices::describe_user_agent($agent);
        if ($browser !== '' && $device_id !== '') {
            $output .= '<br><span class="description">' . esc_html($browser) . '</span>';
        } elseif ($browser !== '') {
            $output .= '<span class="description">' . esc_html($browser) . '</span>';
        }

        if ($device !== null && (string) $device->same_as !== '') {
            $same = Kovalenko_Admin_Change_Audit_Devices::get((string) $device->same_as);
            $output .= '<br><span class="description kac-same-as">' . esc_html(sprintf(
                /* translators: %s: device name or code */
                __('Probably the same as %s', 'kovalenko-admin-change-audit'),
                Kovalenko_Admin_Change_Audit_Devices::label($same, (string) $device->same_as)
            )) . '</span>';
        }

        return $output;
    }

    /**
     * Session, device ID, fingerprint and user agent, shown in the row details under the activity.
     *
     * @param object $item
     */
    private function device_details($item): string
    {
        $device_id = (string) ($item->device_id ?? '');
        $agent = (string) ($item->user_agent ?? '');
        $device = $this->devices[$device_id] ?? null;

        $rows = [];
        $proxy_ip = (string) ($item->proxy_ip ?? '');
        if ($proxy_ip !== '') {
            $rows[__('Proxy', 'kovalenko-admin-change-audit')] = '<code>' . esc_html($proxy_ip) . '</code>'
                . (Kovalenko_Admin_Change_Audit_Proxy::is_cloudflare($proxy_ip) ? ' ' . esc_html__('(Cloudflare)', 'kovalenko-admin-change-audit') : '');
        }
        if ((string) ($item->session_hash ?? '') !== '') {
            $rows[__('Session', 'kovalenko-admin-change-audit')] = kovalenko_admin_change_audit_pill(esc_html((string) $item->session_hash), 'session:' . (string) $item->session_hash, 'kac-pill-code');
        }
        if ($device_id !== '') {
            $rows[__('Device ID', 'kovalenko-admin-change-audit')] = kovalenko_admin_change_audit_pill(esc_html($device_id), kovalenko_admin_change_audit_device_key($device_id), 'kac-pill-code');
        }
        if ($device !== null && (string) $device->fingerprint !== '') {
            $rows[__('Fingerprint', 'kovalenko-admin-change-audit')] = esc_html(substr((string) $device->fingerprint, 0, 12) . ' (' . Kovalenko_Admin_Change_Audit_Devices::fingerprint_summary($device) . ')');
        }
        if ($agent !== '') {
            $rows[__('User agent', 'kovalenko-admin-change-audit')] = esc_html($agent);
        }

        if ($rows === []) {
            return '';
        }

        $output = '<details class="kac-details kac-device-details kac-tech"><summary>' . esc_html__('Technical details', 'kovalenko-admin-change-audit') . '</summary><table class="widefat striped kac-changes"><tbody>';
        foreach ($rows as $label => $value) {
            // Values are escaped (or built from escaped parts) above.
            $output .= '<tr><th scope="row">' . esc_html($label) . '</th><td>' . $value . '</td></tr>';
        }

        return $output . '</tbody></table></details>';
    }

    /**
     * @param object $item
     */
    protected function column_ip($item): string
    {
        $ip = (string) $item->ip_address;
        if ($ip === '' || $ip === 'Unknown') {
            return '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__('Unknown', 'kovalenko-admin-change-audit') . '</span>';
        }

        $output = '<a href="' . esc_url(add_query_arg('s', $ip, kovalenko_admin_change_audit()->admin()->page_url())) . '"><code>' . esc_html($ip) . '</code></a>';

        $proxy_ip = (string) ($item->proxy_ip ?? '');
        if ($proxy_ip !== '') {
            $output .= '<br><span class="description">' . esc_html(Kovalenko_Admin_Change_Audit_Proxy::is_cloudflare($proxy_ip) ? __('via Cloudflare', 'kovalenko-admin-change-audit') : __('via proxy', 'kovalenko-admin-change-audit')) . '</span>';
        } elseif (Kovalenko_Admin_Change_Audit_Proxy::is_cloudflare($ip)) {
            // Rows written before 3.1 (or with the proxy setting off) stored Cloudflare's address.
            $output .= '<br><span class="description">' . esc_html__('Cloudflare server, not the visitor', 'kovalenko-admin-change-audit') . '</span>';
        }

        return $output;
    }

    /**
     * @param object $item
     */
    protected function column_date($item): string
    {
        $created = (string) $item->created_at;
        $timestamp = strtotime($created . ' UTC');
        if ($timestamp === false) {
            return esc_html($created);
        }

        return '<time datetime="' . esc_attr(gmdate('c', $timestamp)) . '">' . esc_html(kovalenko_admin_change_audit_format_timestamp($created)) . '</time>'
            . '<br><span class="description">' . esc_html(sprintf(
                /* translators: %s: human-readable time difference, e.g. "5 mins" */
                __('%s ago', 'kovalenko-admin-change-audit'),
                human_time_diff($timestamp)
            )) . '</span>';
    }
}
