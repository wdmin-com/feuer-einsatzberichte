<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Plugin and WordPress dashboard widgets, report summaries, and map queue status.
 */
trait FEU_Einsatz_Admin_Dashboard_Trait {
    public function render_dashboard() {
        if (!self::current_user_can_access_plugin_section('dashboard')) {
            $fallback_url = $this->get_first_accessible_plugin_admin_url();

            if ('' !== $fallback_url) {
                wp_safe_redirect($fallback_url);
                exit;
            }

            wp_die(esc_html__('Keine Berechtigung', 'feuer-einsatzberichte'));
        }

        $dashboard_tab = isset($_GET['ops_tab']) ? sanitize_key(wp_unslash($_GET['ops_tab'])) : 'overview';
        if (!in_array($dashboard_tab, ['overview', 'status', 'queue', 'privacy'], true)
            || ('overview' !== $dashboard_tab && (!$this->operations_center || !FEU_Einsatz_Operations_Center::can_view()))
            || ('privacy' === $dashboard_tab && !current_user_can('manage_options'))) {
            $dashboard_tab = 'overview';
        }

        include FEU_EINSATZ_PLUGIN_DIR . 'templates/admin/dashboard.php';
    }

    private function get_generated_map_dashboard_bucket(array $status): string {
        $status_key = sanitize_key((string) ($status['status'] ?? 'idle'));
        $stage = sanitize_key((string) ($status['stage'] ?? ''));

        if ('error' === $status_key) {
            return 'error';
        }

        if ('geocode' === $stage) {
            return 'geocode';
        }

        if ('map' === $stage && in_array($status_key, ['missing', 'queued', 'processing'], true)) {
            return 'map';
        }

        if (in_array($status_key, ['queued', 'processing'], true)) {
            return 'map';
        }

        return 'idle';
    }

    private function get_generated_map_dashboard_status_label(array $status): string {
        $bucket = $this->get_generated_map_dashboard_bucket($status);
        $status_key = sanitize_key((string) ($status['status'] ?? 'idle'));

        if ('error' === $bucket) {
            return __('Fehler', 'feuer-einsatzberichte');
        }

        if ('geocode' === $bucket) {
            return 'processing' === $status_key
                ? __('Geocoding läuft', 'feuer-einsatzberichte')
                : __('Wartet auf Geocoding', 'feuer-einsatzberichte');
        }

        if ('map' === $bucket) {
            if ('missing' === $status_key) {
                return __('Kartenbild fehlt', 'feuer-einsatzberichte');
            }

            return 'processing' === $status_key
                ? __('Karte wird erstellt', 'feuer-einsatzberichte')
                : __('Wartet auf Kartenbild', 'feuer-einsatzberichte');
        }

        return __('Keine Aktion', 'feuer-einsatzberichte');
    }

    private function get_generated_map_dashboard_overview($limit = 6, $scan_limit = 30): array {
        $limit = max(1, absint($limit));
        $scan_limit = max($limit, absint($scan_limit));
        $reports = get_posts([
            'post_type' => FEU_Einsatz_Report_Post_Type::readable_post_types(),
            'post_status' => ['draft', 'future', 'publish', 'pending', 'private'],
            'posts_per_page' => $scan_limit,
            'meta_query' => [
                [
                    'key' => '_feu_einsatz_einsatzbericht',
                    'value' => '1',
                    'compare' => '=',
                ],
            ],
            'orderby' => 'modified',
            'order' => 'DESC',
            'no_found_rows' => true,
        ]);

        $counters = [
            'geocode' => 0,
            'map' => 0,
            'error' => 0,
            'total' => 0,
        ];
        $items = [];

        foreach ($reports as $report) {
            if (!($report instanceof WP_Post)) {
                continue;
            }

            $status = $this->get_generated_map_admin_status((int) $report->ID);
            $bucket = $this->get_generated_map_dashboard_bucket($status);
            $missing_map_image = !$this->has_generated_map_asset((int) $report->ID)
                && 'hidden' !== FEU_Einsatz_Template_Helpers::get_report_map_public_precision((int) $report->ID);

            if ('idle' === $bucket && $missing_map_image) {
                $street = trim((string) get_post_meta((int) $report->ID, '_feu_einsatz_strasse', true));
                $latitude = trim((string) get_post_meta((int) $report->ID, '_feu_einsatz_latitude', true));
                $longitude = trim((string) get_post_meta((int) $report->ID, '_feu_einsatz_longitude', true));

                if ('' !== $street || (is_numeric($latitude) && is_numeric($longitude))) {
                    $bucket = 'map';
                    $status['status'] = 'missing';
                    $status['stage'] = 'map';
                    $status['message'] = __('Für diesen Einsatzbericht wurde noch kein Kartenbild erzeugt.', 'feuer-einsatzberichte');
                }
            }

            if (!in_array($bucket, ['geocode', 'map', 'error'], true)) {
                continue;
            }

            $counters[$bucket]++;
            $counters['total']++;

            $status['bucket'] = $bucket;
            $status['dashboard_label'] = $this->get_generated_map_dashboard_status_label($status);

            $items[] = [
                'post' => $report,
                'status' => $status,
            ];
        }

        $priority = ['error' => 0, 'geocode' => 1, 'map' => 2];
        usort($items, static function ($left, $right) use ($priority) {
            return $priority[$left['status']['bucket']] <=> $priority[$right['status']['bucket']];
        });

        return [
            'items' => array_slice($items, 0, $limit),
            'counters' => $counters,
        ];
    }

    private function current_user_can_manage_generated_map($post_id = 0) {
        $post_id = absint($post_id);

        if (!current_user_can('edit_posts')) {
            return false;
        }

        if ($post_id > 0 && !current_user_can('edit_post', $post_id)) {
            return false;
        }

        return true;
    }

    public function render_wp_dashboard_statistics_widget(): void {
        $total_reports = (int) $this->db->count_report_posts();
        $current_year = (int) current_time('Y');
        $reports_this_year = (int) $this->db->count_report_posts($current_year);
        $participants_total = count($this->db->get_participants([
            'include_archived' => false,
            'include_deleted' => false,
        ]));
        $categories_total = count(FEU_Einsatz_Report_Taxonomy::get_selected_ids());

        echo '<p class="feu-einsatz-dashboard-widget-note">' . esc_html__('Die wichtigsten Kennzahlen direkt auf dem WordPress-Dashboard.', 'feuer-einsatzberichte') . '</p>';
        echo '<div class="feu-einsatz-dashboard-widget-grid">';
        echo '<div class="feu-einsatz-dashboard-stat"><strong>' . esc_html($total_reports) . '</strong><span>' . esc_html__('Einsätze gesamt', 'feuer-einsatzberichte') . '</span></div>';
        echo '<div class="feu-einsatz-dashboard-stat"><strong>' . esc_html($reports_this_year) . '</strong><span>' . esc_html(sprintf(__('Einsätze %d', 'feuer-einsatzberichte'), $current_year)) . '</span></div>';
        echo '<div class="feu-einsatz-dashboard-stat"><strong>' . esc_html($participants_total) . '</strong><span>' . esc_html__('Aktive Mitglieder', 'feuer-einsatzberichte') . '</span></div>';
        echo '<div class="feu-einsatz-dashboard-stat"><strong>' . esc_html($categories_total) . '</strong><span>' . esc_html__('Konfigurierte Einsatzstichworte', 'feuer-einsatzberichte') . '</span></div>';
        echo '</div>';

        if (self::current_user_can_access_plugin_section('statistics')) {
            echo '<div class="feu-einsatz-dashboard-widget-links">';
            echo '<a class="button button-secondary" href="' . esc_url(admin_url('admin.php?page=feu-einsatz-statistiken')) . '">' . esc_html__('Statistiken öffnen', 'feuer-einsatzberichte') . '</a>';
            echo '</div>';
        }
    }

    public function render_wp_dashboard_map_queue_widget(): void {
        $flash_type = isset($_GET['feu_map_generation']) ? sanitize_key(wp_unslash($_GET['feu_map_generation'])) : '';
        $flash_message = isset($_GET['feu_map_message']) ? sanitize_text_field(rawurldecode(wp_unslash($_GET['feu_map_message']))) : '';
        $map_queue_overview = $this->get_generated_map_dashboard_overview(6, 30);
        $items = isset($map_queue_overview['items']) && is_array($map_queue_overview['items']) ? $map_queue_overview['items'] : [];
        $counters = isset($map_queue_overview['counters']) && is_array($map_queue_overview['counters']) ? $map_queue_overview['counters'] : ['geocode' => 0, 'map' => 0, 'error' => 0, 'total' => 0];

        if ('' !== $flash_message && in_array($flash_type, ['success', 'error'], true)) {
            echo '<div class="notice inline ' . ('success' === $flash_type ? 'notice-success' : 'notice-error') . '"><p>' . esc_html($flash_message) . '</p></div>';
        }

        echo '<p class="feu-einsatz-dashboard-widget-note">' . esc_html(sprintf(
            __('Geocoding: %1$d | Kartenbild: %2$d | Fehler: %3$d', 'feuer-einsatzberichte'),
            (int) ($counters['geocode'] ?? 0),
            (int) ($counters['map'] ?? 0),
            (int) ($counters['error'] ?? 0)
        )) . '</p>';

        if (empty($items)) {
            echo '<p>' . esc_html__('Aktuell warten keine Berichte auf Geocoding oder Kartenbild-Generierung.', 'feuer-einsatzberichte') . '</p>';
            return;
        }

        echo '<div class="feu-einsatz-dashboard-mapqueue-list">';

        foreach ($items as $item) {
            $report = $item['post'];
            $status = $item['status'];
            $post_id = (int) $report->ID;
            $status_key = sanitize_key((string) ($status['bucket'] ?? 'idle'));
            $actual_status = sanitize_key((string) ($status['status'] ?? 'idle'));
            $status_label = (string) ($status['dashboard_label'] ?? __('Status', 'feuer-einsatzberichte'));

            echo '<div class="feu-einsatz-dashboard-mapqueue-item">';
            echo '<div class="feu-einsatz-dashboard-mapqueue-main">';
            echo '<div class="feu-einsatz-dashboard-mapqueue-head">';
            echo '<a class="feu-einsatz-dashboard-mapqueue-title" href="' . esc_url($this->get_internal_report_edit_url($post_id)) . '">' . esc_html(get_the_title($post_id)) . '</a>';
            echo '<span class="feu-einsatz-dashboard-mapqueue-status feu-einsatz-dashboard-mapqueue-status--' . esc_attr($status_key) . '">' . esc_html($status_label) . '</span>';
            echo '</div>';
            echo '<div class="feu-einsatz-dashboard-mapqueue-meta">' . esc_html((string) ($status['message'] ?? '')) . '</div>';
            echo '</div>';
            echo '<div class="feu-einsatz-dashboard-mapqueue-actions">';
            echo '<a class="button button-secondary button-small" href="' . esc_url($this->get_internal_report_edit_url($post_id)) . '">' . esc_html__('Bearbeiten', 'feuer-einsatzberichte') . '</a>';
            if (!in_array($actual_status, ['queued', 'processing'], true)) {
                echo '<form class="feu-einsatz-dashboard-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('feu_einsatz_generate_map_image_now_' . $post_id);
                echo '<input type="hidden" name="action" value="feu_einsatz_generate_map_image_now" />';
                echo '<input type="hidden" name="post_id" value="' . esc_attr((string) $post_id) . '" />';
                echo '<input type="hidden" name="redirect_to" value="' . esc_attr(admin_url('index.php')) . '" />';
                echo '<button type="submit" class="button button-primary button-small">' . esc_html__('Jetzt generieren', 'feuer-einsatzberichte') . '</button>';
                echo '</form>';
            }
            echo '</div>';
            echo '</div>';
        }

        echo '</div>';
    }

    public function render_wp_dashboard_recent_reports_widget(): void {
        $recent_reports = (array) $this->db->get_recent_reports(5);

        if (empty($recent_reports)) {
            echo '<p>' . esc_html__('Noch keine Einsatzberichte vorhanden.', 'feuer-einsatzberichte') . '</p>';
            return;
        }

        echo '<div class="feu-einsatz-dashboard-recent-list">';

        foreach ($recent_reports as $report) {
            $report_id = isset($report->ID) ? (int) $report->ID : 0;
            $title = $report_id ? get_the_title($report_id) : '';
            $status = $report_id ? get_post_status($report_id) : '';
            $status_object = $status ? get_post_status_object($status) : null;
            $street = FEU_Einsatz_Template_Helpers::strip_house_number_from_street((string) ($report->street ?? ''));
            $event_date = (string) ($report->event_date ?? '');
            $event_time = trim((string) ($report->event_time ?? ''));
            $has_generated_map = $report_id > 0 && $this->has_generated_map_asset($report_id);
            $map_is_public = $report_id > 0 && 'hidden' !== FEU_Einsatz_Template_Helpers::get_report_map_public_precision($report_id);
            $date_label = '';

            if ('' !== $event_date) {
                $date_value = DateTimeImmutable::createFromFormat('!Y-m-d', substr($event_date, 0, 10), wp_timezone());
                $date_label = $date_value instanceof DateTimeImmutable ? $date_value->format('d.m.Y') : $event_date;
                if (preg_match('/^\d{2}:\d{2}$/', $event_time)) {
                    $date_label .= ' ' . $event_time;
                }
            }

            echo '<div class="feu-einsatz-dashboard-recent-item">';
            echo '<div class="feu-einsatz-dashboard-recent-top">';
            echo '<div>';
            echo '<a class="feu-einsatz-dashboard-recent-title" href="' . esc_url($this->get_internal_report_edit_url($report_id)) . '">' . esc_html($title) . '</a>';
            if ($date_label || $street) {
                echo '<div class="feu-einsatz-dashboard-recent-meta">';
                echo esc_html(trim($date_label . ($date_label && $street ? ' · ' : '') . $street));
                echo '</div>';
            }
            echo '</div>';
            if ($status_object) {
                echo '<span class="button button-small" aria-disabled="true">' . esc_html($status_object->label) . '</span>';
            }
            echo '</div>';
            echo '<div class="feu-einsatz-dashboard-recent-actions">';
            echo '<a class="button button-secondary button-small" href="' . esc_url($this->get_internal_report_edit_url($report_id)) . '">' . esc_html__('Bearbeiten', 'feuer-einsatzberichte') . '</a>';
            echo '<a class="button button-small" href="' . esc_url(get_permalink($report_id)) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Ansehen', 'feuer-einsatzberichte') . '</a>';
            if (!$has_generated_map && $map_is_public) {
                echo '<form class="feu-einsatz-dashboard-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('feu_einsatz_generate_map_image_now_' . $report_id);
                echo '<input type="hidden" name="action" value="feu_einsatz_generate_map_image_now" />';
                echo '<input type="hidden" name="post_id" value="' . esc_attr((string) $report_id) . '" />';
                echo '<input type="hidden" name="redirect_to" value="' . esc_attr(admin_url('index.php')) . '" />';
                echo '<button type="submit" class="button button-primary button-small">' . esc_html__('Karte generieren', 'feuer-einsatzberichte') . '</button>';
                echo '</form>';
            }
            echo '</div>';
            echo '</div>';
        }

        echo '</div>';
    }
}
