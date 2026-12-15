<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Report editing, creation, URL review, and submission handlers for FEU_Einsatz_Admin.
 *
 * Methods remain on FEU_Einsatz_Admin so WordPress hooks and integrations keep
 * their existing callbacks during the incremental controller split.
 */
trait FEU_Einsatz_Admin_Report_Workflow_Trait {
    private function get_editable_report($post_id) {
        $post_id = absint($post_id);
        $post = $post_id ? get_post($post_id) : null;

        if (!$this->is_einsatzbericht_post($post)) {
            return null;
        }

        if (!self::current_user_can_access_plugin_section('create_report')) {
            return null;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return null;
        }

        return $post;
    }

    private function get_primary_report_category($selected_categories = []) {
        $primary = null;
        $primary_depth = -1;
        foreach ((array) $selected_categories as $category_id) {
            $taxonomy = FEU_Einsatz_Report_Taxonomy::enabled() ? FEU_Einsatz_Report_Taxonomy::TAXONOMY : 'category';
            $category = get_term(absint($category_id), $taxonomy);
            if (!$category || is_wp_error($category) || '' === trim((string) $category->name)) {
                continue;
            }
            $depth = count(get_ancestors($category->term_id, $taxonomy));
            if ($depth > $primary_depth) {
                $primary = $category;
                $primary_depth = $depth;
            }
        }

        return $primary;
    }

    private function build_default_report_title_from_request($selected_categories = [], $street_override = null) {
        $street = null === $street_override
            ? (isset($_POST['feu_einsatz_strasse']) ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_strasse'])) : '')
            : sanitize_text_field($street_override);
        $street = FEU_Einsatz_Template_Helpers::strip_house_number_from_street($street);
        $category = $this->get_primary_report_category($selected_categories);
        $category_label = $category ? trim((string) $category->name) : '';

        $parts = [];

        if ('' !== $category_label) {
            $parts[] = $category_label;
        } elseif ('' !== $street) {
            $parts[] = __('Einsatzbericht', 'feuer-einsatzberichte');
        }

        if ('' !== $street) {
            $parts[] = $street;
        }

        if (!empty($parts)) {
            return implode(' - ', $parts);
        }

        return __('Neuer Einsatzbericht', 'feuer-einsatzberichte');
    }

    private function get_report_url_review_payload(string $title, string $street, array $selected_categories, int $requested_primary_id, int $post_id): array {
        if ($post_id) {
            $post = get_post($post_id);
            if ($post instanceof WP_Post && '' !== (string) $post->post_name) {
                return ['status' => 'fixed', 'url' => get_permalink($post_id)];
            }
            if (!($post instanceof WP_Post) || FEU_Einsatz_Report_Post_Type::POST_TYPE !== $post->post_type) {
                return ['status' => 'legacy', 'url' => ''];
            }
        }

        $eligible_ids = [];
        foreach ($selected_categories as $category_id) {
            if (FEU_Einsatz_Report_Post_Type::resolve_primary_category([(int) $category_id]) instanceof WP_Term) {
                $eligible_ids[] = (int) $category_id;
            }
        }
        if (!$eligible_ids
            || ($requested_primary_id && !in_array($requested_primary_id, $eligible_ids, true))
            || (count($eligible_ids) > 1 && !$requested_primary_id)) {
            return ['status' => 'missing_category', 'url' => ''];
        }
        $primary = FEU_Einsatz_Report_Post_Type::resolve_primary_category(
            $requested_primary_id ? [$requested_primary_id] : $eligible_ids
        );
        if (!($primary instanceof WP_Term)) {
            return ['status' => 'missing_category', 'url' => ''];
        }
        $effective_title = '' !== trim($title)
            ? $title
            : $this->build_default_report_title_from_request($selected_categories, $street);
        $slug = sanitize_title($effective_title);
        if ('' === $slug) {
            return ['status' => 'unavailable', 'url' => ''];
        }
        // WordPress assigns a unique post_name when saving. Preview the same
        // suffix it will use instead of rejecting legitimate repeated titles.
        $slug = wp_unique_post_slug(
            $slug,
            $post_id,
            'publish',
            FEU_Einsatz_Report_Post_Type::POST_TYPE,
            0
        );
        return [
            'status' => 'available',
            'url' => home_url(user_trailingslashit('einsaetze/' . $primary->slug . '/' . $slug)),
        ];
    }

    public function ajax_review_report_url(): void {
        if (!check_ajax_referer('feu_einsatz_review_report_url', 'nonce', false)
            || !self::current_user_can_access_plugin_section('create_report')
            || !current_user_can('edit_posts')) {
            wp_send_json_error(['message' => __('Keine Berechtigung', 'feuer-einsatzberichte')], 403);
        }
        $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;
        if ($post_id && !$this->get_editable_report($post_id)) {
            wp_send_json_error(['message' => __('Einsatzbericht nicht gefunden oder keine Berechtigung.', 'feuer-einsatzberichte')], 403);
        }
        $submitted_categories = isset($_POST['post_category']) ? array_map('absint', (array) wp_unslash($_POST['post_category'])) : [];
        $allowed_ids = array_map('absint', wp_list_pluck($this->get_available_report_categories($post_id), 'term_id'));
        $selected_categories = array_values(array_unique(array_intersect($submitted_categories, $allowed_ids)));
        $title = isset($_POST['post_title']) ? sanitize_text_field(wp_unslash($_POST['post_title'])) : '';
        $street = isset($_POST['street']) ? sanitize_text_field(wp_unslash($_POST['street'])) : '';
        $requested_primary_id = isset($_POST['primary_category']) ? absint(wp_unslash($_POST['primary_category'])) : 0;
        wp_send_json_success($this->get_report_url_review_payload($title, $street, $selected_categories, $requested_primary_id, $post_id));
    }

    public function ajax_validate_recovery_gallery(): void {
        if (!check_ajax_referer('feu_einsatz_validate_recovery_gallery', 'nonce', false)
            || !self::current_user_can_access_plugin_section('create_report')
            || !current_user_can('edit_posts')) {
            wp_send_json_error(['message' => __('Keine Berechtigung', 'feuer-einsatzberichte')], 403);
        }
        $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;
        if ($post_id && !$this->get_editable_report($post_id)) {
            wp_send_json_error(['message' => __('Einsatzbericht nicht gefunden oder keine Berechtigung.', 'feuer-einsatzberichte')], 403);
        }
        $ids = isset($_POST['ids']) ? array_values(array_unique(array_filter(array_map('absint', (array) wp_unslash($_POST['ids']))))) : [];
        if (count($ids) > 100) {
            wp_send_json_error(['message' => __('Zu viele Fotos zur Prüfung.', 'feuer-einsatzberichte')], 400);
        }
        $valid_ids = array_values(array_filter($ids, [$this, 'is_valid_gallery_attachment']));
        wp_send_json_success(['validIds' => $valid_ids]);
    }

    private function build_default_report_description_from_request($selected_categories = []) {
        $category = $this->get_primary_report_category($selected_categories);
        $street = isset($_POST['feu_einsatz_strasse'])
            ? FEU_Einsatz_Template_Helpers::strip_house_number_from_street(sanitize_text_field(wp_unslash($_POST['feu_einsatz_strasse'])))
            : '';
        $city = isset($_POST['feu_einsatz_stadt']) ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_stadt'])) : '';
        $district = isset($_POST['feu_einsatz_stadtteil']) ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_stadtteil'])) : '';
        $date = isset($_POST['feu_einsatz_datum']) ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_datum'])) : '';
        if (!$category || '' === $street || '' === $city || !$this->is_valid_report_date_input($date)) {
            return '';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = substr($date, 8, 2) . '.' . substr($date, 5, 2) . '.' . substr($date, 0, 4);
        }
        $description = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags((string) $category->description), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $description = rtrim($description, " .\t\n\r\0\x0B");
        $intro = trim((string) $category->name) . ('' !== $description ? ' - ' . $description : '');
        $place = trim($city . (' ' . trim($district)));

        return $intro . ' auf der ' . $street . ' in ' . $place . ' am ' . $date . '.';
    }


    public function render_create_report() {
        if (!self::current_user_can_access_plugin_section('create_report') || !current_user_can('edit_posts')) {
            wp_die(esc_html__('Keine Berechtigung', 'feuer-einsatzberichte'));
        }

        $post = new stdClass();
        $post->ID = 0;
        $post->post_status = 'draft';
        $post->post_content = '';
        $report_categories = $this->get_available_report_categories();
        $active_report_category_ids = array_map('absint', wp_list_pluck($report_categories, 'term_id'));
        $created_report_id = isset($_GET['created_report']) ? absint(wp_unslash($_GET['created_report'])) : 0;
        $created_report_status = isset($_GET['created_status']) ? sanitize_key(wp_unslash($_GET['created_status'])) : '';
        $is_edit_mode = false;
        $success_notice = [];
        if ($created_report_id) {
            $success_notice = [
                'message' => 'future' === $created_report_status
                    ? __('Einsatzbericht wurde im Plugin gespeichert und als geplanter Beitrag angelegt.', 'feuer-einsatzberichte')
                    : ('pending' === $created_report_status
                        ? __('Einsatzbericht wurde zur Prüfung eingereicht.', 'feuer-einsatzberichte')
                    : ('publish' === $created_report_status
                        ? __('Einsatzbericht wurde im Plugin erstellt und veröffentlicht.', 'feuer-einsatzberichte')
                        : __('Einsatzbericht wurde im Plugin als Entwurf gespeichert.', 'feuer-einsatzberichte'))),
                'view_url' => get_permalink($created_report_id),
                'plugin_edit_url' => $this->get_internal_report_edit_url($created_report_id),
                'standard_edit_url' => $this->get_standard_report_edit_url($created_report_id),
            ];
        }

        include FEU_EINSATZ_PLUGIN_DIR . 'templates/admin/report-create.php';
    }

    public function render_edit_report() {
        $this->enforce_plugin_section_access('create_report');

        $post_id = isset($_GET['post']) ? absint(wp_unslash($_GET['post'])) : 0;
        $post = $this->get_editable_report($post_id);

        if (!$post) {
            wp_die(esc_html__('Einsatzbericht nicht gefunden oder keine Berechtigung.', 'feuer-einsatzberichte'));
        }

        $report_categories = $this->get_available_report_categories($post_id);
        $active_report_category_ids = array_map('absint', wp_list_pluck($this->get_available_report_categories(), 'term_id'));
        $is_edit_mode = true;
        $updated_report_id = isset($_GET['updated_report']) ? absint(wp_unslash($_GET['updated_report'])) : 0;
        $updated_report_status = isset($_GET['updated_status']) ? sanitize_key(wp_unslash($_GET['updated_status'])) : '';
        $success_notice = [];
        if ($updated_report_id === $post->ID) {
            $success_notice = [
                'message' => 'future' === $updated_report_status
                    ? __('Einsatzbericht wurde im Plugin aktualisiert und bleibt geplant.', 'feuer-einsatzberichte')
                    : ('pending' === $updated_report_status
                        ? __('Einsatzbericht wartet auf Prüfung.', 'feuer-einsatzberichte')
                    : ('publish' === $updated_report_status
                        ? __('Einsatzbericht wurde im Plugin aktualisiert und veröffentlicht.', 'feuer-einsatzberichte')
                        : __('Einsatzbericht wurde im Plugin als Entwurf aktualisiert.', 'feuer-einsatzberichte'))),
                'view_url' => get_permalink($post->ID),
                'plugin_edit_url' => $this->get_internal_report_edit_url($post->ID),
                'standard_edit_url' => $this->get_standard_report_edit_url($post->ID),
            ];
        }

        include FEU_EINSATZ_PLUGIN_DIR . 'templates/admin/report-create.php';
    }

    public function handle_create_report() {
        if (!self::current_user_can_access_plugin_section('create_report') || !current_user_can('edit_posts')) {
            wp_die(esc_html__('Keine Berechtigung', 'feuer-einsatzberichte'));
        }

        check_admin_referer('feu_einsatz_create_report', 'feu_einsatz_create_report_nonce');
        $validation = $this->validate_report_submission_request();

        if (!empty($validation['errors'])) {
            $this->abort_invalid_report_submission($validation['errors'], 'report_create_validation');
        }

        $title = isset($_POST['post_title']) ? sanitize_text_field(wp_unslash($_POST['post_title'])) : '';
        $content = isset($_POST['post_content']) ? wp_kses_post(wp_unslash($_POST['post_content'])) : '';
        $requested_status = isset($_POST['feu_einsatz_report_status'])
            ? sanitize_key(wp_unslash($_POST['feu_einsatz_report_status']))
            : 'draft';
        $status = in_array($requested_status, ['publish', 'pending'], true) ? $requested_status : 'draft';

        if ('publish' === $status && !current_user_can('publish_posts')) {
            $status = 'pending';
        }

        $selected_categories = isset($validation['categories']) && is_array($validation['categories'])
            ? array_values(array_map('absint', $validation['categories']))
            : [];
        $eligible_category_ids = [];
        foreach ($selected_categories as $selected_category_id) {
            if (FEU_Einsatz_Report_Post_Type::resolve_primary_category([$selected_category_id]) instanceof WP_Term) {
                $eligible_category_ids[] = $selected_category_id;
            }
        }
        $requested_primary_id = isset($_POST['feu_einsatz_primary_category'])
            ? absint(wp_unslash($_POST['feu_einsatz_primary_category']))
            : 0;
        if (($requested_primary_id && !in_array($requested_primary_id, $eligible_category_ids, true))
            || (count($eligible_category_ids) > 1 && !$requested_primary_id)) {
            $this->abort_invalid_report_submission(
                [__('Bei mehreren Einsatzstichworten bitte die Hauptkategorie für die URL auswählen.', 'feuer-einsatzberichte')],
                'report_primary_category'
            );
        }
        $primary_category = FEU_Einsatz_Report_Post_Type::resolve_primary_category(
            $requested_primary_id ? [$requested_primary_id] : $eligible_category_ids
        );
        if (!($primary_category instanceof WP_Term)) {
            $this->abort_invalid_report_submission(
                [__('Bitte ein Einsatzstichwort unter der Hauptkategorie Einsätze auswählen.', 'feuer-einsatzberichte')],
                'report_primary_category'
            );
        }
        $availability_request = $this->get_report_availability_request();
        $availability_datetime = $this->get_report_availability_datetime($availability_request);
        $event_datetime = $this->get_report_event_datetime_from_validation($validation);
        $request_street = isset($_POST['feu_einsatz_strasse']) ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_strasse'])) : '';

        if ('' === $title) {
            $title = $this->build_default_report_title_from_request($selected_categories);
        }
        if ('' === trim(wp_strip_all_tags($content))) {
            $content = $this->build_default_report_description_from_request($selected_categories);
        }

        $_POST['feu_einsatz_is_einsatzbericht'] = '1';

        $postarr = [
            'post_type' => FEU_Einsatz_Report_Post_Type::POST_TYPE,
            'post_status' => $status,
            'post_title' => $title,
            'post_content' => $content,
            'post_author' => get_current_user_id(),
        ];

        if ($event_datetime instanceof DateTimeImmutable) {
            $event_post_date = $event_datetime->format('Y-m-d H:i:s');
            $postarr['post_date'] = $event_post_date;
            $postarr['post_date_gmt'] = get_gmt_from_date($event_post_date);
        }

        if (!FEU_Einsatz_Report_Taxonomy::enabled() && !empty($selected_categories)) {
            $postarr['post_category'] = $selected_categories;
        }

        if ('publish' === $status && 'sofort' !== $availability_request['mode']) {
            $scheduled_date = $availability_datetime->format('Y-m-d H:i:s');

            $postarr['post_date'] = $scheduled_date;
            $postarr['post_date_gmt'] = get_gmt_from_date($scheduled_date);
            $postarr['post_status'] = ($availability_datetime > new DateTimeImmutable('now', wp_timezone())) ? 'future' : 'publish';
        }

        $defer_publication_until_map = $this->should_defer_publication_until_map_ready(
            $postarr['post_status'],
            $request_street,
            0,
            true
        );
        $deferred_target_status = $postarr['post_status'];
        $deferred_target_postarr = $postarr;

        if ($defer_publication_until_map) {
            $postarr['post_status'] = 'draft';
            unset($postarr['post_date'], $postarr['post_date_gmt']);
        }

        remove_action('save_post', [$this, 'save_post_data'], 10);
        try {
            $post_id = wp_insert_post($postarr, true);
        } finally {
            add_action('save_post', [$this, 'save_post_data'], 10, 3);
        }

        if (is_wp_error($post_id)) {
            FEU_Einsatz_Logger::log_runtime_error(
                'report_create_insert_failed',
                __('Einsatzbericht konnte nicht erstellt werden.', 'feuer-einsatzberichte'),
                ['message' => $post_id->get_error_message()]
            );
            wp_die(esc_html($post_id->get_error_message()));
        }

        update_post_meta($post_id, '_feu_einsatz_einsatzbericht', '1');
        FEU_Einsatz_Report_Post_Type::set_category_permalink_meta((int) $post_id, $primary_category);
        if (FEU_Einsatz_Report_Taxonomy::enabled()) {
            $assigned_terms = FEU_Einsatz_Report_Taxonomy::set_report_terms((int) $post_id, $selected_categories);
            if (is_wp_error($assigned_terms)) {
                wp_delete_post((int) $post_id, true);
                wp_die(esc_html($assigned_terms->get_error_message()));
            }
        } else {
            wp_set_post_categories($post_id, $selected_categories, false);
        }
        $this->save_einsatz_details($post_id, $validation['geocoded_data']);

        $strasse = (string) get_post_meta($post_id, '_feu_einsatz_strasse', true);
        $plz = (string) get_post_meta($post_id, '_feu_einsatz_plz', true);
        $stadt = (string) get_post_meta($post_id, '_feu_einsatz_stadt', true);

        if ((empty(get_post_meta($post_id, '_feu_einsatz_latitude', true)) || empty(get_post_meta($post_id, '_feu_einsatz_longitude', true))) && '' !== trim($strasse)) {
            $this->schedule_background_geocode($post_id);
        }

        $this->save_teilnehmer($post_id);
        $this->save_organisationen($post_id);
        $this->save_gallery($post_id);
        $this->db->invalidate_statistics_dashboard_cache();
        $this->report_share->queue_share_card_generation($post_id);
        $this->store_report_availability_meta($post_id, $availability_request, $availability_datetime);
        if ($defer_publication_until_map) {
            $this->store_generated_map_publish_hold($post_id, $deferred_target_status, $deferred_target_postarr);
        } else {
            $this->clear_generated_map_publish_hold($post_id);
        }

        $has_preview_image = $this->has_generated_map_asset($post_id);

        $map_generation_queued = false;

        if (!$has_preview_image) {
            $map_generation_queued = $this->maybe_queue_generated_map_preview_generation(
                $post_id,
                $strasse,
                $plz,
                $stadt,
                true,
                $this->get_generated_map_generation_delay_seconds(),
                'report_create'
            );
        }

        if (
            $defer_publication_until_map
            && !$map_generation_queued
            && $this->has_current_generated_map_signature($post_id, $strasse, $plz, $stadt)
        ) {
            $this->maybe_release_deferred_publication($post_id);
        }

        // Use the actual post status (may differ from $postarr if a deferred release just ran).
        $actual_post = get_post($post_id);
        $actual_status = ($actual_post instanceof WP_Post) ? $actual_post->post_status : $postarr['post_status'];

        $created_report = $this->get_report_log_payload($post_id);

        FEU_Einsatz_Logger::log(
            'report_created',
            'report',
            $post_id,
            __('Einsatzbericht erstellt', 'feuer-einsatzberichte'),
            [
                'status' => $actual_status,
                'title' => get_the_title($post_id),
                'street' => $created_report['street'] ?? '',
                'house_number' => $created_report['house_number'] ?? '',
                'plz' => $created_report['plz'] ?? '',
                'city' => $created_report['city'] ?? '',
                'date' => $created_report['date'] ?? '',
                'time' => $created_report['time'] ?? '',
                'categories' => $created_report['categories'] ?? $selected_categories,
                'category_labels' => $created_report['category_labels'] ?? [],
                'comments_enabled' => $created_report['comments_enabled'] ?? ('1' === (string) get_post_meta($post_id, '_feu_einsatz_comments_enabled', true)),
            ]
        );

        $redirect_url = add_query_arg(
            [
                'page' => 'feu-einsatz-neuer-bericht',
                'created_report' => absint($post_id),
                'created_status' => sanitize_key($actual_status),
                'map_pending' => ($defer_publication_until_map && $map_generation_queued) ? 1 : 0,
            ],
            admin_url('admin.php')
        );

        wp_safe_redirect($redirect_url);
        exit;
    }

    public function handle_update_report() {
        check_admin_referer('feu_einsatz_update_report', 'feu_einsatz_update_report_nonce');

        $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;
        $post = $this->get_editable_report($post_id);

        if (!$post) {
            wp_die(esc_html__('Einsatzbericht nicht gefunden oder keine Berechtigung.', 'feuer-einsatzberichte'));
        }

        $report_before = $this->get_report_log_payload($post_id);
        $validation = $this->validate_report_submission_request($post_id);

        if (!empty($validation['errors'])) {
            $this->abort_invalid_report_submission($validation['errors'], 'report_update_validation');
        }

        $title = isset($_POST['post_title']) ? sanitize_text_field(wp_unslash($_POST['post_title'])) : '';
        $content = isset($_POST['post_content']) ? wp_kses_post(wp_unslash($_POST['post_content'])) : '';
        // An implicit form submit must not unpublish an existing report.
        $requested_status = isset($_POST['feu_einsatz_report_status'])
            ? sanitize_key(wp_unslash($_POST['feu_einsatz_report_status']))
            : (in_array($post->post_status, ['publish', 'future'], true) ? 'publish' : ('pending' === $post->post_status ? 'pending' : 'draft'));
        $status = in_array($requested_status, ['publish', 'pending'], true) ? $requested_status : 'draft';

        if ('publish' === $status && !current_user_can('publish_posts')) {
            $status = 'pending';
        }

        $selected_categories = isset($validation['categories']) && is_array($validation['categories'])
            ? array_values(array_map('absint', $validation['categories']))
            : [];
        $editable_primary = FEU_Einsatz_Report_Post_Type::POST_TYPE === $post->post_type
            && '' === (string) $post->post_name;
        $primary_category = null;
        if ($editable_primary) {
            $eligible_category_ids = [];
            foreach ($selected_categories as $selected_category_id) {
                if (FEU_Einsatz_Report_Post_Type::resolve_primary_category([$selected_category_id]) instanceof WP_Term) {
                    $eligible_category_ids[] = $selected_category_id;
                }
            }
            $requested_primary_id = isset($_POST['feu_einsatz_primary_category'])
                ? absint(wp_unslash($_POST['feu_einsatz_primary_category']))
                : 0;
            if (($requested_primary_id && !in_array($requested_primary_id, $eligible_category_ids, true))
                || (count($eligible_category_ids) > 1 && !$requested_primary_id)) {
                $this->abort_invalid_report_submission(
                    [__('Bei mehreren Einsatzstichworten bitte die Hauptkategorie für die URL auswählen.', 'feuer-einsatzberichte')],
                    'report_primary_category'
                );
            }
            $primary_category = FEU_Einsatz_Report_Post_Type::resolve_primary_category(
                $requested_primary_id ? [$requested_primary_id] : $eligible_category_ids
            );
            if (!($primary_category instanceof WP_Term)) {
                $this->abort_invalid_report_submission(
                    [__('Bitte ein Einsatzstichwort unter der Hauptkategorie Einsätze auswählen.', 'feuer-einsatzberichte')],
                    'report_primary_category'
                );
            }
        }
        if (
            FEU_Einsatz_Report_Post_Type::POST_TYPE === $post->post_type
            && !$editable_primary
            && 'category' === (string) get_post_meta($post_id, FEU_Einsatz_Report_Post_Type::URL_SCHEME_META, true)
        ) {
            $fixed_primary_id = FEU_Einsatz_Report_Taxonomy::enabled()
                ? (int) get_post_meta($post_id, FEU_Einsatz_Report_Taxonomy::PRIMARY_META, true)
                : (int) get_post_meta($post_id, FEU_Einsatz_Report_Post_Type::PRIMARY_CATEGORY_META, true);
            if ($fixed_primary_id && !in_array($fixed_primary_id, $selected_categories, true)) {
                $this->abort_invalid_report_submission(
                    [__('Die Hauptkategorie gehört zur veröffentlichten URL und darf nicht entfernt werden.', 'feuer-einsatzberichte')],
                    'report_fixed_permalink_category'
                );
            }
        }
        $availability_request = $this->get_report_availability_request();
        $availability_datetime = $this->get_report_availability_datetime($availability_request);
        $event_datetime = $this->get_report_event_datetime_from_validation($validation, $post_id);
        $request_street = isset($_POST['feu_einsatz_strasse']) ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_strasse'])) : '';

        if ('' === $title) {
            $title = $this->build_default_report_title_from_request($selected_categories);
        }
        if ('' === trim(wp_strip_all_tags($content))) {
            $content = $this->build_default_report_description_from_request($selected_categories);
        }

        $_POST['feu_einsatz_is_einsatzbericht'] = '1';

        $postarr = [
            'ID' => $post_id,
            'post_title' => $title,
            'post_content' => $content,
            'post_status' => $status,
        ];

        if ($event_datetime instanceof DateTimeImmutable) {
            $event_post_date = $event_datetime->format('Y-m-d H:i:s');
            $postarr['post_date'] = $event_post_date;
            $postarr['post_date_gmt'] = get_gmt_from_date($event_post_date);
        }

        if ('publish' === $status && 'sofort' !== $availability_request['mode']) {
            $scheduled_date = $availability_datetime->format('Y-m-d H:i:s');

            $postarr['post_date'] = $scheduled_date;
            $postarr['post_date_gmt'] = get_gmt_from_date($scheduled_date);
            $postarr['post_status'] = ($availability_datetime > new DateTimeImmutable('now', wp_timezone())) ? 'future' : 'publish';
        } elseif ('publish' === $status && 'future' === $post->post_status && !isset($postarr['post_date'])) {
            $postarr['post_date'] = current_time('mysql');
            $postarr['post_date_gmt'] = get_gmt_from_date($postarr['post_date']);
        }

        $defer_publication_until_map = $this->should_defer_publication_until_map_ready(
            $postarr['post_status'],
            $request_street,
            $post_id,
            false
        );
        $deferred_target_status = $postarr['post_status'];
        $deferred_target_postarr = $postarr;

        if ($defer_publication_until_map) {
            $postarr['post_status'] = 'draft';
            unset($postarr['post_date'], $postarr['post_date_gmt']);
        }

        remove_action('save_post', [$this, 'save_post_data'], 10);
        try {
            $updated_post_id = wp_update_post($postarr, true);
        } finally {
            add_action('save_post', [$this, 'save_post_data'], 10, 3);
        }

        if (is_wp_error($updated_post_id)) {
            FEU_Einsatz_Logger::log_runtime_error(
                'report_update_failed',
                __('Einsatzbericht konnte nicht aktualisiert werden.', 'feuer-einsatzberichte'),
                [
                    'post_id' => $post_id,
                    'message' => $updated_post_id->get_error_message(),
                ]
            );
            wp_die(esc_html($updated_post_id->get_error_message()));
        }

        update_post_meta($post_id, '_feu_einsatz_einsatzbericht', '1');
        if (FEU_Einsatz_Report_Taxonomy::enabled()) {
            $assigned_terms = FEU_Einsatz_Report_Taxonomy::set_report_terms((int) $post_id, $selected_categories, $editable_primary);
            if (is_wp_error($assigned_terms)) {
                wp_die(esc_html($assigned_terms->get_error_message()));
            }
        } else {
            wp_set_post_categories($post_id, $selected_categories, false);
        }
        if ($editable_primary) {
            FEU_Einsatz_Report_Post_Type::set_category_permalink_meta((int) $post_id, $primary_category);
        }

        $this->save_einsatz_details($post_id, $validation['geocoded_data']);

        $strasse = (string) get_post_meta($post_id, '_feu_einsatz_strasse', true);
        $plz = (string) get_post_meta($post_id, '_feu_einsatz_plz', true);
        $stadt = (string) get_post_meta($post_id, '_feu_einsatz_stadt', true);

        if ((empty(get_post_meta($post_id, '_feu_einsatz_latitude', true)) || empty(get_post_meta($post_id, '_feu_einsatz_longitude', true))) && '' !== trim($strasse)) {
            $this->schedule_background_geocode($post_id);
        }

        $this->save_teilnehmer($post_id);
        $this->save_organisationen($post_id);
        $this->save_gallery($post_id);
        $this->db->invalidate_statistics_dashboard_cache();
        $this->report_share->queue_share_card_generation($post_id);
        $this->store_report_availability_meta($post_id, $availability_request, $availability_datetime);
        if ($defer_publication_until_map) {
            $this->store_generated_map_publish_hold($post_id, $deferred_target_status, $deferred_target_postarr);
        } else {
            $this->clear_generated_map_publish_hold($post_id);
        }

        $auto_map_image = (int) get_option('feu_einsatz_auto_map_image', 1);
        $map_generation_queued = false;
        if ($auto_map_image) {
            $map_generation_queued = $this->maybe_queue_generated_map_preview_generation(
                $post_id,
                $strasse,
                $plz,
                $stadt,
                false,
                $this->get_generated_map_generation_delay_seconds(),
                'report_update'
            );
        }

        if (
            $defer_publication_until_map
            && !$map_generation_queued
            && $this->has_current_generated_map_signature($post_id, $strasse, $plz, $stadt)
        ) {
            $this->maybe_release_deferred_publication($post_id);
        }

        $report_after = $this->get_report_log_payload($post_id);

        FEU_Einsatz_Logger::log(
            'report_updated',
            'report',
            $post_id,
            __('Einsatzbericht aktualisiert', 'feuer-einsatzberichte'),
            [
                'status' => $postarr['post_status'],
                'title' => get_the_title($post_id),
                'street' => $report_after['street'] ?? '',
                'house_number' => $report_after['house_number'] ?? '',
                'plz' => $report_after['plz'] ?? '',
                'city' => $report_after['city'] ?? '',
                'date' => $report_after['date'] ?? '',
                'time' => $report_after['time'] ?? '',
                'categories' => $report_after['categories'] ?? $selected_categories,
                'category_labels' => $report_after['category_labels'] ?? [],
                'comments_enabled' => $report_after['comments_enabled'] ?? ('1' === (string) get_post_meta($post_id, '_feu_einsatz_comments_enabled', true)),
                'changed_fields' => $this->get_report_log_change_set($report_before, $report_after),
            ]
        );

        $redirect_url = add_query_arg(
            [
                'page' => 'feu-einsatz-bericht-bearbeiten',
                'post' => absint($post_id),
                'updated_report' => absint($post_id),
                'updated_status' => sanitize_key($postarr['post_status']),
                'map_pending' => ($defer_publication_until_map && $map_generation_queued) ? 1 : 0,
            ],
            admin_url('admin.php')
        );

        wp_safe_redirect($redirect_url);
        exit;
    }
}
