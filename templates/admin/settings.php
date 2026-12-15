<?php
if (!defined('ABSPATH')) {
    exit;
}

$factory_reset_code = '';
$settings_notice_key = 'feu_einsatz_settings_saved_notice_' . get_current_user_id();
$settings_saved_flash = get_transient($settings_notice_key);
if (false !== $settings_saved_flash) {
    delete_transient($settings_notice_key);
}
$selected_purge_sections = isset($_POST['feu_einsatz_purge_sections'])
    ? array_values(array_filter(array_map('sanitize_key', (array) wp_unslash($_POST['feu_einsatz_purge_sections']))))
    : [];

if (!empty($_POST) && FEU_Einsatz_Admin::current_user_can_access_plugin_section('settings') && check_admin_referer('feu_einsatz_save_settings', 'feu_einsatz_settings_nonce')) {
    $rebuild_period_label = '';
    if (isset($_POST['feu_einsatz_generate_factory_code'])) {
        $factory_reset_code = $this->generate_factory_reset_code();
        echo '<div class="notice notice-warning is-dismissible"><p>'
            . esc_html__('Der einmalige Sicherheitscode wurde erzeugt. Er ist zehn Minuten gültig und kann nur von Ihrem Benutzerkonto verwendet werden.', 'feuer-einsatzberichte')
            . '</p></div>';
    } elseif (isset($_POST['feu_einsatz_restore_latest_settings'])) {
        if ($this->restore_latest_settings_snapshot()) {
            echo '<div class="notice notice-success is-dismissible"><p>'
                . esc_html__('Die vorherige Speicherung wurde wiederhergestellt.', 'feuer-einsatzberichte')
                . '</p></div>';
        } else {
            echo '<div class="notice notice-warning is-dismissible"><p>'
                . esc_html__('Es ist noch keine frühere Speicherung vorhanden.', 'feuer-einsatzberichte')
                . '</p></div>';
        }
    } elseif (isset($_POST['feu_einsatz_factory_reset'])) {
        $submitted_reset_code = sanitize_text_field(wp_unslash($_POST['feu_einsatz_factory_reset_code'] ?? ''));
        $purge_result = $this->purge_selected_data_with_code($submitted_reset_code, $selected_purge_sections);
        if (!is_wp_error($purge_result)) {
            echo '<div class="notice notice-success is-dismissible"><p>'
                . esc_html__('Die ausgewählten Datenbereiche wurden vollständig gelöscht. Der Vorgang wurde im neuen Audit-Protokoll dokumentiert.', 'feuer-einsatzberichte')
                . '</p></div>';
            $selected_purge_sections = [];
        } else {
            echo '<div class="notice notice-error is-dismissible"><p>'
                . esc_html($purge_result->get_error_message())
                . '</p></div>';
        }
    } elseif (isset($_POST['feu_einsatz_clear_street_cache'])) {
        $this->clear_all_street_cache_storage();
        FEU_Einsatz_Logger::log('settings_cache_cleared', 'settings', 0, __('Straßen-Cache geleert', 'feuer-einsatzberichte'));

        echo '<div class="notice notice-success is-dismissible"><p>' .
             __('Straßen-Cache wurde erfolgreich geleert.', 'feuer-einsatzberichte') .
             '</p></div>';
    } elseif (isset($_POST['feu_einsatz_refresh_station_geometry'])) {
        $this->clear_all_street_cache_storage();
        $station_geometry = FEU_Einsatz_Template_Helpers::get_station_street_geometry_from_settings(true);

        if (is_array($station_geometry) && !empty($station_geometry['geometry'])) {
            echo '<div class="notice notice-success is-dismissible"><p>'
                . esc_html__('Die echte Straßen-Geometrie der Feuerwehrhaus-Adresse wurde geladen und wird jetzt in der Vorschau verwendet.', 'feuer-einsatzberichte')
                . '</p></div>';
        } else {
            echo '<div class="notice notice-warning is-dismissible"><p>'
                . esc_html__('Für die gespeicherte Feuerwehrhaus-Adresse konnte keine Straßen-Geometrie geladen werden. Prüfen Sie Straße, PLZ und Ort und versuchen Sie es erneut.', 'feuer-einsatzberichte')
                . '</p></div>';
        }
    } elseif (isset($_POST['feu_einsatz_refresh_update_check'])) {
        FEU_Einsatz_Updater::clear_cached_metadata();
        $updater = Feuer_Einsatzberichte_Core::get_instance()->get_updater();
        $manifest_payload = ($updater instanceof FEU_Einsatz_Updater) ? $updater->get_manifest_payload(true) : false;

        FEU_Einsatz_Logger::log(
            'update_check_refreshed',
            'settings',
            0,
            __('Update-Prüfung aktualisiert', 'feuer-einsatzberichte'),
            [
                'installed_version' => FEU_EINSATZ_VERSION,
                'remote_version' => is_array($manifest_payload) ? (string) ($manifest_payload['version'] ?? '') : '',
                'manifest_url' => FEU_Einsatz_Updater::get_manifest_url(),
            ]
        );

        if (is_array($manifest_payload)) {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                 sprintf(
                     /* translators: %1$s: installed version, %2$s: remote version */
                     esc_html__('Update-Prüfung aktualisiert. Installiert: %1$s, Remote: %2$s.', 'feuer-einsatzberichte'),
                     esc_html(FEU_EINSATZ_VERSION),
                     esc_html((string) ($manifest_payload['version'] ?? '-'))
                 ) .
                 ('' !== $rebuild_period_label ? ' ' . $rebuild_period_label : '') .
                 '</p></div>';
        } else {
            echo '<div class="notice notice-warning is-dismissible"><p>' .
                 esc_html__('Update-Prüfung aktualisiert, aber das Remote-Manifest konnte momentan nicht gelesen werden.', 'feuer-einsatzberichte') .
                 '</p></div>';
        }
    } elseif (isset($_POST['feu_einsatz_rebuild_generated_map_images'])) {
        $rebuild_filters = [
            'date_from' => isset($_POST['feu_einsatz_generated_map_rebuild_from'])
                ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_generated_map_rebuild_from']))
                : '',
            'date_to' => isset($_POST['feu_einsatz_generated_map_rebuild_to'])
                ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_generated_map_rebuild_to']))
                : '',
        ];
        $rebuild_result = $this->queue_bulk_generated_map_rebuild($rebuild_filters);
        $rebuild_result_filters = isset($rebuild_result['filters']) && is_array($rebuild_result['filters'])
            ? $rebuild_result['filters']
            : ['date_from' => '', 'date_to' => ''];
        $rebuild_period_label = '';

        if ('' !== $rebuild_result_filters['date_from'] || '' !== $rebuild_result_filters['date_to']) {
            $rebuild_period_label = sprintf(
                /* translators: %1$s: start date or dash, %2$s: end date or dash */
                __('Zeitraum: %1$s bis %2$s.', 'feuer-einsatzberichte'),
                '' !== $rebuild_result_filters['date_from'] ? esc_html($rebuild_result_filters['date_from']) : '-',
                '' !== $rebuild_result_filters['date_to'] ? esc_html($rebuild_result_filters['date_to']) : '-'
            );
        }

        FEU_Einsatz_Logger::log(
            'generated_map_rebuild_queued',
            'settings',
            0,
            __('Automatisch erzeugte Kartenbilder zur Neu-Erstellung vorgemerkt', 'feuer-einsatzberichte'),
            [
                'candidates' => (int) ($rebuild_result['candidates'] ?? 0),
                'scheduled' => (int) ($rebuild_result['scheduled'] ?? 0),
                'skipped' => (int) ($rebuild_result['skipped'] ?? 0),
                'date_from' => (string) ($rebuild_result_filters['date_from'] ?? ''),
                'date_to' => (string) ($rebuild_result_filters['date_to'] ?? ''),
            ]
        );

        $rebuild_period_suffix = '' !== $rebuild_period_label ? ' ' . esc_html($rebuild_period_label) : '';

        if (!empty($rebuild_result['scheduled'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                 sprintf(
                     /* translators: %1$d: queued reports, %2$d: skipped reports */
                     esc_html__('%1$d automatisch erzeugte Kartenbilder wurden zur Neu-Erstellung vorgemerkt. %2$d Einträge wurden übersprungen. Manuelle Beitragsbilder bleiben unverändert.', 'feuer-einsatzberichte'),
                     (int) $rebuild_result['scheduled'],
                     (int) ($rebuild_result['skipped'] ?? 0)
                 ) .
                 $rebuild_period_suffix .
                 '</p></div>';
        } else {
            echo '<div class="notice notice-info is-dismissible"><p>' .
                 esc_html__('Es wurden keine automatisch erzeugten Kartenbilder gefunden, die neu aufgebaut werden müssen.', 'feuer-einsatzberichte') .
                 '</p></div>';
        }
    } elseif (isset($_POST['feu_einsatz_install_default_categories'])) {
        $category_install_result = FEU_Einsatz_Installer::install_default_categories();

        if (is_wp_error($category_install_result)) {
            echo '<div class="notice notice-error is-dismissible"><p>' .
                 esc_html($category_install_result->get_error_message()) .
                 '</p></div>';
        } else {
            $installed_category_ids = get_terms([
                'taxonomy' => 'category',
                'hide_empty' => false,
                'parent' => (int) $category_install_result['root_id'],
                'fields' => 'ids',
            ]);
            if (!is_wp_error($installed_category_ids)) {
                update_option('feu_einsatz_categories', array_map('absint', (array) $installed_category_ids), false);
            }

            echo '<div class="notice notice-success is-dismissible"><p>' .
                 esc_html(sprintf(
                     __('Die Kategoriegruppe Einsätze und %d Einsatzstichworte wurden eingerichtet und aktiviert.', 'feuer-einsatzberichte'),
                     count((array) $installed_category_ids)
                 )) .
                 '</p></div>';
        }
    } elseif (
        isset($_POST['submit'])
        || (
            isset($_POST['feu_einsatz_settings_action'])
            && 'save' === sanitize_key(wp_unslash($_POST['feu_einsatz_settings_action']))
        )
    ) {
        $previous_settings = [
            'feu_einsatz_functions' => array_values((array) get_option('feu_einsatz_functions', [])),
            'feu_einsatz_participant_provider' => (string) get_option('feu_einsatz_participant_provider', 'local'),
            'feu_einsatz_categories' => array_map('intval', (array) get_option('feu_einsatz_categories', [])),
            'feu_einsatz_map_zoom' => (int) get_option('feu_einsatz_map_zoom', 16),
            'feu_einsatz_map_height' => (int) get_option('feu_einsatz_map_height', 400),
            'feu_einsatz_auto_map_image' => (int) get_option('feu_einsatz_auto_map_image', 1),
            'feu_einsatz_map_quick_profiles' => FEU_Einsatz_Map_Quick_Profiles::get(),
            'feu_einsatz_map_preview_heading_text' => (string) get_option('feu_einsatz_map_preview_heading_text', ''),
            'feu_einsatz_map_preview_show_panel' => (int) get_option('feu_einsatz_map_preview_show_panel', 1),
            'feu_einsatz_map_preview_show_panel_heading' => (int) get_option('feu_einsatz_map_preview_show_panel_heading', 1),
            'feu_einsatz_map_preview_show_panel_address' => (int) get_option('feu_einsatz_map_preview_show_panel_address', 1),
            'feu_einsatz_map_preview_panel_position' => $this->normalize_map_preview_position(get_option('feu_einsatz_map_preview_panel_position', 'bottom-left'), 'bottom-left'),
            'feu_einsatz_map_preview_show_street_label' => (int) get_option('feu_einsatz_map_preview_show_street_label', 1),
            'feu_einsatz_map_preview_street_label_prefix' => (string) get_option('feu_einsatz_map_preview_street_label_prefix', 'Einsatz Straße'),
            'feu_einsatz_map_preview_street_label_position' => $this->normalize_map_preview_position(get_option('feu_einsatz_map_preview_street_label_position', 'auto'), 'auto', true),
            'feu_einsatz_map_preview_show_attribution' => (int) get_option('feu_einsatz_map_preview_show_attribution', 1),
            'feu_einsatz_map_preview_attribution_text' => (string) get_option('feu_einsatz_map_preview_attribution_text', 'Leaflet | ' . html_entity_decode('&copy;', ENT_QUOTES, 'UTF-8') . ' OpenStreetMap contributors'),
            'feu_einsatz_map_preview_attribution_position' => $this->normalize_map_preview_position(get_option('feu_einsatz_map_preview_attribution_position', 'bottom-right'), 'bottom-right'),
            'feu_einsatz_map_label_style' => $this->normalize_map_label_style(get_option('feu_einsatz_map_label_style', 'bubble')),
            'feu_einsatz_map_label_text_color' => sanitize_hex_color((string) get_option('feu_einsatz_map_label_text_color', '#ffffff')) ?: '#ffffff',
            'feu_einsatz_map_preview_highlight_color' => (string) get_option('feu_einsatz_map_preview_highlight_color', '#d92d20'),
            'feu_einsatz_map_preview_stroke_width' => max(3, min(18, absint(get_option('feu_einsatz_map_preview_stroke_width', 8)))),
            'feu_einsatz_map_preview_font_family' => $this->normalize_map_preview_font_family(get_option('feu_einsatz_map_preview_font_family', 'auto')),
            'feu_einsatz_area_page_enabled' => (int) get_option('feu_einsatz_area_page_enabled', 0),
            'feu_einsatz_area_show_calls' => (int) get_option('feu_einsatz_area_show_calls', 1),
            'feu_einsatz_area_postcodes' => FEU_Einsatz_Template_Helpers::sanitize_area_entry_list(get_option('feu_einsatz_area_postcodes', [])),
            'feu_einsatz_area_station_street' => (string) get_option('feu_einsatz_area_station_street', ''),
            'feu_einsatz_area_station_name' => (string) get_option('feu_einsatz_area_station_name', ''),
            'feu_einsatz_area_station_postcode' => preg_replace('/\D+/', '', (string) get_option('feu_einsatz_area_station_postcode', '')),
            'feu_einsatz_area_station_city' => (string) get_option('feu_einsatz_area_station_city', 'Hamburg'),
            'feu_einsatz_area_station_logo_id' => absint(get_option('feu_einsatz_area_station_logo_id', 0)),
            'feu_einsatz_area_station_logo_size' => max(20, min(96, absint(get_option('feu_einsatz_area_station_logo_size', 40)))),
            'feu_einsatz_default_comments_enabled' => (int) get_option('feu_einsatz_default_comments_enabled', 0),
            'feu_einsatz_default_card_variant' => FEU_Einsatz_Template_Helpers::normalize_report_card_variant(get_option('feu_einsatz_default_card_variant', 'modern')),
            'feu_einsatz_template_single' => FEU_Einsatz_Template_Manager::get_selected('single'),
            'feu_einsatz_template_overview' => FEU_Einsatz_Template_Manager::get_selected('overview'),
            'feu_einsatz_template_sidebar' => FEU_Einsatz_Template_Manager::get_selected('sidebar'),
            'feu_einsatz_related_reports_display' => FEU_Einsatz_Template_Helpers::normalize_related_reports_display(get_option('feu_einsatz_related_reports_display', 'cards')),
            'feu_einsatz_related_reports_count' => max(1, min(12, absint(get_option('feu_einsatz_related_reports_count', 6)))),
            'feu_einsatz_single_desaturate_organizations' => (int) get_option('feu_einsatz_single_desaturate_organizations', 0),
            'feu_einsatz_single_organizations_display' => FEU_Einsatz_Template_Helpers::normalize_single_organizations_display(get_option('feu_einsatz_single_organizations_display', 'chips')),
            'feu_einsatz_single_info_fields' => FEU_Einsatz_Template_Helpers::normalize_single_info_fields(
                get_option('feu_einsatz_single_info_fields', FEU_Einsatz_Template_Helpers::get_default_single_info_fields())
            ),
            'feu_einsatz_single_map_display_mode' => FEU_Einsatz_Template_Helpers::normalize_single_map_display_mode(get_option('feu_einsatz_single_map_display_mode', 'live')),
            'feu_einsatz_single_map_privacy_mode' => FEU_Einsatz_Template_Helpers::normalize_single_map_privacy_mode(get_option('feu_einsatz_single_map_privacy_mode', 'always')),
            'feu_einsatz_single_live_map_show_station' => (int) get_option('feu_einsatz_single_live_map_show_station', 0),
            'feu_einsatz_overview_show_stats' => (int) get_option('feu_einsatz_overview_show_stats', 1),
            'feu_einsatz_overview_map_mode' => FEU_Einsatz_Template_Helpers::normalize_overview_map_mode(get_option('feu_einsatz_overview_map_mode', 'all')),
            'feu_einsatz_overview_show_year_filter' => (int) get_option('feu_einsatz_overview_show_year_filter', 1),
            'feu_einsatz_social_share_enabled_networks' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_networks(
                get_option('feu_einsatz_social_share_enabled_networks', FEU_Einsatz_Template_Helpers::get_default_social_share_networks())
            ),
            'feu_einsatz_social_share_image_mode' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_image_mode(
                get_option('feu_einsatz_social_share_image_mode', 'post_image')
            ),
            'feu_einsatz_social_share_background_id' => absint(get_option('feu_einsatz_social_share_background_id', 0)),
            'feu_einsatz_social_share_fields' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_fields(
                get_option('feu_einsatz_social_share_fields', FEU_Einsatz_Template_Helpers::get_default_social_share_fields())
            ),
            'feu_einsatz_social_share_layout' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_layout(
                get_option('feu_einsatz_social_share_layout', 'wide')
            ),
            'feu_einsatz_social_share_logo_id' => absint(get_option('feu_einsatz_social_share_logo_id', 0)),
            'feu_einsatz_social_share_badge_text' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_card_text(
                get_option('feu_einsatz_social_share_badge_text', 'PRESSEMITTEILUNG'),
                'PRESSEMITTEILUNG'
            ),
            'feu_einsatz_social_share_cta_text' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_card_text(
                get_option('feu_einsatz_social_share_cta_text', 'Weitere Infos'),
                'Weitere Infos'
            ),
            'feu_einsatz_social_share_title_color' => sanitize_hex_color((string) get_option('feu_einsatz_social_share_title_color', '#ffffff')) ?: '#ffffff',
            'feu_einsatz_social_share_description_color' => sanitize_hex_color((string) get_option('feu_einsatz_social_share_description_color', '#dbeafe')) ?: '#dbeafe',
            'feu_einsatz_social_share_panel_color' => sanitize_hex_color((string) get_option('feu_einsatz_social_share_panel_color', '#0f2f5f')) ?: '#0f2f5f',
            'feu_einsatz_social_share_accent_color' => sanitize_hex_color((string) get_option('feu_einsatz_social_share_accent_color', '#ef233c')) ?: '#ef233c',
            'feu_einsatz_social_share_cta_fill_color' => sanitize_hex_color((string) get_option('feu_einsatz_social_share_cta_fill_color', '#ffffff')) ?: '#ffffff',
            'feu_einsatz_social_share_cta_text_color' => sanitize_hex_color((string) get_option('feu_einsatz_social_share_cta_text_color', '#0f2f5f')) ?: '#0f2f5f',
            'feu_einsatz_social_share_title_scale' => max(70, min(180, absint(get_option('feu_einsatz_social_share_title_scale', 118)))),
            'feu_einsatz_social_share_description_scale' => max(70, min(180, absint(get_option('feu_einsatz_social_share_description_scale', 112)))),
            'feu_einsatz_social_share_description_max_lines' => max(2, min(10, absint(get_option('feu_einsatz_social_share_description_max_lines', 5)))),
            'feu_einsatz_social_share_logo_scale' => max(40, min(220, absint(get_option('feu_einsatz_social_share_logo_scale', 100)))),
            'feu_einsatz_social_share_logo_width' => max(60, min(520, absint(get_option('feu_einsatz_social_share_logo_width', 220)))),
            'feu_einsatz_social_share_overlay_enabled' => (int) get_option('feu_einsatz_social_share_overlay_enabled', 1),
            'feu_einsatz_social_share_image_blur' => max(0, min(20, absint(get_option('feu_einsatz_social_share_image_blur', 0)))),
            'feu_einsatz_social_share_panel_radius' => max(0, min(120, absint(get_option('feu_einsatz_social_share_panel_radius', 30)))),
            'feu_einsatz_social_share_badge_radius' => max(0, min(120, absint(get_option('feu_einsatz_social_share_badge_radius', 40)))),
            'feu_einsatz_social_share_link_radius' => max(0, min(80, absint(get_option('feu_einsatz_social_share_link_radius', 14)))),
            'feu_einsatz_social_share_text_align' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_text_align(get_option('feu_einsatz_social_share_text_align', 'auto')),
            'feu_einsatz_social_share_logo_position' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_logo_position(get_option('feu_einsatz_social_share_logo_position', 'bottom-right')),
            'feu_einsatz_social_meta_enabled' => (int) get_option('feu_einsatz_social_meta_enabled', 1),
            'feu_einsatz_social_meta_canonical_enabled' => (int) get_option('feu_einsatz_social_meta_canonical_enabled', 1),
            'feu_einsatz_social_meta_schema_enabled' => (int) get_option('feu_einsatz_social_meta_schema_enabled', 1),
            'feu_einsatz_social_meta_twitter_site' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_account_handle(
                get_option('feu_einsatz_social_meta_twitter_site', '')
            ),
            'feu_einsatz_role_access' => FEU_Einsatz_Admin::get_plugin_role_access_settings(),
            'feu_einsatz_feature_organizations_enabled' => (int) get_option('feu_einsatz_feature_organizations_enabled', 1),
            'feu_einsatz_settings_section_visibility' => FEU_Einsatz_Admin::get_settings_section_visibility(),
            'feu_einsatz_default_participant_function' => FEU_Einsatz_Installer::get_default_participant_function(),
            'feu_einsatz_backup_retention_limit' => max(1, absint(get_option('feu_einsatz_backup_retention_limit', 5))),
            'feu_einsatz_photo_watermark_enabled' => (int) get_option('feu_einsatz_photo_watermark_enabled', 1),
            'feu_einsatz_photo_watermark_text' => (string) get_option('feu_einsatz_photo_watermark_text', get_bloginfo('name')),
            'feu_einsatz_photo_watermark_image_id' => absint(get_option('feu_einsatz_photo_watermark_image_id', 0)),
            'feu_einsatz_photo_watermark_opacity' => max(5, min(100, absint(get_option('feu_einsatz_photo_watermark_opacity', 36)))),
            'feu_einsatz_photo_watermark_scale' => max(10, min(90, absint(get_option('feu_einsatz_photo_watermark_scale', 42)))),
        ];
        $this->save_settings_snapshot($previous_settings);

        update_option('feu_einsatz_update_manifest_url', FEU_Einsatz_Updater::get_default_manifest_url());

        // The deprecated provider switch is kept local even if an older form
        // submits it. Mannschaft is now an explicit manual import only.
        update_option('feu_einsatz_participant_provider', 'local', false);

        // The visibility manager is intentionally opt-in for older forms and
        // integrations. A save request without its marker must not suddenly
        // hide every optional settings page.
        if (isset($_POST['feu_einsatz_settings_section_visibility_present'])) {
            $settings_section_visibility = FEU_Einsatz_Admin::normalize_settings_section_visibility(
                isset($_POST['feu_einsatz_settings_section_visibility'])
                    ? wp_unslash($_POST['feu_einsatz_settings_section_visibility'])
                    : [],
                false
            );
            update_option(
                FEU_Einsatz_Admin::SETTINGS_SECTION_VISIBILITY_OPTION,
                $settings_section_visibility,
                false
            );
        }

        if (isset($_POST['feu_einsatz_functions'])) {
            $functions = array_map('sanitize_text_field', (array) wp_unslash($_POST['feu_einsatz_functions']));
            $functions = array_filter($functions);
            if (empty($functions)) {
                $functions = FEU_Einsatz_Installer::get_default_functions();
            }
            update_option('feu_einsatz_functions', array_values($functions));
            update_option(
                'feu_einsatz_default_participant_function',
                FEU_Einsatz_Installer::resolve_default_participant_function(
                    isset($_POST['feu_einsatz_default_participant_function']) ? wp_unslash($_POST['feu_einsatz_default_participant_function']) : '',
                    $functions
                )
            );
        }

        if (isset($_POST['feu_einsatz_categories_present'])) {
            $categories = isset($_POST['feu_einsatz_categories']) ? array_map('absint', (array) wp_unslash($_POST['feu_einsatz_categories'])) : [];
            $taxonomy = FEU_Einsatz_Report_Taxonomy::enabled() ? FEU_Einsatz_Report_Taxonomy::TAXONOMY : 'category';
            $root = FEU_Einsatz_Report_Taxonomy::find_root_term($taxonomy);
            $categories = array_values(array_filter(array_unique($categories), static function ($term_id) use ($taxonomy, $root) {
                return get_term($term_id, $taxonomy) instanceof WP_Term
                    && $root instanceof WP_Term
                    && (int) $root->term_id !== $term_id
                    && term_is_ancestor_of((int) $root->term_id, $term_id, $taxonomy);
            }));
            update_option(FEU_Einsatz_Report_Taxonomy::enabled() ? FEU_Einsatz_Report_Taxonomy::SELECTED_OPTION : 'feu_einsatz_categories', $categories);
        }

        if (isset($_POST['feu_einsatz_map_zoom'])) {
            update_option('feu_einsatz_map_zoom', intval(wp_unslash($_POST['feu_einsatz_map_zoom'])));
        }

        if (isset($_POST['feu_einsatz_map_height'])) {
            update_option('feu_einsatz_map_height', intval(wp_unslash($_POST['feu_einsatz_map_height'])));
        }

        if (isset($_POST['feu_einsatz_auto_map_image'])) {
            update_option('feu_einsatz_auto_map_image', intval(wp_unslash($_POST['feu_einsatz_auto_map_image'])));
        } else {
            update_option('feu_einsatz_auto_map_image', 0);
        }

        update_option(
            'feu_einsatz_map_preview_heading_text',
            isset($_POST['feu_einsatz_map_preview_heading_text'])
                ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_map_preview_heading_text']))
                : ''
        );
        update_option('feu_einsatz_map_preview_show_panel', isset($_POST['feu_einsatz_map_preview_show_panel']) ? 1 : 0);
        update_option('feu_einsatz_map_preview_show_panel_heading', isset($_POST['feu_einsatz_map_preview_show_panel_heading']) ? 1 : 0);
        update_option('feu_einsatz_map_preview_show_panel_address', isset($_POST['feu_einsatz_map_preview_show_panel_address']) ? 1 : 0);
        update_option(
            'feu_einsatz_map_preview_panel_position',
            $this->normalize_map_preview_position(
                isset($_POST['feu_einsatz_map_preview_panel_position']) ? wp_unslash($_POST['feu_einsatz_map_preview_panel_position']) : 'bottom-left',
                'bottom-left'
            )
        );
        update_option('feu_einsatz_map_preview_show_street_label', isset($_POST['feu_einsatz_map_preview_show_street_label']) ? 1 : 0);
        update_option(
            'feu_einsatz_map_preview_street_label_prefix',
            isset($_POST['feu_einsatz_map_preview_street_label_prefix'])
                ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_map_preview_street_label_prefix']))
                : 'Einsatz Straße'
        );
        update_option(
            'feu_einsatz_map_preview_street_label_position',
            $this->normalize_map_preview_position(
                isset($_POST['feu_einsatz_map_preview_street_label_position']) ? wp_unslash($_POST['feu_einsatz_map_preview_street_label_position']) : 'auto',
                'auto',
                true
            )
        );
        update_option('feu_einsatz_map_preview_show_attribution', isset($_POST['feu_einsatz_map_preview_show_attribution']) ? 1 : 0);
        update_option(
            'feu_einsatz_map_preview_attribution_text',
            isset($_POST['feu_einsatz_map_preview_attribution_text'])
                ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_map_preview_attribution_text']))
                : 'Leaflet | ' . html_entity_decode('&copy;', ENT_QUOTES, 'UTF-8') . ' OpenStreetMap contributors'
        );
        update_option(
            'feu_einsatz_map_preview_attribution_position',
            $this->normalize_map_preview_position(
                isset($_POST['feu_einsatz_map_preview_attribution_position']) ? wp_unslash($_POST['feu_einsatz_map_preview_attribution_position']) : 'bottom-right',
                'bottom-right'
            )
        );
        update_option(
            'feu_einsatz_map_label_style',
            $this->normalize_map_label_style(
                isset($_POST['feu_einsatz_map_label_style']) ? wp_unslash($_POST['feu_einsatz_map_label_style']) : 'bubble'
            )
        );
        $submitted_label_text_color = isset($_POST['feu_einsatz_map_label_text_color'])
            ? sanitize_hex_color(wp_unslash($_POST['feu_einsatz_map_label_text_color']))
            : false;
        update_option('feu_einsatz_map_label_text_color', $submitted_label_text_color ? strtolower($submitted_label_text_color) : '#ffffff');

        $submitted_highlight_color = isset($_POST['feu_einsatz_map_preview_highlight_color'])
            ? sanitize_hex_color(wp_unslash($_POST['feu_einsatz_map_preview_highlight_color']))
            : false;
        update_option(
            'feu_einsatz_map_preview_highlight_color',
            $submitted_highlight_color ? strtolower($submitted_highlight_color) : '#d92d20'
        );
        update_option(
            'feu_einsatz_map_preview_stroke_width',
            isset($_POST['feu_einsatz_map_preview_stroke_width'])
                ? max(3, min(18, absint(wp_unslash($_POST['feu_einsatz_map_preview_stroke_width']))))
                : 8
        );
        $street_highlight_mode = isset($_POST['feu_einsatz_street_highlight_mode'])
            ? sanitize_key(wp_unslash($_POST['feu_einsatz_street_highlight_mode']))
            : 'full';
        if (!in_array($street_highlight_mode, ['full', 'length', 'radius'], true)) {
            $street_highlight_mode = 'full';
        }
        update_option('feu_einsatz_street_highlight_mode', $street_highlight_mode, false);
        update_option(
            'feu_einsatz_street_highlight_length_meters',
            isset($_POST['feu_einsatz_street_highlight_length_meters'])
                ? max(20, min(5000, absint(wp_unslash($_POST['feu_einsatz_street_highlight_length_meters']))))
                : 100,
            false
        );
        update_option(
            'feu_einsatz_street_highlight_radius_meters',
            isset($_POST['feu_einsatz_street_highlight_radius_meters'])
                ? max(20, min(5000, absint(wp_unslash($_POST['feu_einsatz_street_highlight_radius_meters']))))
                : 100,
            false
        );
        update_option('feu_einsatz_street_highlight_include_pedestrian', isset($_POST['feu_einsatz_street_highlight_include_pedestrian']) ? 1 : 0, false);
        if (isset($_POST['feu_einsatz_map_quick_profiles_present'])) {
            $submitted_profiles = isset($_POST['feu_einsatz_map_quick_profiles']) && is_array($_POST['feu_einsatz_map_quick_profiles'])
                ? wp_unslash($_POST['feu_einsatz_map_quick_profiles'])
                : [];
            foreach (FEU_Einsatz_Map_Quick_Profiles::defaults() as $profile_key => $profile_default) {
                if (!isset($submitted_profiles[$profile_key]) || !is_array($submitted_profiles[$profile_key])) {
                    $submitted_profiles[$profile_key] = [];
                }
                $submitted_profiles[$profile_key]['enabled'] = isset($submitted_profiles[$profile_key]['enabled']) ? 1 : 0;
            }
            update_option(FEU_Einsatz_Map_Quick_Profiles::OPTION, FEU_Einsatz_Map_Quick_Profiles::normalize($submitted_profiles), false);
        }
        update_option(
            'feu_einsatz_map_preview_font_family',
            $this->normalize_map_preview_font_family(
                isset($_POST['feu_einsatz_map_preview_font_family']) ? wp_unslash($_POST['feu_einsatz_map_preview_font_family']) : 'auto'
            )
        );

        update_option('feu_einsatz_area_page_enabled', isset($_POST['feu_einsatz_area_page_enabled']) ? 1 : 0);
        update_option('feu_einsatz_area_show_calls', isset($_POST['feu_einsatz_area_show_calls']) ? 1 : 0);
        update_option(
            'feu_einsatz_area_postcodes',
            isset($_POST['feu_einsatz_area_postcodes'])
                ? FEU_Einsatz_Template_Helpers::sanitize_area_entry_list(wp_unslash($_POST['feu_einsatz_area_postcodes']))
                : []
        );
        if (isset($_POST['feu_einsatz_area_station_street'])) {
            update_option('feu_einsatz_area_station_street', sanitize_text_field(wp_unslash($_POST['feu_einsatz_area_station_street'])));
        }
        if (isset($_POST['feu_einsatz_area_station_name'])) {
            update_option('feu_einsatz_area_station_name', FEU_Einsatz_Template_Helpers::sanitize_station_name(wp_unslash($_POST['feu_einsatz_area_station_name'])));
        }
        if (isset($_POST['feu_einsatz_area_station_postcode'])) {
            update_option('feu_einsatz_area_station_postcode', preg_replace('/\D+/', '', (string) wp_unslash($_POST['feu_einsatz_area_station_postcode'])));
        }
        if (isset($_POST['feu_einsatz_area_station_city'])) {
            update_option('feu_einsatz_area_station_city', sanitize_text_field(wp_unslash($_POST['feu_einsatz_area_station_city'])));
        }
        if (isset($_POST['feu_einsatz_area_station_logo_id'])) {
            update_option('feu_einsatz_area_station_logo_id', absint(wp_unslash($_POST['feu_einsatz_area_station_logo_id'])));
        }
        update_option(
            'feu_einsatz_area_station_logo_size',
            isset($_POST['feu_einsatz_area_station_logo_size']) ? max(20, min(96, absint(wp_unslash($_POST['feu_einsatz_area_station_logo_size'])))) : 40
        );

        update_option('feu_einsatz_default_comments_enabled', isset($_POST['feu_einsatz_default_comments_enabled']) ? 1 : 0);
        update_option(
            'feu_einsatz_default_card_variant',
            FEU_Einsatz_Template_Helpers::normalize_report_card_variant(
                isset($_POST['feu_einsatz_default_card_variant']) ? wp_unslash($_POST['feu_einsatz_default_card_variant']) : 'modern'
            )
        );
        foreach (FEU_Einsatz_Template_Manager::TYPES as $template_type) {
            FEU_Einsatz_Template_Manager::update_selected(
                $template_type,
                isset($_POST[FEU_Einsatz_Template_Manager::get_option_key($template_type)])
                    ? wp_unslash($_POST[FEU_Einsatz_Template_Manager::get_option_key($template_type)])
                    : 'default'
            );
        }
        update_option(
            'feu_einsatz_related_reports_display',
            FEU_Einsatz_Template_Helpers::normalize_related_reports_display(
                isset($_POST['feu_einsatz_related_reports_display']) ? wp_unslash($_POST['feu_einsatz_related_reports_display']) : 'cards'
            )
        );
        update_option(
            'feu_einsatz_related_reports_count',
            isset($_POST['feu_einsatz_related_reports_count']) ? max(1, min(12, absint(wp_unslash($_POST['feu_einsatz_related_reports_count'])))) : 6
        );
        update_option('feu_einsatz_single_desaturate_organizations', isset($_POST['feu_einsatz_single_desaturate_organizations']) ? 1 : 0);
        update_option(
            'feu_einsatz_single_organizations_display',
            FEU_Einsatz_Template_Helpers::normalize_single_organizations_display(
                isset($_POST['feu_einsatz_single_organizations_display']) ? wp_unslash($_POST['feu_einsatz_single_organizations_display']) : 'chips'
            )
        );
        update_option('feu_einsatz_feature_organizations_enabled', isset($_POST['feu_einsatz_feature_organizations_enabled']) ? 1 : 0);
        update_option(
            'feu_einsatz_single_info_fields',
            FEU_Einsatz_Template_Helpers::normalize_single_info_fields(
                isset($_POST['feu_einsatz_single_info_fields']) ? wp_unslash($_POST['feu_einsatz_single_info_fields']) : []
            )
        );
        update_option(
            'feu_einsatz_single_map_display_mode',
            FEU_Einsatz_Template_Helpers::normalize_single_map_display_mode(
                isset($_POST['feu_einsatz_single_map_display_mode']) ? wp_unslash($_POST['feu_einsatz_single_map_display_mode']) : 'live'
            )
        );
        update_option(
            'feu_einsatz_single_map_privacy_mode',
            FEU_Einsatz_Template_Helpers::normalize_single_map_privacy_mode(
                isset($_POST['feu_einsatz_single_map_privacy_mode']) ? wp_unslash($_POST['feu_einsatz_single_map_privacy_mode']) : 'always'
            )
        );
        update_option('feu_einsatz_single_live_map_show_station', isset($_POST['feu_einsatz_single_live_map_show_station']) ? 1 : 0);
        update_option('feu_einsatz_overview_show_stats', isset($_POST['feu_einsatz_overview_show_stats']) ? 1 : 0);
        update_option('feu_einsatz_overview_map_mode', FEU_Einsatz_Template_Helpers::normalize_overview_map_mode(isset($_POST['feu_einsatz_overview_map_mode']) ? wp_unslash($_POST['feu_einsatz_overview_map_mode']) : 'all'));
        update_option('feu_einsatz_overview_show_year_filter', isset($_POST['feu_einsatz_overview_show_year_filter']) ? 1 : 0);
        delete_option('feu_einsatz_overview_enable_scroll_animations');
        delete_option('feu_einsatz_overview_scroll_animation');
        update_option(
            'feu_einsatz_social_share_enabled_networks',
            FEU_Einsatz_Social_Share_Settings::normalize_social_share_networks(
                isset($_POST['feu_einsatz_social_share_enabled_networks']) ? wp_unslash($_POST['feu_einsatz_social_share_enabled_networks']) : []
            )
        );
        update_option(
            'feu_einsatz_social_share_image_mode',
            FEU_Einsatz_Social_Share_Settings::normalize_social_share_image_mode(
                isset($_POST['feu_einsatz_social_share_image_mode']) ? wp_unslash($_POST['feu_einsatz_social_share_image_mode']) : 'post_image'
            )
        );
        update_option(
            'feu_einsatz_social_share_background_id',
            isset($_POST['feu_einsatz_social_share_background_id']) ? absint(wp_unslash($_POST['feu_einsatz_social_share_background_id'])) : 0
        );
        update_option(
            'feu_einsatz_social_share_fields',
            FEU_Einsatz_Social_Share_Settings::normalize_social_share_fields(
                isset($_POST['feu_einsatz_social_share_fields']) ? wp_unslash($_POST['feu_einsatz_social_share_fields']) : []
            )
        );
        update_option(
            'feu_einsatz_social_share_layout',
            FEU_Einsatz_Social_Share_Settings::normalize_social_share_layout(
                isset($_POST['feu_einsatz_social_share_layout']) ? wp_unslash($_POST['feu_einsatz_social_share_layout']) : 'wide'
            )
        );
        update_option(
            'feu_einsatz_social_share_logo_id',
            isset($_POST['feu_einsatz_social_share_logo_id']) ? absint(wp_unslash($_POST['feu_einsatz_social_share_logo_id'])) : 0
        );
        update_option(
            'feu_einsatz_social_share_badge_text',
            FEU_Einsatz_Social_Share_Settings::normalize_social_share_card_text(
                isset($_POST['feu_einsatz_social_share_badge_text']) ? wp_unslash($_POST['feu_einsatz_social_share_badge_text']) : '',
                'PRESSEMITTEILUNG'
            )
        );
        update_option(
            'feu_einsatz_social_share_cta_text',
            FEU_Einsatz_Social_Share_Settings::normalize_social_share_card_text(
                isset($_POST['feu_einsatz_social_share_cta_text']) ? wp_unslash($_POST['feu_einsatz_social_share_cta_text']) : '',
                'Weitere Infos'
            )
        );
        update_option(
            'feu_einsatz_social_share_title_color',
            sanitize_hex_color((string) (isset($_POST['feu_einsatz_social_share_title_color']) ? wp_unslash($_POST['feu_einsatz_social_share_title_color']) : '#ffffff')) ?: '#ffffff'
        );
        update_option(
            'feu_einsatz_social_share_description_color',
            sanitize_hex_color((string) (isset($_POST['feu_einsatz_social_share_description_color']) ? wp_unslash($_POST['feu_einsatz_social_share_description_color']) : '#dbeafe')) ?: '#dbeafe'
        );
        update_option(
            'feu_einsatz_social_share_panel_color',
            sanitize_hex_color((string) (isset($_POST['feu_einsatz_social_share_panel_color']) ? wp_unslash($_POST['feu_einsatz_social_share_panel_color']) : '#0f2f5f')) ?: '#0f2f5f'
        );
        update_option(
            'feu_einsatz_social_share_accent_color',
            sanitize_hex_color((string) (isset($_POST['feu_einsatz_social_share_accent_color']) ? wp_unslash($_POST['feu_einsatz_social_share_accent_color']) : '#ef233c')) ?: '#ef233c'
        );
        update_option(
            'feu_einsatz_social_share_cta_fill_color',
            sanitize_hex_color((string) (isset($_POST['feu_einsatz_social_share_cta_fill_color']) ? wp_unslash($_POST['feu_einsatz_social_share_cta_fill_color']) : '#ffffff')) ?: '#ffffff'
        );
        update_option(
            'feu_einsatz_social_share_cta_text_color',
            sanitize_hex_color((string) (isset($_POST['feu_einsatz_social_share_cta_text_color']) ? wp_unslash($_POST['feu_einsatz_social_share_cta_text_color']) : '#0f2f5f')) ?: '#0f2f5f'
        );
        update_option(
            'feu_einsatz_social_share_title_scale',
            isset($_POST['feu_einsatz_social_share_title_scale'])
                ? max(70, min(180, absint(wp_unslash($_POST['feu_einsatz_social_share_title_scale']))))
                : 118
        );
        update_option(
            'feu_einsatz_social_share_description_scale',
            isset($_POST['feu_einsatz_social_share_description_scale'])
                ? max(70, min(180, absint(wp_unslash($_POST['feu_einsatz_social_share_description_scale']))))
                : 112
        );
        update_option(
            'feu_einsatz_social_share_description_max_lines',
            isset($_POST['feu_einsatz_social_share_description_max_lines'])
                ? max(2, min(10, absint(wp_unslash($_POST['feu_einsatz_social_share_description_max_lines']))))
                : 5
        );
        update_option(
            'feu_einsatz_social_share_logo_scale',
            isset($_POST['feu_einsatz_social_share_logo_scale'])
                ? max(40, min(220, absint(wp_unslash($_POST['feu_einsatz_social_share_logo_scale']))))
                : 100
        );
        update_option(
            'feu_einsatz_social_share_logo_width',
            isset($_POST['feu_einsatz_social_share_logo_width'])
                ? max(60, min(520, absint(wp_unslash($_POST['feu_einsatz_social_share_logo_width']))))
                : 220
        );
        update_option('feu_einsatz_social_share_overlay_enabled', isset($_POST['feu_einsatz_social_share_overlay_enabled']) ? 1 : 0);
        update_option(
            'feu_einsatz_social_share_image_blur',
            isset($_POST['feu_einsatz_social_share_image_blur'])
                ? max(0, min(20, absint(wp_unslash($_POST['feu_einsatz_social_share_image_blur']))))
                : 0
        );
        update_option(
            'feu_einsatz_social_share_panel_radius',
            isset($_POST['feu_einsatz_social_share_panel_radius'])
                ? max(0, min(120, absint(wp_unslash($_POST['feu_einsatz_social_share_panel_radius']))))
                : 30
        );
        update_option(
            'feu_einsatz_social_share_badge_radius',
            isset($_POST['feu_einsatz_social_share_badge_radius'])
                ? max(0, min(120, absint(wp_unslash($_POST['feu_einsatz_social_share_badge_radius']))))
                : 40
        );
        update_option(
            'feu_einsatz_social_share_link_radius',
            isset($_POST['feu_einsatz_social_share_link_radius'])
                ? max(0, min(80, absint(wp_unslash($_POST['feu_einsatz_social_share_link_radius']))))
                : 14
        );
        update_option(
            'feu_einsatz_social_share_text_align',
            FEU_Einsatz_Social_Share_Settings::normalize_social_share_text_align(
                isset($_POST['feu_einsatz_social_share_text_align']) ? wp_unslash($_POST['feu_einsatz_social_share_text_align']) : 'auto'
            )
        );
        update_option(
            'feu_einsatz_social_share_logo_position',
            FEU_Einsatz_Social_Share_Settings::normalize_social_share_logo_position(
                isset($_POST['feu_einsatz_social_share_logo_position']) ? wp_unslash($_POST['feu_einsatz_social_share_logo_position']) : 'bottom-right'
            )
        );
        update_option('feu_einsatz_social_meta_enabled', isset($_POST['feu_einsatz_social_meta_enabled']) ? 1 : 0);
        update_option('feu_einsatz_social_meta_canonical_enabled', isset($_POST['feu_einsatz_social_meta_canonical_enabled']) ? 1 : 0);
        update_option('feu_einsatz_social_meta_schema_enabled', isset($_POST['feu_einsatz_social_meta_schema_enabled']) ? 1 : 0);
        update_option(
            'feu_einsatz_social_meta_twitter_site',
            FEU_Einsatz_Social_Share_Settings::normalize_social_share_account_handle(
                isset($_POST['feu_einsatz_social_meta_twitter_site']) ? wp_unslash($_POST['feu_einsatz_social_meta_twitter_site']) : ''
            )
        );
        $submitted_role_access = isset($_POST[FEU_Einsatz_Admin::ROLE_ACCESS_OPTION]) && is_array($_POST[FEU_Einsatz_Admin::ROLE_ACCESS_OPTION])
            ? wp_unslash($_POST[FEU_Einsatz_Admin::ROLE_ACCESS_OPTION])
            : [];
        $present_role_access_sections = isset($_POST['feu_einsatz_role_access_present']) && is_array($_POST['feu_einsatz_role_access_present'])
            ? array_keys(wp_unslash($_POST['feu_einsatz_role_access_present']))
            : [];

        foreach ($present_role_access_sections as $present_section_key) {
            $present_section_key = sanitize_key($present_section_key);

            if ('' !== $present_section_key && !isset($submitted_role_access[$present_section_key])) {
                $submitted_role_access[$present_section_key] = [];
            }
        }

        $submitted_role_access_complete = [];
        foreach (FEU_Einsatz_Admin::get_plugin_access_sections() as $section_key => $section_definition) {
            $submitted_role_access_complete[$section_key] = isset($submitted_role_access[$section_key]) && is_array($submitted_role_access[$section_key])
                ? array_values((array) $submitted_role_access[$section_key])
                : [];
        }

        update_option(
            FEU_Einsatz_Admin::ROLE_ACCESS_OPTION,
            FEU_Einsatz_Admin::normalize_plugin_role_access_settings($submitted_role_access_complete)
        );
        update_option(
            'feu_einsatz_backup_retention_limit',
            isset($_POST['feu_einsatz_backup_retention_limit']) ? max(1, min(50, absint(wp_unslash($_POST['feu_einsatz_backup_retention_limit'])))) : 5
        );
        if (isset($_POST['feu_einsatz_photo_watermark_enabled'])) {
            update_option('feu_einsatz_photo_watermark_enabled', intval(wp_unslash($_POST['feu_einsatz_photo_watermark_enabled'])));
        } else {
            update_option('feu_einsatz_photo_watermark_enabled', 0);
        }

        if (isset($_POST['feu_einsatz_photo_watermark_text'])) {
            update_option('feu_einsatz_photo_watermark_text', sanitize_text_field(wp_unslash($_POST['feu_einsatz_photo_watermark_text'])));
        }

        update_option(
            'feu_einsatz_photo_watermark_image_id',
            isset($_POST['feu_einsatz_photo_watermark_image_id']) ? absint(wp_unslash($_POST['feu_einsatz_photo_watermark_image_id'])) : 0
        );

        update_option(
            'feu_einsatz_photo_watermark_opacity',
            isset($_POST['feu_einsatz_photo_watermark_opacity']) ? max(5, min(100, absint(wp_unslash($_POST['feu_einsatz_photo_watermark_opacity'])))) : 36
        );

        update_option(
            'feu_einsatz_photo_watermark_scale',
            isset($_POST['feu_einsatz_photo_watermark_scale']) ? max(10, min(90, absint(wp_unslash($_POST['feu_einsatz_photo_watermark_scale'])))) : 42
        );

        $this->invalidate_all_share_card_caches();

        FEU_Einsatz_Updater::clear_cached_metadata();
        $current_settings = [
            'feu_einsatz_functions' => array_values((array) get_option('feu_einsatz_functions', [])),
            'feu_einsatz_participant_provider' => (string) get_option('feu_einsatz_participant_provider', 'local'),
            'feu_einsatz_categories' => array_map('intval', (array) get_option('feu_einsatz_categories', [])),
            'feu_einsatz_map_zoom' => (int) get_option('feu_einsatz_map_zoom', 16),
            'feu_einsatz_map_height' => (int) get_option('feu_einsatz_map_height', 400),
            'feu_einsatz_auto_map_image' => (int) get_option('feu_einsatz_auto_map_image', 1),
            'feu_einsatz_map_preview_heading_text' => (string) get_option('feu_einsatz_map_preview_heading_text', ''),
            'feu_einsatz_map_preview_show_panel' => (int) get_option('feu_einsatz_map_preview_show_panel', 1),
            'feu_einsatz_map_preview_show_panel_heading' => (int) get_option('feu_einsatz_map_preview_show_panel_heading', 1),
            'feu_einsatz_map_preview_show_panel_address' => (int) get_option('feu_einsatz_map_preview_show_panel_address', 1),
            'feu_einsatz_map_preview_panel_position' => $this->normalize_map_preview_position(get_option('feu_einsatz_map_preview_panel_position', 'bottom-left'), 'bottom-left'),
            'feu_einsatz_map_preview_show_street_label' => (int) get_option('feu_einsatz_map_preview_show_street_label', 1),
            'feu_einsatz_map_preview_street_label_prefix' => (string) get_option('feu_einsatz_map_preview_street_label_prefix', 'Einsatz Straße'),
            'feu_einsatz_map_preview_street_label_position' => $this->normalize_map_preview_position(get_option('feu_einsatz_map_preview_street_label_position', 'auto'), 'auto', true),
            'feu_einsatz_map_preview_show_attribution' => (int) get_option('feu_einsatz_map_preview_show_attribution', 1),
            'feu_einsatz_map_preview_attribution_text' => (string) get_option('feu_einsatz_map_preview_attribution_text', 'Leaflet | ' . html_entity_decode('&copy;', ENT_QUOTES, 'UTF-8') . ' OpenStreetMap contributors'),
            'feu_einsatz_map_preview_attribution_position' => $this->normalize_map_preview_position(get_option('feu_einsatz_map_preview_attribution_position', 'bottom-right'), 'bottom-right'),
            'feu_einsatz_map_label_style' => $this->normalize_map_label_style(get_option('feu_einsatz_map_label_style', 'bubble')),
            'feu_einsatz_map_label_text_color' => sanitize_hex_color((string) get_option('feu_einsatz_map_label_text_color', '#ffffff')) ?: '#ffffff',
            'feu_einsatz_map_preview_highlight_color' => (string) get_option('feu_einsatz_map_preview_highlight_color', '#d92d20'),
            'feu_einsatz_map_preview_stroke_width' => max(3, min(18, absint(get_option('feu_einsatz_map_preview_stroke_width', 8)))),
            'feu_einsatz_map_preview_font_family' => $this->normalize_map_preview_font_family(get_option('feu_einsatz_map_preview_font_family', 'auto')),
            'feu_einsatz_street_highlight_mode' => (string) get_option('feu_einsatz_street_highlight_mode', 'full'),
            'feu_einsatz_map_quick_profiles' => FEU_Einsatz_Map_Quick_Profiles::get(),
            'feu_einsatz_street_highlight_length_meters' => max(20, min(5000, absint(get_option('feu_einsatz_street_highlight_length_meters', 100)))),
            'feu_einsatz_street_highlight_radius_meters' => max(20, min(5000, absint(get_option('feu_einsatz_street_highlight_radius_meters', 100)))),
            'feu_einsatz_area_page_enabled' => (int) get_option('feu_einsatz_area_page_enabled', 0),
            'feu_einsatz_area_show_calls' => (int) get_option('feu_einsatz_area_show_calls', 1),
            'feu_einsatz_area_postcodes' => FEU_Einsatz_Template_Helpers::sanitize_area_entry_list(get_option('feu_einsatz_area_postcodes', [])),
            'feu_einsatz_area_station_street' => (string) get_option('feu_einsatz_area_station_street', ''),
            'feu_einsatz_area_station_name' => (string) get_option('feu_einsatz_area_station_name', ''),
            'feu_einsatz_area_station_postcode' => preg_replace('/\D+/', '', (string) get_option('feu_einsatz_area_station_postcode', '')),
            'feu_einsatz_area_station_city' => (string) get_option('feu_einsatz_area_station_city', 'Hamburg'),
            'feu_einsatz_area_station_logo_id' => absint(get_option('feu_einsatz_area_station_logo_id', 0)),
            'feu_einsatz_area_station_logo_size' => max(20, min(96, absint(get_option('feu_einsatz_area_station_logo_size', 40)))),
            'feu_einsatz_default_comments_enabled' => (int) get_option('feu_einsatz_default_comments_enabled', 0),
            'feu_einsatz_default_card_variant' => FEU_Einsatz_Template_Helpers::normalize_report_card_variant(get_option('feu_einsatz_default_card_variant', 'modern')),
            'feu_einsatz_template_single' => FEU_Einsatz_Template_Manager::get_selected('single'),
            'feu_einsatz_template_overview' => FEU_Einsatz_Template_Manager::get_selected('overview'),
            'feu_einsatz_template_sidebar' => FEU_Einsatz_Template_Manager::get_selected('sidebar'),
            'feu_einsatz_related_reports_display' => FEU_Einsatz_Template_Helpers::normalize_related_reports_display(get_option('feu_einsatz_related_reports_display', 'cards')),
            'feu_einsatz_related_reports_count' => max(1, min(12, absint(get_option('feu_einsatz_related_reports_count', 6)))),
            'feu_einsatz_single_desaturate_organizations' => (int) get_option('feu_einsatz_single_desaturate_organizations', 0),
            'feu_einsatz_single_organizations_display' => FEU_Einsatz_Template_Helpers::normalize_single_organizations_display(get_option('feu_einsatz_single_organizations_display', 'chips')),
            'feu_einsatz_single_info_fields' => FEU_Einsatz_Template_Helpers::normalize_single_info_fields(
                get_option('feu_einsatz_single_info_fields', FEU_Einsatz_Template_Helpers::get_default_single_info_fields())
            ),
            'feu_einsatz_single_map_display_mode' => FEU_Einsatz_Template_Helpers::normalize_single_map_display_mode(get_option('feu_einsatz_single_map_display_mode', 'live')),
            'feu_einsatz_single_map_privacy_mode' => FEU_Einsatz_Template_Helpers::normalize_single_map_privacy_mode(get_option('feu_einsatz_single_map_privacy_mode', 'always')),
            'feu_einsatz_single_live_map_show_station' => (int) get_option('feu_einsatz_single_live_map_show_station', 0),
            'feu_einsatz_overview_show_stats' => (int) get_option('feu_einsatz_overview_show_stats', 1),
            'feu_einsatz_overview_map_mode' => FEU_Einsatz_Template_Helpers::normalize_overview_map_mode(get_option('feu_einsatz_overview_map_mode', 'all')),
            'feu_einsatz_overview_show_year_filter' => (int) get_option('feu_einsatz_overview_show_year_filter', 1),
            'feu_einsatz_social_share_enabled_networks' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_networks(
                get_option('feu_einsatz_social_share_enabled_networks', FEU_Einsatz_Template_Helpers::get_default_social_share_networks())
            ),
            'feu_einsatz_social_share_image_mode' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_image_mode(
                get_option('feu_einsatz_social_share_image_mode', 'post_image')
            ),
            'feu_einsatz_social_share_background_id' => absint(get_option('feu_einsatz_social_share_background_id', 0)),
            'feu_einsatz_social_share_fields' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_fields(
                get_option('feu_einsatz_social_share_fields', FEU_Einsatz_Template_Helpers::get_default_social_share_fields())
            ),
            'feu_einsatz_social_share_layout' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_layout(
                get_option('feu_einsatz_social_share_layout', 'wide')
            ),
            'feu_einsatz_social_share_logo_id' => absint(get_option('feu_einsatz_social_share_logo_id', 0)),
            'feu_einsatz_social_share_badge_text' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_card_text(
                get_option('feu_einsatz_social_share_badge_text', 'PRESSEMITTEILUNG'),
                'PRESSEMITTEILUNG'
            ),
            'feu_einsatz_social_share_cta_text' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_card_text(
                get_option('feu_einsatz_social_share_cta_text', 'Weitere Infos'),
                'Weitere Infos'
            ),
            'feu_einsatz_social_share_title_color' => sanitize_hex_color((string) get_option('feu_einsatz_social_share_title_color', '#ffffff')) ?: '#ffffff',
            'feu_einsatz_social_share_description_color' => sanitize_hex_color((string) get_option('feu_einsatz_social_share_description_color', '#dbeafe')) ?: '#dbeafe',
            'feu_einsatz_social_share_panel_color' => sanitize_hex_color((string) get_option('feu_einsatz_social_share_panel_color', '#0f2f5f')) ?: '#0f2f5f',
            'feu_einsatz_social_share_accent_color' => sanitize_hex_color((string) get_option('feu_einsatz_social_share_accent_color', '#ef233c')) ?: '#ef233c',
            'feu_einsatz_social_share_cta_fill_color' => sanitize_hex_color((string) get_option('feu_einsatz_social_share_cta_fill_color', '#ffffff')) ?: '#ffffff',
            'feu_einsatz_social_share_cta_text_color' => sanitize_hex_color((string) get_option('feu_einsatz_social_share_cta_text_color', '#0f2f5f')) ?: '#0f2f5f',
            'feu_einsatz_social_share_title_scale' => max(70, min(180, absint(get_option('feu_einsatz_social_share_title_scale', 118)))),
            'feu_einsatz_social_share_description_scale' => max(70, min(180, absint(get_option('feu_einsatz_social_share_description_scale', 112)))),
            'feu_einsatz_social_share_description_max_lines' => max(2, min(10, absint(get_option('feu_einsatz_social_share_description_max_lines', 5)))),
            'feu_einsatz_social_share_logo_scale' => max(40, min(220, absint(get_option('feu_einsatz_social_share_logo_scale', 100)))),
            'feu_einsatz_social_share_logo_width' => max(60, min(520, absint(get_option('feu_einsatz_social_share_logo_width', 220)))),
            'feu_einsatz_social_share_overlay_enabled' => (int) get_option('feu_einsatz_social_share_overlay_enabled', 1),
            'feu_einsatz_social_share_image_blur' => max(0, min(20, absint(get_option('feu_einsatz_social_share_image_blur', 0)))),
            'feu_einsatz_social_share_panel_radius' => max(0, min(120, absint(get_option('feu_einsatz_social_share_panel_radius', 30)))),
            'feu_einsatz_social_share_badge_radius' => max(0, min(120, absint(get_option('feu_einsatz_social_share_badge_radius', 40)))),
            'feu_einsatz_social_share_link_radius' => max(0, min(80, absint(get_option('feu_einsatz_social_share_link_radius', 14)))),
            'feu_einsatz_social_share_text_align' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_text_align(get_option('feu_einsatz_social_share_text_align', 'auto')),
            'feu_einsatz_social_share_logo_position' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_logo_position(get_option('feu_einsatz_social_share_logo_position', 'bottom-right')),
            'feu_einsatz_social_meta_enabled' => (int) get_option('feu_einsatz_social_meta_enabled', 1),
            'feu_einsatz_social_meta_canonical_enabled' => (int) get_option('feu_einsatz_social_meta_canonical_enabled', 1),
            'feu_einsatz_social_meta_schema_enabled' => (int) get_option('feu_einsatz_social_meta_schema_enabled', 1),
            'feu_einsatz_social_meta_twitter_site' => FEU_Einsatz_Social_Share_Settings::normalize_social_share_account_handle(
                get_option('feu_einsatz_social_meta_twitter_site', '')
            ),
            'feu_einsatz_role_access' => FEU_Einsatz_Admin::get_plugin_role_access_settings(),
            'feu_einsatz_feature_organizations_enabled' => (int) get_option('feu_einsatz_feature_organizations_enabled', 1),
            'feu_einsatz_settings_section_visibility' => FEU_Einsatz_Admin::get_settings_section_visibility(),
            'feu_einsatz_default_participant_function' => FEU_Einsatz_Installer::get_default_participant_function(),
            'feu_einsatz_backup_retention_limit' => max(1, absint(get_option('feu_einsatz_backup_retention_limit', 5))),
            'feu_einsatz_photo_watermark_enabled' => (int) get_option('feu_einsatz_photo_watermark_enabled', 1),
            'feu_einsatz_photo_watermark_text' => (string) get_option('feu_einsatz_photo_watermark_text', get_bloginfo('name')),
            'feu_einsatz_photo_watermark_image_id' => absint(get_option('feu_einsatz_photo_watermark_image_id', 0)),
            'feu_einsatz_photo_watermark_opacity' => max(5, min(100, absint(get_option('feu_einsatz_photo_watermark_opacity', 36)))),
            'feu_einsatz_photo_watermark_scale' => max(10, min(90, absint(get_option('feu_einsatz_photo_watermark_scale', 42)))),
        ];
        $setting_labels = [
            'feu_einsatz_functions' => __('Funktionen', 'feuer-einsatzberichte'),
            'feu_einsatz_participant_provider' => __('Quelle der Mannschaftsdaten', 'feuer-einsatzberichte'),
            'feu_einsatz_categories' => __('Einsatzstichworte', 'feuer-einsatzberichte'),
            'feu_einsatz_map_zoom' => __('Karten-Zoom', 'feuer-einsatzberichte'),
            'feu_einsatz_map_height' => __('Kartenhöhe', 'feuer-einsatzberichte'),
            'feu_einsatz_auto_map_image' => __('Automatische Kartenbilder', 'feuer-einsatzberichte'),
            'feu_einsatz_map_preview_heading_text' => __('Text im Kartenbild-Panel', 'feuer-einsatzberichte'),
            'feu_einsatz_map_preview_show_panel' => __('Infofeld im Kartenbild', 'feuer-einsatzberichte'),
            'feu_einsatz_map_preview_show_panel_heading' => __('Infofeld-Ueberschrift', 'feuer-einsatzberichte'),
            'feu_einsatz_map_preview_show_panel_address' => __('Infofeld-Adresse', 'feuer-einsatzberichte'),
            'feu_einsatz_map_preview_panel_position' => __('Infofeld-Position', 'feuer-einsatzberichte'),
            'feu_einsatz_map_preview_show_street_label' => __('Straßen-Label am Straßenverlauf', 'feuer-einsatzberichte'),
            'feu_einsatz_map_preview_street_label_prefix' => __('Straßen-Label-Präfix', 'feuer-einsatzberichte'),
            'feu_einsatz_map_preview_street_label_position' => __('Straßen-Label-Position', 'feuer-einsatzberichte'),
            'feu_einsatz_map_preview_show_attribution' => __('Karten-Copyright', 'feuer-einsatzberichte'),
            'feu_einsatz_map_preview_attribution_text' => __('Karten-Copyright-Text', 'feuer-einsatzberichte'),
            'feu_einsatz_map_preview_attribution_position' => __('Karten-Copyright-Position', 'feuer-einsatzberichte'),
            'feu_einsatz_map_label_style' => __('Straßen-Label-Stil', 'feuer-einsatzberichte'),
            'feu_einsatz_map_label_text_color' => __('Straßen-Label-Textfarbe', 'feuer-einsatzberichte'),
            'feu_einsatz_map_preview_highlight_color' => __('Farbe der Straßenmarkierung', 'feuer-einsatzberichte'),
            'feu_einsatz_map_preview_stroke_width' => __('Stärke der Straßenmarkierung', 'feuer-einsatzberichte'),
            'feu_einsatz_map_preview_font_family' => __('Schrift im Kartenbild', 'feuer-einsatzberichte'),
            'feu_einsatz_street_highlight_mode' => __('Modus der Straßenmarkierung', 'feuer-einsatzberichte'),
            'feu_einsatz_map_quick_profiles' => __('Schnellprofile für Berichte', 'feuer-einsatzberichte'),
            'feu_einsatz_street_highlight_length_meters' => __('Länge der Straßenmarkierung', 'feuer-einsatzberichte'),
            'feu_einsatz_street_highlight_radius_meters' => __('Radius der Straßenmarkierung', 'feuer-einsatzberichte'),
            'feu_einsatz_area_page_enabled' => __('Seite Einsatzgebiet', 'feuer-einsatzberichte'),
            'feu_einsatz_area_show_calls' => __('Einsatz-Zonen auf Einsatzgebiet', 'feuer-einsatzberichte'),
            'feu_einsatz_area_postcodes' => __('PLZ/Gebiete Einsatzgebiet', 'feuer-einsatzberichte'),
            'feu_einsatz_area_station_street' => __('Feuerwehrhaus Straße', 'feuer-einsatzberichte'),
            'feu_einsatz_area_station_name' => __('Name der Feuerwehr', 'feuer-einsatzberichte'),
            'feu_einsatz_area_station_postcode' => __('Feuerwehrhaus PLZ', 'feuer-einsatzberichte'),
            'feu_einsatz_area_station_city' => __('Feuerwehrhaus Stadt', 'feuer-einsatzberichte'),
            'feu_einsatz_area_station_logo_id' => __('Feuerwehrhaus Logo', 'feuer-einsatzberichte'),
            'feu_einsatz_area_station_logo_size' => __('Feuerwehrhaus Logo-Größe', 'feuer-einsatzberichte'),
            'feu_einsatz_default_comments_enabled' => __('Standard-Kommentare', 'feuer-einsatzberichte'),
            'feu_einsatz_default_card_variant' => __('Standard-Kartenstil', 'feuer-einsatzberichte'),
            'feu_einsatz_template_single' => __('Vorlage Einzelbeitrag', 'feuer-einsatzberichte'),
            'feu_einsatz_template_overview' => __('Vorlage Einsatzübersicht', 'feuer-einsatzberichte'),
            'feu_einsatz_template_sidebar' => __('Vorlage Sidebar', 'feuer-einsatzberichte'),
            'feu_einsatz_related_reports_display' => __('Weitere Einsatzberichte', 'feuer-einsatzberichte'),
            'feu_einsatz_related_reports_count' => __('Anzahl weitere Einsatzberichte', 'feuer-einsatzberichte'),
            'feu_einsatz_single_desaturate_organizations' => __('Kräfte vor Ort entsättigen', 'feuer-einsatzberichte'),
            'feu_einsatz_single_organizations_display' => __('Darstellung der Kräfte vor Ort', 'feuer-einsatzberichte'),
            'feu_einsatz_single_info_fields' => __('Sichtbare Einsatzinformationen', 'feuer-einsatzberichte'),
            'feu_einsatz_single_map_display_mode' => __('Darstellung von Karte/Bild', 'feuer-einsatzberichte'),
            'feu_einsatz_single_map_privacy_mode' => __('Datenschutz-Verhalten der Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_single_live_map_show_station' => __('Feuerwehrhaus in Live-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_overview_show_stats' => __('Statistik in Übersicht', 'feuer-einsatzberichte'),
            'feu_einsatz_overview_map_mode' => __('Kartenbilder in der Übersicht', 'feuer-einsatzberichte'),
            'feu_einsatz_overview_show_year_filter' => __('Jahresfilter in Übersicht', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_enabled_networks' => __('Aktive Netzwerke', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_image_mode' => __('Bildquelle für Teilen', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_background_id' => __('Share-Karten-Hintergrund', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_fields' => __('Share-Inhalte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_layout' => __('Layout der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_logo_id' => __('Logo der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_badge_text' => __('Badge-Text', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_cta_text' => __('CTA-Text', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_title_color' => __('Titelfarbe der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_description_color' => __('Beschreibungsfarbe der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_panel_color' => __('Panel-Farbe der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_accent_color' => __('Akzentfarbe der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_cta_fill_color' => __('CTA-Hintergrundfarbe', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_cta_text_color' => __('CTA-Textfarbe', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_title_scale' => __('Titelgröße der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_description_scale' => __('Beschreibungsgröße der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_description_max_lines' => __('Maximale Beschreibungszeilen', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_logo_scale' => __('Logo-Größe der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_logo_width' => __('Logo-Breite der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_overlay_enabled' => __('Hintergrund-Overlays der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_image_blur' => __('Bild-Weichzeichnung der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_panel_radius' => __('Panel-Rundung der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_badge_radius' => __('Badge-Rundung der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_link_radius' => __('Link-Rundung der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_text_align' => __('Textausrichtung der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_share_logo_position' => __('Logo-Position der Share-Karte', 'feuer-einsatzberichte'),
            'feu_einsatz_social_meta_enabled' => __('Open Graph und X Cards', 'feuer-einsatzberichte'),
            'feu_einsatz_social_meta_canonical_enabled' => __('Canonical und Meta-Description', 'feuer-einsatzberichte'),
            'feu_einsatz_social_meta_schema_enabled' => __('Schema.org für Suchmaschinen', 'feuer-einsatzberichte'),
            'feu_einsatz_social_meta_twitter_site' => __('X/Twitter @Handle', 'feuer-einsatzberichte'),
            'feu_einsatz_role_access' => __('Zugriffsrechte', 'feuer-einsatzberichte'),
            'feu_einsatz_feature_organizations_enabled' => __('Funktion: Kräfte vor Ort', 'feuer-einsatzberichte'),
            'feu_einsatz_settings_section_visibility' => __('Sichtbare Einstellungsbereiche', 'feuer-einsatzberichte'),
            'feu_einsatz_default_participant_function' => __('Standardfunktion', 'feuer-einsatzberichte'),
            'feu_einsatz_backup_retention_limit' => __('Archiv-Limit', 'feuer-einsatzberichte'),
            'feu_einsatz_photo_watermark_enabled' => __('Foto-Wasserzeichen', 'feuer-einsatzberichte'),
            'feu_einsatz_photo_watermark_text' => __('Wasserzeichen-Text', 'feuer-einsatzberichte'),
            'feu_einsatz_photo_watermark_image_id' => __('Wasserzeichen-Bild', 'feuer-einsatzberichte'),
            'feu_einsatz_photo_watermark_opacity' => __('Wasserzeichen-Deckkraft', 'feuer-einsatzberichte'),
            'feu_einsatz_photo_watermark_scale' => __('Wasserzeichen-Größe', 'feuer-einsatzberichte'),
        ];
        $changed_settings = [];

        foreach ($setting_labels as $setting_key => $setting_label) {
            $before_value = $previous_settings[$setting_key] ?? null;
            $after_value = $current_settings[$setting_key] ?? null;

            if (wp_json_encode($before_value) === wp_json_encode($after_value)) {
                continue;
            }

            $changed_settings[$setting_key] = [
                'label' => $setting_label,
                'before' => $before_value,
                'after' => $after_value,
            ];
        }

        $map_preview_style_setting_keys = [
            'feu_einsatz_map_zoom',
            'feu_einsatz_map_height',
            'feu_einsatz_map_preview_heading_text',
            'feu_einsatz_map_preview_show_panel',
            'feu_einsatz_map_preview_show_panel_heading',
            'feu_einsatz_map_preview_show_panel_address',
            'feu_einsatz_map_preview_panel_position',
            'feu_einsatz_map_preview_show_street_label',
            'feu_einsatz_map_preview_street_label_prefix',
            'feu_einsatz_map_preview_street_label_position',
            'feu_einsatz_map_preview_show_attribution',
            'feu_einsatz_map_preview_attribution_text',
            'feu_einsatz_map_preview_attribution_position',
            'feu_einsatz_map_label_style',
            'feu_einsatz_map_label_text_color',
            'feu_einsatz_map_preview_highlight_color',
            'feu_einsatz_map_preview_stroke_width',
            'feu_einsatz_map_preview_font_family',
            'feu_einsatz_street_highlight_mode',
            'feu_einsatz_street_highlight_length_meters',
            'feu_einsatz_street_highlight_radius_meters',
            'feu_einsatz_street_highlight_include_pedestrian',
            'feu_einsatz_area_station_street',
            'feu_einsatz_area_station_name',
            'feu_einsatz_area_station_postcode',
            'feu_einsatz_area_station_city',
            'feu_einsatz_area_station_logo_id',
            'feu_einsatz_area_station_logo_size',
        ];
        $map_preview_settings_changed = !empty(array_intersect(array_keys($changed_settings), $map_preview_style_setting_keys));

        FEU_Einsatz_Logger::log(
            'settings_saved',
            'settings',
            0,
            __('Plugin-Einstellungen gespeichert', 'feuer-einsatzberichte'),
            [
                'changed_count' => count($changed_settings),
                'changed_settings' => $changed_settings,
                'default_comments_enabled' => 1 === (int) get_option('feu_einsatz_default_comments_enabled', 0),
                'backup_retention_limit' => (int) get_option('feu_einsatz_backup_retention_limit', 5),
                'selected_categories' => FEU_Einsatz_Report_Taxonomy::get_selected_ids(),
            ]
        );

        $success_message = __('Einstellungen wurden erfolgreich gespeichert.', 'feuer-einsatzberichte');

        if ($map_preview_settings_changed) {
            $success_message .= ' ' . __('Neue Karten-Einstellungen gelten sofort für neue Berichte. Bereits vorhandene Kartenbilder können bei Bedarf manuell neu aufgebaut werden.', 'feuer-einsatzberichte');
        }

        // Persist the confirmation across the POST/redirect/GET cycle. This is
        // deliberately user-scoped, so one administrator never sees another
        // administrator's confirmation.
        set_transient($settings_notice_key, $success_message, MINUTE_IN_SECONDS);

        $saved_tab = isset($_POST['feu_einsatz_active_tab'])
            ? sanitize_key(wp_unslash($_POST['feu_einsatz_active_tab']))
            : 'allgemein';
        $saved_tab = in_array($saved_tab, ['allgemein', 'module', 'vorlagen', 'zugriff', 'medien', 'sozial', 'funktionen', 'organisationen', 'kategorien', 'karten', 'strassenregister', 'manifest', 'shortcodes', 'daten'], true)
            ? $saved_tab
            : 'allgemein';
        if (!FEU_Einsatz_Admin::is_settings_tab_visible($saved_tab)) {
            $saved_tab = 'module';
        }
        $redirect_url = add_query_arg(
            [
                'page' => 'feu-einsatz-einstellungen',
                'settings-updated' => 'true',
                'tab' => $saved_tab,
                'map-settings-updated' => $map_preview_settings_changed ? '1' : '0',
            ],
            admin_url('admin.php')
        );

        // A few managed WordPress hosts emit output before this template is reached.
        // In that case a redirect cannot be sent; continuing to render the settings
        // page is safer than leaving the administrator on a blank response.
        if (!headers_sent() && wp_safe_redirect($redirect_url)) {
            exit;
        }

        delete_transient($settings_notice_key);
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($success_message) . '</p></div>';
    }
}

if (isset($_GET['settings-updated']) && 'true' === sanitize_key(wp_unslash($_GET['settings-updated']))) {
    $saved_notice = is_string($settings_saved_flash) && '' !== $settings_saved_flash
        ? $settings_saved_flash
        : __('Einstellungen wurden erfolgreich gespeichert.', 'feuer-einsatzberichte');

    if (
        (false === $settings_saved_flash || !is_string($settings_saved_flash) || '' === $settings_saved_flash)
        && isset($_GET['map-settings-updated'])
        && '1' === sanitize_key(wp_unslash($_GET['map-settings-updated']))
    ) {
        $saved_notice .= ' ' . __('Neue Karten-Einstellungen gelten sofort für neue Berichte. Bereits vorhandene Kartenbilder können bei Bedarf manuell neu aufgebaut werden.', 'feuer-einsatzberichte');
    }

    echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($saved_notice) . '</p></div>';
} elseif (is_string($settings_saved_flash) && '' !== $settings_saved_flash) {
    echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($settings_saved_flash) . '</p></div>';
}

$settings_tabs = ['allgemein', 'module', 'vorlagen', 'zugriff', 'medien', 'sozial', 'funktionen', 'organisationen', 'kategorien', 'karten', 'strassenregister', 'manifest', 'shortcodes', 'daten'];
$visible_settings_tabs = array_values(array_filter($settings_tabs, static function ($tab) {
    return FEU_Einsatz_Admin::is_settings_tab_visible($tab);
}));
$active_tab = 'allgemein';
$legacy_settings_tab_aliases = [
    'einzelbeitrag' => 'allgemein',
    'uebersicht' => 'allgemein',
    'sicherheit' => 'allgemein',
];

if (isset($_POST['feu_einsatz_active_tab'])) {
    $requested_tab = sanitize_key(wp_unslash($_POST['feu_einsatz_active_tab']));
    $requested_tab = $legacy_settings_tab_aliases[$requested_tab] ?? $requested_tab;

    if (in_array($requested_tab, $visible_settings_tabs, true)) {
        $active_tab = $requested_tab;
    }
} elseif (isset($_GET['tab'])) {
    $requested_tab = sanitize_key(wp_unslash($_GET['tab']));
    $requested_tab = $legacy_settings_tab_aliases[$requested_tab] ?? $requested_tab;

    if (in_array($requested_tab, $visible_settings_tabs, true)) {
        $active_tab = $requested_tab;
    }
}

$is_karten_tab = 'karten' === $active_tab;
$is_strassenregister_tab = 'strassenregister' === $active_tab;
$is_manifest_tab = 'manifest' === $active_tab;

$functions = get_option('feu_einsatz_functions', FEU_Einsatz_Installer::get_default_functions());
$participant_fallback_function = FEU_Einsatz_Installer::get_default_participant_function();

$selected_categories = FEU_Einsatz_Report_Taxonomy::get_selected_ids();
$map_zoom = get_option('feu_einsatz_map_zoom', 16);
$map_height = get_option('feu_einsatz_map_height', 400);
$auto_map_image = get_option('feu_einsatz_auto_map_image', 1);
$map_preview_heading_text = (string) get_option('feu_einsatz_map_preview_heading_text', '');
$map_preview_show_panel = (int) get_option('feu_einsatz_map_preview_show_panel', 1);
$map_preview_show_panel_heading = (int) get_option('feu_einsatz_map_preview_show_panel_heading', 1);
$map_preview_show_panel_address = (int) get_option('feu_einsatz_map_preview_show_panel_address', 1);
$map_preview_panel_position = $this->normalize_map_preview_position(get_option('feu_einsatz_map_preview_panel_position', 'bottom-left'), 'bottom-left');
$map_preview_show_street_label = (int) get_option('feu_einsatz_map_preview_show_street_label', 1);
$map_preview_street_label_prefix = (string) get_option('feu_einsatz_map_preview_street_label_prefix', 'Einsatzort');
if (in_array($map_preview_street_label_prefix, ['Einsatz Straße', 'Einsatz Strasse'], true)) {
    $map_preview_street_label_prefix = 'Einsatzort';
}
$map_preview_street_label_position = $this->normalize_map_preview_position(get_option('feu_einsatz_map_preview_street_label_position', 'auto'), 'auto', true);
$map_preview_show_attribution = (int) get_option('feu_einsatz_map_preview_show_attribution', 1);
$map_preview_attribution_text = (string) get_option('feu_einsatz_map_preview_attribution_text', 'Leaflet | ' . html_entity_decode('&copy;', ENT_QUOTES, 'UTF-8') . ' OpenStreetMap contributors');
$map_preview_attribution_position = $this->normalize_map_preview_position(get_option('feu_einsatz_map_preview_attribution_position', 'bottom-right'), 'bottom-right');
$map_preview_position_options = $this->get_map_preview_position_options(false);
$map_preview_label_position_options = $this->get_map_preview_position_options(true);
$map_label_style = $this->normalize_map_label_style(get_option('feu_einsatz_map_label_style', 'bubble'));
$map_label_text_color = sanitize_hex_color((string) get_option('feu_einsatz_map_label_text_color', '#ffffff')) ?: '#ffffff';
$map_preview_highlight_color = (string) get_option('feu_einsatz_map_preview_highlight_color', '#d92d20');
$map_preview_stroke_width = max(3, min(18, absint(get_option('feu_einsatz_map_preview_stroke_width', 8))));
$street_highlight_mode = sanitize_key((string) get_option('feu_einsatz_street_highlight_mode', 'full'));
if (!in_array($street_highlight_mode, ['full', 'length', 'radius'], true)) {
    $street_highlight_mode = 'full';
}
$street_highlight_length_meters = max(20, min(5000, absint(get_option('feu_einsatz_street_highlight_length_meters', 100)) ?: 100));
$street_highlight_radius_meters = max(20, min(5000, absint(get_option('feu_einsatz_street_highlight_radius_meters', 100)) ?: 100));
$street_highlight_include_pedestrian = 1 === (int) get_option('feu_einsatz_street_highlight_include_pedestrian', 1);
$map_preview_font_family = $this->normalize_map_preview_font_family(get_option('feu_einsatz_map_preview_font_family', 'auto'));
$map_preview_font_options = $this->get_map_preview_font_option_definitions();
$area_page_enabled = (int) get_option('feu_einsatz_area_page_enabled', 0);
$area_show_calls = (int) get_option('feu_einsatz_area_show_calls', 1);
$area_entries = FEU_Einsatz_Template_Helpers::sanitize_area_entry_list(get_option('feu_einsatz_area_postcodes', []));
$area_station_street = sanitize_text_field(get_option('feu_einsatz_area_station_street', ''));
$area_station_name = sanitize_text_field(get_option('feu_einsatz_area_station_name', ''));
$area_station_postcode = preg_replace('/\D+/', '', sanitize_text_field(get_option('feu_einsatz_area_station_postcode', '')));
$area_station_city = sanitize_text_field(get_option('feu_einsatz_area_station_city', 'Hamburg'));
$area_station_logo_id = absint(get_option('feu_einsatz_area_station_logo_id', 0));
$area_station_logo_size = max(20, min(96, absint(get_option('feu_einsatz_area_station_logo_size', 40))));
$area_station_logo_url = $area_station_logo_id ? wp_get_attachment_image_url($area_station_logo_id, 'medium') : '';
$default_comments_enabled = (int) get_option('feu_einsatz_default_comments_enabled', 0);
$default_card_variant = FEU_Einsatz_Template_Helpers::normalize_report_card_variant(get_option('feu_einsatz_default_card_variant', 'modern'));
$selected_templates = [];
foreach (FEU_Einsatz_Template_Manager::TYPES as $template_type) {
    $selected_templates[$template_type] = FEU_Einsatz_Template_Manager::get_selected($template_type);
}
$related_reports_display = FEU_Einsatz_Template_Helpers::normalize_related_reports_display(get_option('feu_einsatz_related_reports_display', 'cards'));
$related_reports_count = max(1, min(12, absint(get_option('feu_einsatz_related_reports_count', 6))));
$single_live_map_show_station = (int) get_option('feu_einsatz_single_live_map_show_station', 0);
$single_desaturate_organizations = (int) get_option('feu_einsatz_single_desaturate_organizations', 0);
$single_organizations_display = FEU_Einsatz_Template_Helpers::normalize_single_organizations_display(get_option('feu_einsatz_single_organizations_display', 'chips'));
$single_info_fields = FEU_Einsatz_Template_Helpers::normalize_single_info_fields(
    get_option('feu_einsatz_single_info_fields', FEU_Einsatz_Template_Helpers::get_default_single_info_fields())
);
$single_map_display_mode = FEU_Einsatz_Template_Helpers::normalize_single_map_display_mode(get_option('feu_einsatz_single_map_display_mode', 'live'));
$single_map_privacy_mode = FEU_Einsatz_Template_Helpers::normalize_single_map_privacy_mode(get_option('feu_einsatz_single_map_privacy_mode', 'always'));
$overview_show_stats = (int) get_option('feu_einsatz_overview_show_stats', 1);
$overview_map_mode = FEU_Einsatz_Template_Helpers::normalize_overview_map_mode(get_option('feu_einsatz_overview_map_mode', 'all'));
$overview_show_year_filter = (int) get_option('feu_einsatz_overview_show_year_filter', 1);
$social_share_network_definitions = FEU_Einsatz_Social_Share_Settings::get_social_share_network_definitions();
$social_share_enabled_networks = FEU_Einsatz_Social_Share_Settings::normalize_social_share_networks(
    get_option('feu_einsatz_social_share_enabled_networks', FEU_Einsatz_Template_Helpers::get_default_social_share_networks())
);
$social_share_image_mode = FEU_Einsatz_Social_Share_Settings::normalize_social_share_image_mode(get_option('feu_einsatz_social_share_image_mode', 'post_image'));
$social_share_background_id = absint(get_option('feu_einsatz_social_share_background_id', 0));
$social_share_background_url = $social_share_background_id ? wp_get_attachment_image_url($social_share_background_id, 'medium') : '';
$social_share_field_definitions = FEU_Einsatz_Social_Share_Settings::get_social_share_field_definitions();
$social_share_fields = FEU_Einsatz_Social_Share_Settings::normalize_social_share_fields(
    get_option('feu_einsatz_social_share_fields', FEU_Einsatz_Template_Helpers::get_default_social_share_fields())
);
$social_share_layout_definitions = FEU_Einsatz_Social_Share_Settings::get_social_share_layout_definitions();
$social_share_layout = FEU_Einsatz_Social_Share_Settings::normalize_social_share_layout(
    get_option('feu_einsatz_social_share_layout', 'wide')
);
$social_share_logo_id = absint(get_option('feu_einsatz_social_share_logo_id', 0));
$social_share_logo_url = $social_share_logo_id ? wp_get_attachment_image_url($social_share_logo_id, 'medium') : '';
$social_share_badge_text = FEU_Einsatz_Social_Share_Settings::normalize_social_share_card_text(
    get_option('feu_einsatz_social_share_badge_text', 'PRESSEMITTEILUNG'),
    'PRESSEMITTEILUNG'
);
$social_share_cta_text = FEU_Einsatz_Social_Share_Settings::normalize_social_share_card_text(
    get_option('feu_einsatz_social_share_cta_text', 'Weitere Infos'),
    'Weitere Infos'
);
$social_share_title_color = sanitize_hex_color((string) get_option('feu_einsatz_social_share_title_color', '#ffffff')) ?: '#ffffff';
$social_share_description_color = sanitize_hex_color((string) get_option('feu_einsatz_social_share_description_color', '#dbeafe')) ?: '#dbeafe';
$social_share_panel_color = sanitize_hex_color((string) get_option('feu_einsatz_social_share_panel_color', '#0f2f5f')) ?: '#0f2f5f';
$social_share_accent_color = sanitize_hex_color((string) get_option('feu_einsatz_social_share_accent_color', '#ef233c')) ?: '#ef233c';
$social_share_cta_fill_color = sanitize_hex_color((string) get_option('feu_einsatz_social_share_cta_fill_color', '#ffffff')) ?: '#ffffff';
$social_share_cta_text_color = sanitize_hex_color((string) get_option('feu_einsatz_social_share_cta_text_color', '#0f2f5f')) ?: '#0f2f5f';
$social_share_title_scale = max(70, min(180, absint(get_option('feu_einsatz_social_share_title_scale', 118))));
$social_share_description_scale = max(70, min(180, absint(get_option('feu_einsatz_social_share_description_scale', 112))));
$social_share_description_max_lines = max(2, min(10, absint(get_option('feu_einsatz_social_share_description_max_lines', 5))));
$social_share_logo_scale = max(40, min(220, absint(get_option('feu_einsatz_social_share_logo_scale', 100))));
$social_share_logo_width = max(60, min(520, absint(get_option('feu_einsatz_social_share_logo_width', 220))));
$social_share_overlay_enabled = (int) get_option('feu_einsatz_social_share_overlay_enabled', 1);
$social_share_image_blur = max(0, min(20, absint(get_option('feu_einsatz_social_share_image_blur', 0))));
$social_share_panel_radius = max(0, min(120, absint(get_option('feu_einsatz_social_share_panel_radius', 30))));
$social_share_badge_radius = max(0, min(120, absint(get_option('feu_einsatz_social_share_badge_radius', 40))));
$social_share_link_radius = max(0, min(80, absint(get_option('feu_einsatz_social_share_link_radius', 14))));
$social_share_text_align_options = FEU_Einsatz_Social_Share_Settings::get_social_share_text_align_options();
$social_share_text_align = FEU_Einsatz_Social_Share_Settings::normalize_social_share_text_align(
    get_option('feu_einsatz_social_share_text_align', 'auto')
);
$social_share_logo_position_options = FEU_Einsatz_Social_Share_Settings::get_social_share_logo_position_options();
$social_share_logo_position = FEU_Einsatz_Social_Share_Settings::normalize_social_share_logo_position(
    get_option('feu_einsatz_social_share_logo_position', 'bottom-right')
);
$social_meta_enabled = (int) get_option('feu_einsatz_social_meta_enabled', 1);
$social_meta_canonical_enabled = (int) get_option('feu_einsatz_social_meta_canonical_enabled', 1);
$social_meta_schema_enabled = (int) get_option('feu_einsatz_social_meta_schema_enabled', 1);
$social_meta_twitter_site = FEU_Einsatz_Social_Share_Settings::normalize_social_share_account_handle(
    get_option('feu_einsatz_social_meta_twitter_site', '')
);
$social_share_preview_example = [
    'site_name' => (string) get_bloginfo('name'),
    'badge' => $social_share_badge_text,
    'title' => 'FEUK – Beispielstraße',
    'number' => '55/2026',
    'date' => '30.04.2026',
    'time' => '20:58',
    'category' => 'FEUK',
    'street' => 'Beispielstraße',
    'location' => '22547 Hamburg',
    'description' => 'Kurzer Beispieltext für die Share-Karte. So sehen Titel, Metadaten und Beschreibung direkt auf dem Bild aus.',
    'url' => home_url('/einsaetze/beispiel/'),
];
$social_share_preview_example['title'] = 'FEUK – Beispielstraße';
$social_share_preview_example['street'] = 'Beispielstraße';
$social_share_preview_example['description'] = 'Kurzer Beispieltext für die Share-Karte. So sehen Titel, Metadaten und Beschreibung direkt auf dem Bild aus.';
$card_variants = FEU_Einsatz_Template_Helpers::get_report_card_variant_definitions();
$backup_retention_limit = max(1, absint(get_option('feu_einsatz_backup_retention_limit', 5)));
$photo_watermark_enabled = get_option('feu_einsatz_photo_watermark_enabled', 1);
$photo_watermark_text = get_option('feu_einsatz_photo_watermark_text', get_bloginfo('name'));
$photo_watermark_image_id = absint(get_option('feu_einsatz_photo_watermark_image_id', 0));
$photo_watermark_opacity = max(5, min(100, absint(get_option('feu_einsatz_photo_watermark_opacity', 36))));
$photo_watermark_scale = max(10, min(90, absint(get_option('feu_einsatz_photo_watermark_scale', 42))));
$photo_watermark_image_url = $photo_watermark_image_id ? wp_get_attachment_image_url($photo_watermark_image_id, 'medium') : '';
$map_preview_live_station_feature = FEU_Einsatz_Template_Helpers::get_station_feature_from_settings();
$map_preview_live_center = [
    'lat' => 53.5853,
    'lng' => 9.8827,
];

if (
    is_array($map_preview_live_station_feature)
    && isset($map_preview_live_station_feature['latitude'], $map_preview_live_station_feature['longitude'])
    && is_numeric($map_preview_live_station_feature['latitude'])
    && is_numeric($map_preview_live_station_feature['longitude'])
) {
    $map_preview_live_center = [
        'lat' => (float) $map_preview_live_station_feature['latitude'],
        'lng' => (float) $map_preview_live_station_feature['longitude'],
    ];
}

$map_preview_live_address = trim(implode(', ', array_filter([
    $area_station_street ?: 'Beispielstrasse',
    trim(($area_station_postcode ?: '22547') . ' ' . ($area_station_city ?: 'Hamburg')),
])));

if ('' !== $map_preview_live_address) {
    $map_preview_live_address .= ', Deutschland';
}

$map_preview_live_geometry_payload = $is_karten_tab
    ? FEU_Einsatz_Template_Helpers::get_station_street_geometry_from_settings(false)
    : false;
$map_preview_live_sample_geometry = (
    is_array($map_preview_live_geometry_payload)
    && !empty($map_preview_live_geometry_payload['geometry'])
    && is_array($map_preview_live_geometry_payload['geometry'])
)
    ? $map_preview_live_geometry_payload['geometry']
    : [];
$map_preview_live_highlight = FEU_Einsatz_Template_Helpers::apply_street_highlight_mode(
    $map_preview_live_sample_geometry,
    $map_preview_live_center['lat'] + 0.00015,
    $map_preview_live_center['lng'] + 0.00015
);
$map_preview_live_sample_geometry = $map_preview_live_highlight['geometry'];

$map_preview_live_fallback_markup = $is_karten_tab
    ? FEU_Einsatz_Template_Helpers::build_local_map_preview_markup([
        'latitude' => $map_preview_live_center['lat'] + 0.00015,
        'longitude' => $map_preview_live_center['lng'] + 0.00015,
        'center' => [$map_preview_live_center['lat'], $map_preview_live_center['lng']],
        'geometry' => $map_preview_live_sample_geometry,
        'address' => $map_preview_live_address,
        'height' => $map_height,
        'station' => false,
        'show_station' => false,
        'line_color' => $map_preview_highlight_color,
        'line_width' => $map_preview_stroke_width,
        'font_stack' => isset($map_preview_font_options[$map_preview_font_family]['css_stack'])
            ? (string) $map_preview_font_options[$map_preview_font_family]['css_stack']
            : '"Segoe UI", Arial, sans-serif',
        'heading_text' => $map_preview_heading_text,
        'preview_mode' => 'minimal',
        'highlight_mode' => $map_preview_live_highlight['mode'],
        'highlight_radius_meters' => $map_preview_live_highlight['radius_meters'],
    ])
    : '';
$settings_history = $this->get_settings_history();
$street_cache_entries = $is_karten_tab ? FEU_Einsatz_Street_Cache::get_cache_entry_count() : 0;
$street_registry_entries = $is_strassenregister_tab ? $this->db->get_street_registry_entries(['limit' => 1000]) : [];
$street_suggestion_records = $is_strassenregister_tab ? FEU_Einsatz_Template_Helpers::get_street_suggestion_records(1000) : [];
$plugin_access_roles = 'zugriff' === $active_tab ? FEU_Einsatz_Admin::get_plugin_access_roles() : [];
$plugin_access_sections = 'zugriff' === $active_tab ? FEU_Einsatz_Admin::get_plugin_access_sections() : [];
$plugin_role_access_settings = 'zugriff' === $active_tab ? FEU_Einsatz_Admin::get_plugin_role_access_settings() : [];
$plugin_full_access_roles = 'zugriff' === $active_tab ? FEU_Einsatz_Admin::get_plugin_full_access_roles() : [];
$generated_map_rebuild_candidates = $is_karten_tab ? $this->count_generated_map_rebuild_candidates() : 0;
$generated_map_rebuild_from = isset($_POST['feu_einsatz_generated_map_rebuild_from'])
    ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_generated_map_rebuild_from']))
    : '';
$generated_map_rebuild_to = isset($_POST['feu_einsatz_generated_map_rebuild_to'])
    ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_generated_map_rebuild_to']))
    : '';
$remote_manifest_url = FEU_Einsatz_Updater::get_manifest_url();
$updater = Feuer_Einsatzberichte_Core::get_instance()->get_updater();
$remote_manifest_payload = ($is_manifest_tab && $updater instanceof FEU_Einsatz_Updater) ? $updater->get_manifest_payload() : false;
$manifest_path = FEU_EINSATZ_PLUGIN_DIR . 'update-manifest.json';
$manifest_contents = $is_manifest_tab && file_exists($manifest_path)
    ? trim((string) file_get_contents($manifest_path))
    : '';
$manifest_display_payload = '' !== $manifest_contents ? json_decode($manifest_contents, true) : null;
if (!is_array($manifest_display_payload) && is_array($remote_manifest_payload)) {
    $manifest_display_payload = $remote_manifest_payload;
}
$manifest_display_contents = '';
if (is_array($manifest_display_payload)) {
    unset($manifest_display_payload['download_url'], $manifest_display_payload['package'], $manifest_display_payload['package_hash'], $manifest_display_payload['homepage'], $manifest_display_payload['details_url'], $manifest_display_payload['icons'], $manifest_display_payload['banners']);
    $manifest_display_contents = (string) wp_json_encode($manifest_display_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
$release_notes_path = FEU_EINSATZ_PLUGIN_DIR . 'release-notes.json';
$release_notes_contents = $is_manifest_tab && file_exists($release_notes_path)
    ? trim((string) file_get_contents($release_notes_path))
    : '';
$release_notes_data = json_decode($release_notes_contents, true);
$release_notes_entries = (is_array($release_notes_data) && !empty($release_notes_data['releases']) && is_array($release_notes_data['releases']))
    ? $release_notes_data['releases']
    : [];
// Nur Pfade innerhalb des Plugins anzeigen, nie den Serverpfad der Installation.
$functions_reference_path = 'docs/PLUGIN_FUNCTIONS_AND_FILES.md';
$update_guide_path = 'docs/UPDATE_HOSTING_AND_GITHUB.md';
$docs_directory = 'docs/';
$templates_directory = 'templates/';
$all_categories = FEU_Einsatz_Report_Taxonomy::enabled()
    ? get_terms(['taxonomy' => FEU_Einsatz_Report_Taxonomy::TAXONOMY, 'hide_empty' => false])
    : get_categories(['hide_empty' => false]);
$all_categories = is_wp_error($all_categories) ? [] : $all_categories;
$keyword_list_taxonomy = FEU_Einsatz_Report_Taxonomy::enabled() ? FEU_Einsatz_Report_Taxonomy::TAXONOMY : 'category';
$keyword_list_root = FEU_Einsatz_Report_Taxonomy::find_root_term($keyword_list_taxonomy);
$all_categories = array_values(array_filter($all_categories, static function ($term) use ($keyword_list_root, $keyword_list_taxonomy) {
    return $term instanceof WP_Term && $keyword_list_root instanceof WP_Term
        && (int) $term->term_id !== (int) $keyword_list_root->term_id
        && term_is_ancestor_of((int) $keyword_list_root->term_id, (int) $term->term_id, $keyword_list_taxonomy);
}));
$keyword_migration_preflight = FEU_Einsatz_Report_Taxonomy::enabled() ? [] : FEU_Einsatz_Keyword_Migration::preflight();
$keyword_migration_run = FEU_Einsatz_Keyword_Migration::get_run();
$keyword_migration_notice = get_transient('feu_einsatz_keyword_notice_' . get_current_user_id());
delete_transient('feu_einsatz_keyword_notice_' . get_current_user_id());
$default_categories_root = get_term_by('slug', 'einsatze', 'category');
$default_categories_prompt = 1 === (int) get_option('feu_einsatz_default_categories_prompt', 0);
$organizations = $this->db->get_organizations([
    'include_archived' => true,
]);
?>

<div class="wrap feu-einsatz-settings feu-admin-page">
    <div class="feu-admin-page-header">
        <div class="feu-admin-page-heading">
            <h1 class="wp-heading-inline"><?php _e('Einstellungen', 'feuer-einsatzberichte'); ?></h1>
        </div>
    </div>

    <div class="feu-admin-settings-shell feu-admin-settings-shell--topnav">
        <div class="feu-admin-settings-topbar">
            <?php
            echo FEU_Einsatz_Template_Helpers::render('templates/admin/settings/partials/tabs.php', [
                'active_tab' => $active_tab,
            ]);
            ?>
        </div>

        <form method="post" action="" id="feu-einsatz-settings-form" class="feu-admin-settings-main">
        <?php wp_nonce_field('feu_einsatz_save_settings', 'feu_einsatz_settings_nonce'); ?>
        <input type="hidden" name="feu_einsatz_settings_action" value="save" />
        <input type="hidden" name="feu_einsatz_active_tab" id="feu_einsatz_active_tab" value="<?php echo esc_attr($active_tab); ?>" />
        <div class="feu-admin-form-footer">
            <p class="submit">
                <input type="submit"
                       name="submit"
                       id="submit"
                       class="button button-primary"
                       formnovalidate
                       value="<?php echo esc_attr__('Einstellungen speichern', 'feuer-einsatzberichte'); ?>" />
            </p>
        </div>

        <nav class="feu-settings-section-links" aria-label="<?php esc_attr_e('Abschnitte auf dieser Seite', 'feuer-einsatzberichte'); ?>" hidden data-feu-settings-section-links></nav>

        <div class="feu-admin-settings-sections">
        <?php
        echo FEU_Einsatz_Template_Helpers::render_guarded('templates/admin/settings/partials/tab-allgemein.php', [
            'active_tab' => $active_tab,
            'auto_map_image' => $auto_map_image,
            'default_comments_enabled' => $default_comments_enabled,
            'default_card_variant' => $default_card_variant,
            'card_variants' => $card_variants,
            'overview_show_stats' => $overview_show_stats,
            'overview_map_mode' => $overview_map_mode,
            'overview_show_year_filter' => $overview_show_year_filter,
            'backup_retention_limit' => $backup_retention_limit,
            'related_reports_display' => $related_reports_display,
            'related_reports_count' => $related_reports_count,
            'single_desaturate_organizations' => $single_desaturate_organizations,
            'single_organizations_display' => $single_organizations_display,
            'single_info_fields' => $single_info_fields,
            'single_map_display_mode' => $single_map_display_mode,
            'single_map_privacy_mode' => $single_map_privacy_mode,
            'settings_history' => $settings_history,
            'factory_reset_code' => $factory_reset_code,
            'selected_purge_sections' => $selected_purge_sections,
        ], 'Einstellungen: Allgemein');

        echo FEU_Einsatz_Template_Helpers::render_guarded('templates/admin/settings/partials/tab-module.php', [
            'active_tab' => $active_tab,
            'settings_section_definitions' => FEU_Einsatz_Admin::get_settings_section_definitions(),
            'settings_section_visibility' => FEU_Einsatz_Admin::get_settings_section_visibility(),
        ], 'Einstellungen: Module');

        echo FEU_Einsatz_Template_Helpers::render_guarded('templates/admin/settings/partials/tab-vorlagen.php', [
            'active_tab' => $active_tab,
            'selected_templates' => $selected_templates,
        ], 'Einstellungen: Vorlagen');

        echo FEU_Einsatz_Template_Helpers::render_guarded('templates/admin/settings/partials/tab-zugriff.php', [
            'active_tab' => $active_tab,
            'plugin_access_roles' => $plugin_access_roles,
            'plugin_access_sections' => $plugin_access_sections,
            'plugin_role_access_settings' => $plugin_role_access_settings,
            'plugin_full_access_roles' => $plugin_full_access_roles,
        ], 'Einstellungen: Zugriff');

        echo FEU_Einsatz_Template_Helpers::render_guarded('templates/admin/settings/partials/tab-medien.php', [
            'active_tab' => $active_tab,
            'photo_watermark_enabled' => $photo_watermark_enabled,
            'photo_watermark_text' => $photo_watermark_text,
            'photo_watermark_image_id' => $photo_watermark_image_id,
            'photo_watermark_image_url' => $photo_watermark_image_url,
            'photo_watermark_opacity' => $photo_watermark_opacity,
            'photo_watermark_scale' => $photo_watermark_scale,
        ], 'Einstellungen: Medien');

        echo FEU_Einsatz_Template_Helpers::render_guarded('templates/admin/settings/partials/tab-sozial.php', [
            'active_tab' => $active_tab,
            'social_share_network_definitions' => $social_share_network_definitions,
            'social_share_enabled_networks' => $social_share_enabled_networks,
            'social_share_image_mode' => $social_share_image_mode,
            'social_share_background_id' => $social_share_background_id,
            'social_share_background_url' => $social_share_background_url,
            'social_share_field_definitions' => $social_share_field_definitions,
            'social_share_fields' => $social_share_fields,
            'social_share_layout_definitions' => $social_share_layout_definitions,
            'social_share_layout' => $social_share_layout,
            'social_share_logo_id' => $social_share_logo_id,
            'social_share_logo_url' => $social_share_logo_url,
            'social_share_badge_text' => $social_share_badge_text,
            'social_share_cta_text' => $social_share_cta_text,
            'social_share_title_color' => $social_share_title_color,
            'social_share_description_color' => $social_share_description_color,
            'social_share_panel_color' => $social_share_panel_color,
            'social_share_accent_color' => $social_share_accent_color,
            'social_share_cta_fill_color' => $social_share_cta_fill_color,
            'social_share_cta_text_color' => $social_share_cta_text_color,
            'social_share_title_scale' => $social_share_title_scale,
            'social_share_description_scale' => $social_share_description_scale,
            'social_share_description_max_lines' => $social_share_description_max_lines,
            'social_share_logo_scale' => $social_share_logo_scale,
            'social_share_logo_width' => $social_share_logo_width,
            'social_share_overlay_enabled' => $social_share_overlay_enabled,
            'social_share_image_blur' => $social_share_image_blur,
            'social_share_panel_radius' => $social_share_panel_radius,
            'social_share_badge_radius' => $social_share_badge_radius,
            'social_share_link_radius' => $social_share_link_radius,
            'social_share_text_align_options' => $social_share_text_align_options,
            'social_share_text_align' => $social_share_text_align,
            'social_share_logo_position_options' => $social_share_logo_position_options,
            'social_share_logo_position' => $social_share_logo_position,
            'social_meta_enabled' => $social_meta_enabled,
            'social_meta_canonical_enabled' => $social_meta_canonical_enabled,
            'social_meta_schema_enabled' => $social_meta_schema_enabled,
            'social_meta_twitter_site' => $social_meta_twitter_site,
            'social_share_preview_example' => $social_share_preview_example,
        ], 'Einstellungen: Soziale Netzwerke');

        echo FEU_Einsatz_Template_Helpers::render_guarded('templates/admin/settings/partials/tab-funktionen.php', [
            'active_tab' => $active_tab,
            'functions' => $functions,
            'participant_fallback_function' => $participant_fallback_function,
        ], 'Einstellungen: Funktionen');

        echo FEU_Einsatz_Template_Helpers::render_guarded('templates/admin/settings/partials/tab-organisationen.php', [
            'active_tab' => $active_tab,
            'organizations' => $organizations,
            'organizations_enabled' => (int) get_option('feu_einsatz_feature_organizations_enabled', 1),
        ], 'Einstellungen: Organisationen');

        echo FEU_Einsatz_Template_Helpers::render_guarded('templates/admin/settings/partials/tab-kategorien.php', [
            'active_tab' => $active_tab,
            'all_categories' => $all_categories,
            'selected_categories' => $selected_categories,
            'default_categories_root' => $default_categories_root,
            'default_categories_prompt' => $default_categories_prompt,
            'keyword_migration_preflight' => $keyword_migration_preflight,
            'keyword_migration_run' => $keyword_migration_run,
            'keyword_migration_notice' => $keyword_migration_notice,
        ], 'Einstellungen: Einsatzstichworte');

        echo FEU_Einsatz_Template_Helpers::render_guarded('templates/admin/settings/partials/tab-karten.php', [
            'active_tab' => $active_tab,
            'auto_map_image' => $auto_map_image,
            'map_zoom' => $map_zoom,
            'map_height' => $map_height,
            'map_preview_heading_text' => $map_preview_heading_text,
            'map_preview_show_panel' => $map_preview_show_panel,
            'map_preview_show_panel_heading' => $map_preview_show_panel_heading,
            'map_preview_show_panel_address' => $map_preview_show_panel_address,
            'map_preview_panel_position' => $map_preview_panel_position,
            'map_preview_show_street_label' => $map_preview_show_street_label,
            'map_preview_street_label_prefix' => $map_preview_street_label_prefix,
            'map_preview_street_label_position' => $map_preview_street_label_position,
            'map_preview_show_attribution' => $map_preview_show_attribution,
            'map_preview_attribution_text' => $map_preview_attribution_text,
            'map_preview_attribution_position' => $map_preview_attribution_position,
            'map_preview_position_options' => $map_preview_position_options,
            'map_preview_label_position_options' => $map_preview_label_position_options,
            'map_label_style' => $map_label_style,
            'map_label_text_color' => $map_label_text_color,
            'map_preview_highlight_color' => $map_preview_highlight_color,
            'map_preview_stroke_width' => $map_preview_stroke_width,
            'street_highlight_mode' => $street_highlight_mode,
            'map_quick_profiles' => FEU_Einsatz_Map_Quick_Profiles::get(),
            'map_profile_categories' => $all_categories,
            'street_highlight_length_meters' => $street_highlight_length_meters,
            'street_highlight_radius_meters' => $street_highlight_radius_meters,
            'street_highlight_include_pedestrian' => $street_highlight_include_pedestrian,
            'map_preview_font_family' => $map_preview_font_family,
            'map_preview_font_options' => $map_preview_font_options,
            'single_live_map_show_station' => $single_live_map_show_station,
            'area_page_enabled' => $area_page_enabled,
            'area_show_calls' => $area_show_calls,
            'area_entries' => $area_entries,
            'area_station_name' => $area_station_name,
            'area_station_street' => $area_station_street,
            'area_station_postcode' => $area_station_postcode,
            'area_station_city' => $area_station_city,
            'area_station_logo_id' => $area_station_logo_id,
            'area_station_logo_url' => $area_station_logo_url,
            'area_station_logo_size' => $area_station_logo_size,
            'photo_watermark_text' => $photo_watermark_text,
            'map_preview_live_station_feature' => $map_preview_live_station_feature,
            'map_preview_live_center' => $map_preview_live_center,
            'map_preview_live_geometry' => $map_preview_live_sample_geometry,
            'map_preview_live_fallback_markup' => $map_preview_live_fallback_markup,
            'street_cache_entries' => $street_cache_entries,
            'street_registry_entries' => $street_registry_entries,
            'generated_map_rebuild_candidates' => $generated_map_rebuild_candidates,
            'generated_map_rebuild_from' => $generated_map_rebuild_from,
            'generated_map_rebuild_to' => $generated_map_rebuild_to,
        ], 'Einstellungen: Karten');

        echo FEU_Einsatz_Template_Helpers::render_guarded('templates/admin/settings/partials/tab-strassenregister.php', [
            'active_tab' => $active_tab,
            'db' => $this->db,
            'street_registry_entries' => $street_registry_entries,
            'street_suggestion_records' => $street_suggestion_records,
        ], 'Einstellungen: Straßenregister');

        echo FEU_Einsatz_Template_Helpers::render_guarded('templates/admin/settings/partials/tab-manifest.php', [
            'active_tab' => $active_tab,
            'manifest_path' => $manifest_path,
            'manifest_contents' => $manifest_contents,
            'manifest_display_contents' => $manifest_display_contents,
            'release_notes_path' => $release_notes_path,
            'release_notes_entries' => $release_notes_entries,
            'remote_manifest_url' => $remote_manifest_url,
            'remote_manifest_payload' => $remote_manifest_payload,
            'functions_reference_path' => $functions_reference_path,
            'update_guide_path' => $update_guide_path,
            'docs_directory' => $docs_directory,
            'templates_directory' => $templates_directory,
            'default_card_variant' => $default_card_variant,
            'card_variants' => $card_variants,
            'participant_fallback_function' => $participant_fallback_function,
        ], 'Einstellungen: Manifest');

        echo FEU_Einsatz_Template_Helpers::render_guarded('templates/admin/settings/partials/tab-shortcodes.php', [
            'active_tab' => $active_tab,
        ], 'Einstellungen: Shortcodes');

        echo FEU_Einsatz_Template_Helpers::render_guarded('templates/admin/settings/partials/tab-daten.php', [
            'active_tab' => $active_tab,
            'factory_reset_code' => $factory_reset_code,
            'selected_purge_sections' => $selected_purge_sections,
        ], 'Einstellungen: Daten löschen');
        ?>
        </div>

        </form>
        <form id="feu-einsatz-keyword-migrate-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" hidden>
            <input type="hidden" name="action" value="feu_einsatz_keywords_migrate" />
            <?php wp_nonce_field('feu_einsatz_keyword_migration', 'feu_einsatz_keyword_migration_nonce'); ?>
        </form>
        <form id="feu-einsatz-keyword-rollback-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" hidden>
            <input type="hidden" name="action" value="feu_einsatz_keywords_rollback" />
            <?php wp_nonce_field('feu_einsatz_keyword_migration', 'feu_einsatz_keyword_migration_nonce'); ?>
        </form>
    </div>
</div>

<?php
echo FEU_Einsatz_Template_Helpers::render('templates/admin/settings/partials/organization-modal.php');
?>

<script>
jQuery(document).ready(function($) {
    var allowedTabs = <?php echo wp_json_encode($visible_settings_tabs); ?>;
    var legacyTabAliases = {
        einzelbeitrag: 'allgemein',
        uebersicht: 'allgemein',
        sicherheit: 'allgemein'
    };
    var $settingsForm = $('#feu-einsatz-settings-form');
    var dirtyFieldKeys = {};
    var suppressBeforeUnload = false;
    var settingsFormSubmitting = false;
    var streetRegistryLoaded = $('#tab-strassenregister .feu-einsatz-street-registry-table tbody tr').length > 0;
    var streetRegistryLoading = false;
    var texts = {
        unsavedConfirm: <?php echo wp_json_encode(__('Es gibt ungespeicherte Änderungen in den Einstellungen. Wenn Sie jetzt fortfahren, gehen diese Änderungen verloren. Wirklich fortfahren?', 'feuer-einsatzberichte')); ?>,
        unsavedLeave: <?php echo wp_json_encode(__('Es gibt ungespeicherte Änderungen in den Einstellungen.', 'feuer-einsatzberichte')); ?>,
        functionPlaceholder: <?php echo wp_json_encode(__('Funktion eingeben', 'feuer-einsatzberichte')); ?>,
        remove: <?php echo wp_json_encode(__('Entfernen', 'feuer-einsatzberichte')); ?>,
        moveUp: <?php echo wp_json_encode(__('Nach oben verschieben', 'feuer-einsatzberichte')); ?>,
        moveDown: <?php echo wp_json_encode(__('Nach unten verschieben', 'feuer-einsatzberichte')); ?>,
        functionRequired: <?php echo wp_json_encode(__('Mindestens eine Funktion muss vorhanden sein.', 'feuer-einsatzberichte')); ?>,
        organizationNameRequired: <?php echo wp_json_encode(__('Bitte geben Sie einen Organisationsnamen ein.', 'feuer-einsatzberichte')); ?>,
        saveInProgress: <?php echo wp_json_encode(__('Wird gespeichert...', 'feuer-einsatzberichte')); ?>,
        archiveInProgress: <?php echo wp_json_encode(__('Status wird aktualisiert...', 'feuer-einsatzberichte')); ?>,
        archiveOrganization: <?php echo wp_json_encode(__('Archivieren', 'feuer-einsatzberichte')); ?>,
        activateOrganization: <?php echo wp_json_encode(__('Aktivieren', 'feuer-einsatzberichte')); ?>,
        addOrganization: <?php echo wp_json_encode(__('Hinzufügen', 'feuer-einsatzberichte')); ?>,
        editOrganization: <?php echo wp_json_encode(__('Änderungen speichern', 'feuer-einsatzberichte')); ?>,
        deleteInProgress: <?php echo wp_json_encode(__('Wird gelöscht...', 'feuer-einsatzberichte')); ?>,
        deleteOrganization: <?php echo wp_json_encode(__('Löschen', 'feuer-einsatzberichte')); ?>,
        saveError: <?php echo wp_json_encode(__('Fehler beim Speichern:', 'feuer-einsatzberichte')); ?>,
        archiveError: <?php echo wp_json_encode(__('Status konnte nicht aktualisiert werden:', 'feuer-einsatzberichte')); ?>,
        deleteError: <?php echo wp_json_encode(__('Fehler beim Löschen:', 'feuer-einsatzberichte')); ?>,
        connectionError: <?php echo wp_json_encode(__('Verbindungsfehler. Bitte versuchen Sie es erneut.', 'feuer-einsatzberichte')); ?>,
        archiveSuccess: <?php echo wp_json_encode(__('Organisation wurde archiviert.', 'feuer-einsatzberichte')); ?>,
        activateSuccess: <?php echo wp_json_encode(__('Organisation wurde aktiviert.', 'feuer-einsatzberichte')); ?>,
        archiveConfirm: <?php echo wp_json_encode(__('Organisation archivieren? Sie bleibt in bestehenden Einsatzberichten erhalten, kann aber nicht mehr neu ausgewählt werden.', 'feuer-einsatzberichte')); ?>,
        activateConfirm: <?php echo wp_json_encode(__('Organisation wieder aktivieren?', 'feuer-einsatzberichte')); ?>,
        addSuccess: <?php echo wp_json_encode(__('Organisation wurde hinzugefügt.', 'feuer-einsatzberichte')); ?>,
        updateSuccess: <?php echo wp_json_encode(__('Änderungen wurden gespeichert.', 'feuer-einsatzberichte')); ?>,
        deleteSuccess: <?php echo wp_json_encode(__('Organisation wurde gelöscht.', 'feuer-einsatzberichte')); ?>,
        deleteConfirm: <?php echo wp_json_encode(__('Sind Sie sicher, dass Sie diese Organisation löschen möchten?', 'feuer-einsatzberichte')); ?>,
        streetNameRequired: <?php echo wp_json_encode(__('Bitte zuerst eine Straße eingeben.', 'feuer-einsatzberichte')); ?>,
        streetDeleteConfirm: <?php echo wp_json_encode(__('Diesen Straßen-Eintrag wirklich entfernen?', 'feuer-einsatzberichte')); ?>,
        streetAdd: <?php echo wp_json_encode(__('Straße hinzufügen', 'feuer-einsatzberichte')); ?>,
        streetSave: <?php echo wp_json_encode(__('Straße speichern', 'feuer-einsatzberichte')); ?>,
        streetEditMode: <?php echo wp_json_encode(__('Straßen-Eintrag wird bearbeitet.', 'feuer-einsatzberichte')); ?>,
        streetSaved: <?php echo wp_json_encode(__('Straßen-Eintrag wurde gespeichert.', 'feuer-einsatzberichte')); ?>,
        streetDeleted: <?php echo wp_json_encode(__('Straßen-Eintrag wurde entfernt.', 'feuer-einsatzberichte')); ?>,
        streetInUse: <?php echo wp_json_encode(__('Diese Straße wird bereits in Einsatzberichten verwendet und kann nicht gelöscht werden.', 'feuer-einsatzberichte')); ?>,
        organizationOrderSaved: <?php echo wp_json_encode(__('Reihenfolge der Organisationen wurde gespeichert.', 'feuer-einsatzberichte')); ?>,
        factoryResetCodeRequired: <?php echo wp_json_encode(__('Bitte geben Sie den neu erzeugten 7-stelligen Sicherheitscode ein.', 'feuer-einsatzberichte')); ?>,
        purgeSelectionRequired: <?php echo wp_json_encode(__('Bitte wählen Sie mindestens einen Datenbereich aus.', 'feuer-einsatzberichte')); ?>,
        factoryResetConfirm: <?php echo wp_json_encode(__('Die ausgewählten Daten werden dauerhaft und ohne Wiederherstellungsmöglichkeit gelöscht. Wirklich fortfahren?', 'feuer-einsatzberichte')); ?>,
        restoreConfirm: <?php echo wp_json_encode(__('Die aktuelle Konfiguration durch den vorherigen Stand ersetzen?', 'feuer-einsatzberichte')); ?>,
        sectionVisible: <?php echo wp_json_encode(__('Sichtbar', 'feuer-einsatzberichte')); ?>,
        sectionHidden: <?php echo wp_json_encode(__('Ausgeblendet', 'feuer-einsatzberichte')); ?>
    };

    $('.feu-einsatz-delete-organization').each(function() {
        var $button = $(this);
        var isArchived = Number($button.data('archived') || 0) === 1;
        $button.text(isArchived ? texts.activateOrganization : texts.archiveOrganization);
    });

    function getFieldKey($field) {
        return $field.attr('name') || $field.attr('id') || '';
    }

    function markSettingsDirty(key) {
        dirtyFieldKeys[key || '__settings__'] = true;
    }

    function hasUnsavedSettingsChanges(ignoreKeys) {
        var ignored = {};
        var keys = Object.keys(dirtyFieldKeys);

        (ignoreKeys || []).forEach(function(key) {
            ignored[key] = true;
        });

        for (var i = 0; i < keys.length; i++) {
            if (!ignored[keys[i]]) {
                return true;
            }
        }

        return false;
    }

    function confirmPendingSettingsChanges(ignoreKeys) {
        if (!hasUnsavedSettingsChanges(ignoreKeys)) {
            return true;
        }

        return window.confirm(texts.unsavedConfirm);
    }

    function reloadCurrentTab(tab) {
        suppressBeforeUnload = true;
        window.location.hash = tab;
        location.reload();
    }

    function isValidTab(tab) {
        tab = legacyTabAliases[tab] || tab;
        return allowedTabs.indexOf(tab) !== -1;
    }

    function activateTab(tab, updateHash) {
        tab = legacyTabAliases[tab] || tab;
        var safeTab = isValidTab(tab) ? tab : 'allgemein';

        var tabs = $('.feu-admin-settings-nav .nav-tab');
        tabs.removeClass('nav-tab-active').removeAttr('aria-current');
        var selectedTab = tabs.filter('[data-tab="' + safeTab + '"]').addClass('nav-tab-active').attr('aria-current', 'page');
        $('[data-feu-settings-current]').text(selectedTab.text().trim());
        $('.feu-einsatz-tab-content')
            .hide()
            .addClass('feu-einsatz-tab-content-hidden');
        $('#tab-' + safeTab)
            .removeClass('feu-einsatz-tab-content-hidden')
            .show();
        $('#feu_einsatz_active_tab').val(safeTab);

        var sectionLinks = document.querySelector('[data-feu-settings-section-links]');
        var activePanel = document.getElementById('tab-' + safeTab);
        sectionLinks.replaceChildren();
        if (activePanel && ['allgemein', 'karten', 'sozial', 'manifest'].indexOf(safeTab) !== -1) {
            activePanel.querySelectorAll('.feu-admin-settings-surface-head h2, .feu-admin-settings-surface-head h3, .feu-admin-settings-fieldset-head h3').forEach(function(heading, index) {
                if (!heading.id) {
                    heading.id = 'feu-settings-' + safeTab + '-section-' + index;
                }
                var link = document.createElement('a');
                link.href = '#' + heading.id;
                link.textContent = heading.textContent.trim();
                link.addEventListener('click', function(event) {
                    event.preventDefault();
                    heading.scrollIntoView({ block: 'start' });
                    heading.tabIndex = -1;
                    heading.focus({ preventScroll: true });
                });
                sectionLinks.appendChild(link);
            });
        }
        sectionLinks.hidden = sectionLinks.childElementCount < 2;

        if (updateHash) {
            if (window.history && window.history.replaceState) {
                window.history.replaceState(null, '', window.location.pathname + window.location.search + '#' + safeTab);
            } else {
                window.location.hash = safeTab;
            }
        }

        document.dispatchEvent(new CustomEvent('feu:einsatz-settings-tab-activated', {
            detail: {
                tab: safeTab
            }
        }));

        if (safeTab === 'strassenregister') {
            loadStreetRegistryEntries();
        }
    }

    var settingsNavigation = document.querySelector('.feu-admin-settings-navigation');
    var compactSettings = window.matchMedia('(max-width: 782px)');
    function syncSettingsNavigation(event) {
        if (settingsNavigation) {
            settingsNavigation.open = !event.matches;
        }
    }
    syncSettingsNavigation(compactSettings);
    compactSettings.addEventListener('change', syncSettingsNavigation);

    $('.feu-admin-settings-nav .nav-tab').on('click', function(e) {
        var tab = $(this).data('tab');
        if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.which > 1) {
            return;
        }
        e.preventDefault();
        if ((tab === 'zugriff' || tab === 'manifest') && tab !== <?php echo wp_json_encode($active_tab); ?>) {
            window.location.assign(this.href);
            return;
        }
        activateTab(tab, true);
        if (settingsNavigation && compactSettings.matches) {
            settingsNavigation.open = false;
        }
    });

    var initialTab = window.location.hash ? window.location.hash.replace('#', '') : '';
    initialTab = legacyTabAliases[initialTab] || initialTab;

    if (!isValidTab(initialTab)) {
        initialTab = $('#feu_einsatz_active_tab').val() || <?php echo wp_json_encode($active_tab); ?>;
    }

    if ((initialTab === 'zugriff' || initialTab === 'manifest') && initialTab !== <?php echo wp_json_encode($active_tab); ?>) {
        window.location.replace(document.querySelector('.feu-admin-settings-nav [data-tab="' + initialTab + '"]').href);
        return;
    }

    activateTab(initialTab, false);

    $settingsForm.on('input change', 'input:not([type="hidden"]), textarea, select', function() {
        markSettingsDirty(getFieldKey($(this)));
    });

    var keywordSettings = document.getElementById('tab-kategorien');
    var keywordSearch = keywordSettings && keywordSettings.querySelector('[data-feu-settings-keyword-search]');
    if (keywordSearch) {
        var keywordRows = Array.from(keywordSettings.querySelectorAll('.feu-einsatz-categories-list label'));
        var keywordCount = keywordSettings.querySelector('[data-feu-keyword-selection-count]');
        function updateKeywordList() {
            var search = keywordSearch.value.trim().toLocaleLowerCase('de');
            var selected = 0;
            keywordRows.forEach(function(row) {
                row.hidden = !row.textContent.toLocaleLowerCase('de').includes(search);
                selected += row.querySelector('input:checked') ? 1 : 0;
            });
            keywordCount.textContent = <?php echo wp_json_encode(__('%d ausgewählt', 'feuer-einsatzberichte')); ?>.replace('%d', selected);
        }
        keywordSearch.addEventListener('input', updateKeywordList);
        $(keywordSettings).on('change', 'input[name="feu_einsatz_categories[]"]', updateKeywordList);
        updateKeywordList();
    }

    $settingsForm.on('change', '.feu-admin-settings-module-card input[type="checkbox"]', function() {
        var $card = $(this).closest('.feu-admin-settings-module-card');
        var isVisible = $(this).is(':checked');
        $card.toggleClass('is-disabled', !isVisible);
        $card.find('.feu-admin-settings-module-state').text(isVisible ? texts.sectionVisible : texts.sectionHidden);
    });

    function updatePurgeSummary() {
        var summary = document.querySelector('[data-feu-purge-summary]');
        if (!summary) {
            return;
        }
        summary.replaceChildren();
        $settingsForm.find('input[name="feu_einsatz_purge_sections[]"]:checked').each(function() {
            var option = this.closest('.feu-admin-purge-option');
            var item = document.createElement('li');
            var name = document.createElement('strong');
            name.textContent = option.querySelector('strong').textContent;
            var scope = document.createElement('p');
            scope.textContent = option.querySelector('small').textContent;
            item.append(name, scope);
            summary.appendChild(item);
        });
        document.querySelector('[data-feu-purge-empty]').hidden = summary.childElementCount > 0;
    }
    $settingsForm.on('change', 'input[name="feu_einsatz_purge_sections[]"]', updatePurgeSummary);
    updatePurgeSummary();

    $('[data-feu-select-all-purge]').on('click', function() {
        $settingsForm.find('input[name="feu_einsatz_purge_sections[]"]').prop('checked', true).trigger('change');
    });

    $settingsForm.on('submit', function(event) {
        var submitter = event.originalEvent && event.originalEvent.submitter
            ? event.originalEvent.submitter
            : document.activeElement;
        var actionName = submitter && submitter.name ? submitter.name : '';

        if (actionName === 'feu_einsatz_factory_reset') {
            var resetCode = String($('#feu_einsatz_factory_reset_code').val() || '').trim();
            var $selectedSections = $settingsForm.find('input[name="feu_einsatz_purge_sections[]"]:checked');
            if ($selectedSections.length < 1) {
                event.preventDefault();
                window.alert(texts.purgeSelectionRequired);
                return;
            }
            if (!/^\d{7}$/.test(resetCode)) {
                event.preventDefault();
                window.alert(texts.factoryResetCodeRequired);
                $('#feu_einsatz_factory_reset_code').trigger('focus');
                return;
            }
            var selectedLabels = $selectedSections.map(function() {
                return $(this).closest('.feu-admin-purge-option').find('strong').first().text().trim();
            }).get();
            if (!window.confirm(texts.factoryResetConfirm + '\n\n' + selectedLabels.join(', '))) {
                event.preventDefault();
                return;
            }
        }

        if (actionName === 'feu_einsatz_restore_latest_settings' && !window.confirm(texts.restoreConfirm)) {
            event.preventDefault();
            return;
        }

        settingsFormSubmitting = true;
        suppressBeforeUnload = true;
        dirtyFieldKeys = {};
        $(this).removeClass('is-saved').addClass('is-saving');
    });

    $('.feu-admin-page .notice').each(function() {
        $(this).addClass('feu-admin-notice-enter');
    });

    $(window).on('beforeunload', function() {
        if (!suppressBeforeUnload && !settingsFormSubmitting && hasUnsavedSettingsChanges()) {
            return texts.unsavedLeave;
        }

        return undefined;
    });

    function buildFunctionActionButtons() {
        return '<div class="feu-einsatz-function-actions">' +
            '<button type="button" class="button feu-einsatz-move-function-up" aria-label="' + texts.moveUp + '">' +
            '<span class="feu-einsatz-button-icon" aria-hidden="true">↑</span>' +
            '</button>' +
            '<button type="button" class="button feu-einsatz-move-function-down" aria-label="' + texts.moveDown + '">' +
            '<span class="feu-einsatz-button-icon" aria-hidden="true">↓</span>' +
            '</button>' +
            '<button type="button" class="button feu-einsatz-remove-function" aria-label="' + texts.remove + '" title="' + texts.remove + '">' +
            '<span class="feu-einsatz-button-icon" aria-hidden="true">×</span>' +
            '</button>' +
            '</div>';
    }

    function resetStreetRegistryForm() {
        $('#feu-einsatz-street-registry-id').val('0');
        $('#feu-einsatz-street-registry-street').val('');
        $('#feu-einsatz-street-registry-postcode').val('');
        $('#feu-einsatz-street-registry-city').val('');
        $('#feu-einsatz-street-registry-districts').val('');
        $('#feu-einsatz-add-street-registry-entry').text(texts.streetAdd);
        delete dirtyFieldKeys['feu-einsatz-street-registry-street'];
        delete dirtyFieldKeys['feu-einsatz-street-registry-postcode'];
        delete dirtyFieldKeys['feu-einsatz-street-registry-city'];
        delete dirtyFieldKeys['feu-einsatz-street-registry-districts'];
    }

    function escapeHtml(value) {
        return String(value || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function getStreetRegistrySearchValue(entry) {
        return [entry.street, entry.postcode, entry.city, entry.districts]
            .map(function(value) {
                return String(value || '').trim().toLowerCase();
            })
            .filter(Boolean)
            .join(' ');
    }

    function getStreetRegistryMeta(entry) {
        return [entry.postcode, entry.city, Array.isArray(entry.districts) ? entry.districts.join(', ') : entry.districts]
            .map(function(value) {
                return String(value || '').trim();
            })
            .filter(Boolean)
            .join(' / ');
    }

    function ensureManualStreetRegistryTable() {
        var $table = $('#tab-strassenregister .feu-einsatz-street-registry-table:not(.feu-einsatz-street-registry-table--known)').first();
        var tableHtml;

        if ($table.length) {
            return $table;
        }

        tableHtml = '' +
            '<table class="wp-list-table widefat striped feu-einsatz-street-registry-table">' +
                '<thead><tr>' +
                    '<th>Straße / PLZ / Ort</th>' +
                    '<th>Einsätze</th>' +
                    '<th>Aktion</th>' +
                '</tr></thead>' +
                '<tbody></tbody>' +
            '</table>';

        $('.feu-einsatz-street-registry-empty').first().replaceWith(tableHtml);
        return $('#tab-strassenregister .feu-einsatz-street-registry-table:not(.feu-einsatz-street-registry-table--known)').first();
    }

    function ensureKnownStreetRegistryTable() {
        var $table = $('#tab-strassenregister .feu-einsatz-street-registry-table--known').first();
        var tableHtml;

        if ($table.length) {
            return $table;
        }

        tableHtml = '' +
            '<table class="wp-list-table widefat striped feu-einsatz-street-registry-table feu-einsatz-street-registry-table--known">' +
                '<thead><tr>' +
                    '<th>Straße / PLZ / Ort</th>' +
                    '<th>Verwendung</th>' +
                    '<th>Aktion</th>' +
                '</tr></thead>' +
                '<tbody></tbody>' +
            '</table>';

        $('#tab-strassenregister .feu-einsatz-street-registry-section-head--secondary').next('.feu-einsatz-street-registry-empty').replaceWith(tableHtml);
        return $('#tab-strassenregister .feu-einsatz-street-registry-table--known').first();
    }

    function buildStreetRegistryRow(entry) {
        var id = Number(entry && entry.id ? entry.id : 0);
        var street = String(entry && entry.street ? entry.street : '');
        var postcode = String(entry && entry.postcode ? entry.postcode : '');
        var city = String(entry && entry.city ? entry.city : '');
        var districts = Array.isArray(entry && entry.districts) ? entry.districts : String(entry && entry.districts ? entry.districts : '').split(',').filter(Boolean);
        var usageCount = Number(entry && entry.usage_count ? entry.usage_count : 0);
        var reportUrl = String(entry && entry.report_url ? entry.report_url : '#');
        var canDelete = !entry || entry.can_delete !== false;
        var meta = getStreetRegistryMeta({ postcode: postcode, city: city, districts: districts });

        return '' +
            '<tr data-street-registry-id="' + id + '" data-search="' + escapeHtml(getStreetRegistrySearchValue({ street: street, postcode: postcode, city: city, districts: districts })) + '">' +
                '<td>' +
                    '<strong>' + escapeHtml(street) + '</strong>' +
                    '<span class="feu-einsatz-street-registry-row-meta">' + escapeHtml(meta) + '</span>' +
                '</td>' +
                '<td>' + Math.max(0, usageCount) + '</td>' +
                '<td class="feu-einsatz-table-actions">' +
                    '<button type="button" class="button button-small feu-einsatz-edit-street-registry-entry" data-id="' + id + '" data-street="' + escapeHtml(street) + '" data-postcode="' + escapeHtml(postcode) + '" data-city="' + escapeHtml(city) + '" data-districts="' + escapeHtml(districts.join(', ')) + '">' +
                        'Bearbeiten' +
                    '</button>' +
                    '<a class="button button-small" href="' + escapeHtml(reportUrl) + '">Einsätze ansehen</a>' +
                    '<button type="button" class="button button-small feu-einsatz-delete-street-registry-entry" data-id="' + id + '"' + (canDelete ? '' : ' disabled="disabled"') + '>' +
                        escapeHtml(canDelete ? texts.remove : 'In Benutzung') +
                    '</button>' +
                '</td>' +
            '</tr>';
    }

    function buildKnownStreetRegistryRow(entry) {
        var street = String(entry && entry.street ? entry.street : '');
        var postcode = String(entry && entry.plz ? entry.plz : (entry && entry.postcode ? entry.postcode : ''));
        var city = String(entry && entry.city ? entry.city : '');
        var usageCount = Number(entry && entry.usage_count ? entry.usage_count : 0);
        var reportUrl = String(entry && entry.report_url ? entry.report_url : '');
        var meta = getStreetRegistryMeta({ postcode: postcode, city: city });

        if (!reportUrl) {
            reportUrl = 'admin.php?page=feu-einsatz-berichte'
                + '&feu_einsatz_street=' + encodeURIComponent(street)
                + (postcode ? '&feu_einsatz_postcode=' + encodeURIComponent(postcode) : '')
                + (city ? '&feu_einsatz_city=' + encodeURIComponent(city) : '');
        }

        return '' +
            '<tr data-search="' + escapeHtml(getStreetRegistrySearchValue({ street: street, postcode: postcode, city: city })) + '">' +
                '<td>' +
                    '<strong>' + escapeHtml(street) + '</strong>' +
                    '<span class="feu-einsatz-street-registry-row-meta">' + escapeHtml(meta) + '</span>' +
                '</td>' +
                '<td>' + Math.max(0, usageCount) + '</td>' +
                '<td class="feu-einsatz-table-actions">' +
                    '<a class="button button-small" href="' + escapeHtml(reportUrl) + '">Einsätze ansehen</a>' +
                '</td>' +
            '</tr>';
    }

    function renderStreetRegistryTables(registryEntries, knownEntries) {
        var $manualTable = ensureManualStreetRegistryTable();
        var $knownTable = ensureKnownStreetRegistryTable();
        registryEntries = Array.isArray(registryEntries) ? registryEntries : [];
        knownEntries = Array.isArray(knownEntries) ? knownEntries : [];

        if (registryEntries.length) {
            $manualTable.find('tbody').html(registryEntries.map(buildStreetRegistryRow).join(''));
        } else {
            $manualTable.replaceWith('<p class="description feu-einsatz-street-registry-empty">Noch keine manuell gepflegten Straßen vorhanden.</p>');
        }

        if (knownEntries.length) {
            $knownTable.find('tbody').html(knownEntries.map(buildKnownStreetRegistryRow).join(''));
        } else {
            $knownTable.replaceWith('<p class="description feu-einsatz-street-registry-empty">Aktuell sind noch keine bekannten Straßen verfügbar.</p>');
        }

        $('#feu-einsatz-street-registry-count').text(String(registryEntries.length));
        $('#feu-einsatz-known-street-count').text(String(knownEntries.length));
        applyStreetRegistrySearch();
    }

    function loadStreetRegistryEntries(force) {
        if ((streetRegistryLoaded && !force) || streetRegistryLoading || !$('#tab-strassenregister').length) {
            return;
        }

        streetRegistryLoading = true;
        $('#tab-strassenregister .feu-einsatz-street-registry-empty').first().text('Straßenregister wird geladen...');

        $.post(feu_einsatz_ajax.ajax_url, {
            action: 'feu_einsatz_get_street_registry',
            nonce: feu_einsatz_ajax.nonce,
            limit: 1000
        }).done(function(response) {
            if (response && response.success && response.data) {
                renderStreetRegistryTables(response.data.registry_entries || [], response.data.known_entries || []);
                streetRegistryLoaded = true;
                return;
            }

            showNotice('error', texts.connectionError);
        }).fail(function() {
            showNotice('error', texts.connectionError);
        }).always(function() {
            streetRegistryLoading = false;
        });
    }

    function upsertStreetRegistryRow(entry) {
        var id = Number(entry && entry.id ? entry.id : 0);
        var $table = ensureManualStreetRegistryTable();
        var $existing = $table.find('tbody tr[data-street-registry-id="' + id + '"]');
        var rowHtml = buildStreetRegistryRow(entry);

        if ($existing.length) {
            $existing.replaceWith(rowHtml);
        } else {
            $table.find('tbody').prepend(rowHtml);
        }

        applyStreetRegistrySearch();
    }

    function removeStreetRegistryRow(id) {
        var $table = $('#tab-strassenregister .feu-einsatz-street-registry-table:not(.feu-einsatz-street-registry-table--known)').first();

        $table.find('tbody tr[data-street-registry-id="' + Number(id) + '"]').remove();

        if (!$table.find('tbody tr').length) {
            $table.replaceWith('<p class="description feu-einsatz-street-registry-empty">Noch keine manuell gepflegten Straßen vorhanden.</p>');
        }

        applyStreetRegistrySearch();
    }

    function openStreetRegistryModal(entry) {
        $('#feu-einsatz-edit-street-registry-id').val(String(entry.id || 0));
        $('#feu-einsatz-edit-street-registry-street').val(String(entry.street || ''));
        $('#feu-einsatz-edit-street-registry-postcode').val(String(entry.postcode || ''));
        $('#feu-einsatz-edit-street-registry-city').val(String(entry.city || ''));
        $('#feu-einsatz-edit-street-registry-districts').val(Array.isArray(entry.districts) ? entry.districts.join(', ') : String(entry.districts || ''));
        $('#feu-einsatz-edit-street-registry-modal').fadeIn(160);
        window.setTimeout(function() {
            $('#feu-einsatz-edit-street-registry-street').trigger('focus');
        }, 180);
    }

    function closeStreetRegistryModal() {
        $('#feu-einsatz-edit-street-registry-modal').fadeOut(160);
    }

    function applyStreetRegistrySearch() {
        var query = String($('#feu-einsatz-street-registry-search').val() || '').trim().toLowerCase();

        $('.feu-einsatz-street-registry-table tbody tr').each(function() {
            var haystack = String($(this).data('search') || '');
            $(this).toggle(!query || haystack.indexOf(query) !== -1);
        });
    }

    function collectOrganizationOrder() {
        var ids = [];
        $('.feu-einsatz-organizations-table [data-organization-id]').each(function() {
            ids.push(Number($(this).data('organizationId') || 0));
        });
        return ids.filter(function(id) {
            return id > 0;
        });
    }

    function syncOrganizationMoveButtons() {
        var $rows = $('.feu-einsatz-organizations-table [data-organization-id]');
        $rows.each(function(index) {
            $(this).find('.feu-einsatz-move-organization-up').prop('disabled', index === 0);
            $(this).find('.feu-einsatz-move-organization-down').prop('disabled', index === ($rows.length - 1));
        });
    }

    function saveOrganizationOrder() {
        var organizationIds = collectOrganizationOrder();

        if (!organizationIds.length) {
            return;
        }

        $.post(feu_einsatz_ajax.ajax_url, {
            action: 'feu_einsatz_sort_organizations',
            nonce: feu_einsatz_ajax.nonce,
            organization_ids: organizationIds
        }).done(function(response) {
            if (response && response.success) {
                showNotice('success', texts.organizationOrderSaved);
                return;
            }
            showNotice('error', texts.saveError);
        }).fail(function() {
            showNotice('error', texts.connectionError);
        });
    }

    function syncFunctionMoveButtons() {
        var $items = $('#feu-einsatz-functions-list .feu-einsatz-function-item');

        $items.each(function(index) {
            $(this).find('.feu-einsatz-move-function-up').prop('disabled', index === 0);
            $(this).find('.feu-einsatz-move-function-down').prop('disabled', index === ($items.length - 1));
        });
    }

    $('#feu-einsatz-add-function').on('click', function() {
        var template = '<div class="feu-einsatz-function-item">' +
            '<input type="text" name="feu_einsatz_functions[]" value="" class="regular-text" aria-label="' + texts.functionPlaceholder + '" placeholder="' + texts.functionPlaceholder + '" /> ' +
            buildFunctionActionButtons() +
            '</div>';

        $('#feu-einsatz-functions-list').append(template);
        markSettingsDirty('__functions_structure__');
        syncFunctionMoveButtons();
    });

    $(document).on('click', '.feu-einsatz-remove-function', function() {
        if ($('#feu-einsatz-functions-list .feu-einsatz-function-item').length > 1) {
            $(this).closest('.feu-einsatz-function-item').fadeOut(300, function() {
                $(this).remove();
                syncFunctionMoveButtons();
            });
            markSettingsDirty('__functions_structure__');
        } else {
            alert(texts.functionRequired);
        }
    });

    $(document).on('click', '.feu-einsatz-move-function-up', function() {
        var $item = $(this).closest('.feu-einsatz-function-item');
        var $previous = $item.prev('.feu-einsatz-function-item');

        if (!$previous.length) {
            return;
        }

        $item.insertBefore($previous);
        markSettingsDirty('__functions_structure__');
        syncFunctionMoveButtons();
    });

    $(document).on('click', '.feu-einsatz-move-function-down', function() {
        var $item = $(this).closest('.feu-einsatz-function-item');
        var $next = $item.next('.feu-einsatz-function-item');

        if (!$next.length) {
            return;
        }

        $item.insertAfter($next);
        markSettingsDirty('__functions_structure__');
        syncFunctionMoveButtons();
    });

    $('#feu-einsatz-add-street-registry-entry').on('click', function() {
        var id = 0;
        var street = $('#feu-einsatz-street-registry-street').val().trim();
        var postcode = $('#feu-einsatz-street-registry-postcode').val().trim();
        var city = $('#feu-einsatz-street-registry-city').val().trim();
        var districts = $('#feu-einsatz-street-registry-districts').val().trim();
        var $button = $(this);

        if (!street) {
            alert(texts.streetNameRequired);
            return;
        }

        $button.prop('disabled', true).text(texts.saveInProgress);

        $.post(feu_einsatz_ajax.ajax_url, {
            action: 'feu_einsatz_save_street_registry_entry',
            nonce: feu_einsatz_ajax.nonce,
            id: id,
            street: street,
            postcode: postcode,
            city: city,
            districts: districts
        }).done(function(response) {
            if (response && response.success) {
                showNotice('success', texts.streetSaved);
                if (response.data && response.data.entry) {
                    upsertStreetRegistryRow(response.data.entry);
                    loadStreetRegistryEntries(true);
                }
                resetStreetRegistryForm();
                return;
            }

            alert(texts.saveError + ' ' + ((response && response.data && response.data.message) ? response.data.message : ''));
            $button.prop('disabled', false).text(texts.streetAdd);
        }).fail(function(xhr) {
            var message = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message
                ? xhr.responseJSON.data.message
                : texts.connectionError;
            alert(message);
        }).always(function() {
            $button.prop('disabled', false).text(texts.streetAdd);
        });
    });

    $(document).on('click', '.feu-einsatz-edit-street-registry-entry', function() {
        openStreetRegistryModal({
            id: Number($(this).data('id') || 0),
            street: String($(this).data('street') || ''),
            postcode: String($(this).data('postcode') || ''),
            city: String($(this).data('city') || ''),
            districts: String($(this).data('districts') || '')
        });
    });

    $('#feu-einsatz-save-street-registry-modal').on('click', function() {
        var id = Number($('#feu-einsatz-edit-street-registry-id').val() || 0);
        var street = $('#feu-einsatz-edit-street-registry-street').val().trim();
        var postcode = $('#feu-einsatz-edit-street-registry-postcode').val().trim();
        var city = $('#feu-einsatz-edit-street-registry-city').val().trim();
        var districts = $('#feu-einsatz-edit-street-registry-districts').val().trim();
        var $button = $('#feu-einsatz-save-street-registry-modal');

        if (!id || !street) {
            alert(texts.streetNameRequired);
            return;
        }

        $button.prop('disabled', true).text(texts.saveInProgress);

        $.post(feu_einsatz_ajax.ajax_url, {
            action: 'feu_einsatz_save_street_registry_entry',
            nonce: feu_einsatz_ajax.nonce,
            id: id,
            street: street,
            postcode: postcode,
            city: city,
            districts: districts
        }).done(function(response) {
            if (response && response.success && response.data && response.data.entry) {
                upsertStreetRegistryRow(response.data.entry);
                loadStreetRegistryEntries(true);
                showNotice('success', texts.streetSaved);
                closeStreetRegistryModal();
                return;
            }

            alert(texts.saveError + ' ' + ((response && response.data && response.data.message) ? response.data.message : ''));
        }).fail(function(xhr) {
            var message = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message
                ? xhr.responseJSON.data.message
                : texts.connectionError;
            alert(message);
        }).always(function() {
            $button.prop('disabled', false).text(texts.streetSave);
        });
    });

    $('.feu-einsatz-street-registry-modal-close').on('click', function() {
        closeStreetRegistryModal();
    });

    $(document).on('click', '.feu-einsatz-delete-street-registry-entry', function() {
        var id = Number($(this).data('id') || 0);

        if (!id || !confirm(texts.streetDeleteConfirm)) {
            return;
        }

        $.post(feu_einsatz_ajax.ajax_url, {
            action: 'feu_einsatz_delete_street_registry_entry',
            nonce: feu_einsatz_ajax.nonce,
            id: id
        }).done(function(response) {
            if (response && response.success) {
                showNotice('success', texts.streetDeleted);
                removeStreetRegistryRow(id);
                loadStreetRegistryEntries(true);
                return;
            }

            alert(texts.deleteError + ' ' + ((response && response.data && response.data.message) ? response.data.message : ''));
        }).fail(function(xhr) {
            var message = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message
                ? xhr.responseJSON.data.message
                : texts.connectionError;
            alert(message);
        });
    });

    $('#feu-einsatz-street-registry-search').on('input', applyStreetRegistrySearch);

    $('#feu-einsatz-refresh-update-check').on('click', function() {
        var $form = $('<form method="post"></form>');
        var targetUrl = window.location.href.split('#')[0];

        if (!confirmPendingSettingsChanges()) {
            return;
        }

        suppressBeforeUnload = true;
        $form.attr('action', targetUrl);
        $form.append($('<input type="hidden" name="feu_einsatz_settings_nonce" />').val($('#feu_einsatz_settings_nonce').val() || ''));
        $form.append($('<input type="hidden" name="feu_einsatz_active_tab" />').val($('#feu_einsatz_active_tab').val() || 'manifest'));
        $form.append($('<input type="hidden" name="feu_einsatz_refresh_update_check" />').val('1'));
        $('body').append($form);
        $form.trigger('submit');
    });

    $('#feu-einsatz-add-organization').on('click', function() {
        var name = $('#feu-einsatz-new-organization').val().trim();
        var postLink = $('#feu-einsatz-new-organization-link').val().trim();
        var color = $('#feu-einsatz-new-organization-color').val() || '#0a4b78';
        var $button = $(this);

        if (!name) {
            alert(texts.organizationNameRequired);
            return;
        }

        if (!confirmPendingSettingsChanges(['feu-einsatz-new-organization', 'feu-einsatz-new-organization-link', 'feu-einsatz-new-organization-color'])) {
            return;
        }

        $button.prop('disabled', true).text(texts.saveInProgress);

        $.ajax({
            url: feu_einsatz_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'feu_einsatz_save_organization',
                nonce: feu_einsatz_ajax.nonce,
                name: name,
                color: color,
                post_link: postLink
            },
            success: function(response) {
                if (response.success) {
                    showNotice('success', texts.addSuccess);
                    $('#feu-einsatz-new-organization').val('');
                    $('#feu-einsatz-new-organization-link').val('');
                    $('#feu-einsatz-new-organization-color').val('#0a4b78');
                    setTimeout(function() {
                        reloadCurrentTab('organisationen');
                    }, 1000);
                } else {
                    alert(texts.saveError + ' ' + response.data.message);
                    $button.prop('disabled', false).text(texts.addOrganization);
                }
            },
            error: function() {
                alert(texts.connectionError);
                $button.prop('disabled', false).text(texts.addOrganization);
            }
        });
    });

    $('.feu-einsatz-edit-organization').on('click', function(e) {
        e.preventDefault();
        var id = $(this).data('id');
        var name = $(this).data('name');
        var color = $(this).data('color') || '#0a4b78';
        var postLink = $(this).data('postLink') || '';

        $('#edit_org_id').val(id);
        $('#edit_org_name').val(name);
        $('#edit_org_color').val(color);
        $('#edit_org_post_link').val(postLink);

        $('#feu-einsatz-edit-organization-modal').fadeIn(300);
    });

    $('#feu-einsatz-edit-organization-form').on('submit', function(e) {
        e.preventDefault();

        var id = $('#edit_org_id').val();
        var name = $('#edit_org_name').val().trim();
        var color = $('#edit_org_color').val() || '#0a4b78';
        var postLink = $('#edit_org_post_link').val().trim();
        var $button = $(this).find('button[type="submit"]');

        if (!name) {
            alert(texts.organizationNameRequired);
            return;
        }

        if (!confirmPendingSettingsChanges()) {
            return;
        }

        $button.prop('disabled', true).text(texts.saveInProgress);

        $.ajax({
            url: feu_einsatz_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'feu_einsatz_save_organization',
                nonce: feu_einsatz_ajax.nonce,
                id: id,
                name: name,
                color: color,
                post_link: postLink
            },
            success: function(response) {
                if (response.success) {
                    showNotice('success', texts.updateSuccess);
                    $('#feu-einsatz-edit-organization-modal').fadeOut(300);
                    setTimeout(function() {
                        reloadCurrentTab('organisationen');
                    }, 1000);
                } else {
                    alert(texts.saveError + ' ' + response.data.message);
                    $button.prop('disabled', false).text(texts.editOrganization);
                }
            },
            error: function() {
                alert(texts.connectionError);
                $button.prop('disabled', false).text(texts.editOrganization);
            }
        });
    });

    $('.feu-einsatz-delete-organization').on('click', function(e) {
        e.preventDefault();
        var $button = $(this);
        var id = Number($button.data('id') || 0);
        var currentlyArchived = Number($button.data('archived') || 0) === 1;
        var nextArchived = currentlyArchived ? 0 : 1;
        var question = currentlyArchived ? texts.activateConfirm : texts.archiveConfirm;

        if (!id || !confirm(question)) {
            return;
        }

        if (!confirmPendingSettingsChanges()) {
            return;
        }

        $button.prop('disabled', true).text(texts.archiveInProgress);

        $.ajax({
            url: feu_einsatz_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'feu_einsatz_toggle_organization_archive',
                nonce: feu_einsatz_ajax.nonce,
                id: id,
                archived: nextArchived
            },
            success: function(response) {
                if (response.success) {
                    showNotice('success', nextArchived ? texts.archiveSuccess : texts.activateSuccess);
                    setTimeout(function() {
                        reloadCurrentTab('organisationen');
                    }, 1000);
                } else {
                    alert(texts.archiveError + ' ' + response.data.message);
                    $button.prop('disabled', false).text(currentlyArchived ? texts.activateOrganization : texts.archiveOrganization);
                }
            },
            error: function() {
                alert(texts.connectionError);
                $button.prop('disabled', false).text(currentlyArchived ? texts.activateOrganization : texts.archiveOrganization);
            }
        });
    });

    $(document).on('click', '.feu-einsatz-move-organization-up', function() {
        var $row = $(this).closest('[data-organization-id]');
        var $previous = $row.prev('[data-organization-id]');

        if (!$previous.length) {
            return;
        }

        $row.insertBefore($previous);
        syncOrganizationMoveButtons();
        saveOrganizationOrder();
    });

    $(document).on('click', '.feu-einsatz-move-organization-down', function() {
        var $row = $(this).closest('[data-organization-id]');
        var $next = $row.next('[data-organization-id]');

        if (!$next.length) {
            return;
        }

        $row.insertAfter($next);
        syncOrganizationMoveButtons();
        saveOrganizationOrder();
    });

    $('.feu-einsatz-select-all').on('click', function() {
        $('.feu-einsatz-categories-list input[type="checkbox"]').prop('checked', true);
        markSettingsDirty('__categories_bulk__');
    });

    $('.feu-einsatz-deselect-all').on('click', function() {
        $('.feu-einsatz-categories-list input[type="checkbox"]').prop('checked', false);
        markSettingsDirty('__categories_bulk__');
    });

    $('.feu-einsatz-modal-close').on('click', function() {
        $('#feu-einsatz-edit-organization-modal').fadeOut(300);
    });

    $(window).on('click', function(e) {
        if ($(e.target).is('#feu-einsatz-edit-organization-modal')) {
            $('#feu-einsatz-edit-organization-modal').fadeOut(300);
        }

        if ($(e.target).is('#feu-einsatz-edit-street-registry-modal')) {
            closeStreetRegistryModal();
        }
    });

    $(document).on('keyup', function(e) {
        if (e.key === 'Escape') {
            $('#feu-einsatz-edit-organization-modal').fadeOut(300);
            closeStreetRegistryModal();
        }
    });

    syncFunctionMoveButtons();
    syncOrganizationMoveButtons();
    resetStreetRegistryForm();

    function showNotice(type, message) {
        var noticeClass = type === 'success' ? 'notice-success' : 'notice-error';
        var notice = $('<div class="notice ' + noticeClass + ' is-dismissible"><p></p></div>');

        notice.find('p').text(message || '');

        $('.wrap h1').after(notice);

        setTimeout(function() {
            notice.fadeOut(300, function() {
                $(this).remove();
            });
        }, 3000);

        notice.find('.notice-dismiss').on('click', function() {
            notice.remove();
        });
    }
});
</script>
