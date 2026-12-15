<?php
if (!defined('ABSPATH')) {
    exit;
}

class FEU_Einsatz_Installer {

    const SCHEMA_VERSION = '2026-11-01-1';

    public static function get_default_functions() {
        return [
            'Maschinist',
            'Gruppenführer',
            'ATF',
            'ATM',
            'Melder',
            'WTF',
            'WTM',
            'STF',
            'STM',
            'Mannschaft',
        ];
    }

    public static function get_default_participant_function() {
        return self::resolve_default_participant_function(
            get_option('feu_einsatz_default_participant_function', self::get_builtin_default_participant_function()),
            get_option('feu_einsatz_functions', self::get_default_functions())
        );
    }

    public static function get_builtin_default_participant_function() {
        return 'Mannschaft';
    }

    public static function resolve_default_participant_function($selected, $functions = null) {
        $functions = self::normalize_default_value_list(
            null === $functions ? get_option('feu_einsatz_functions', self::get_default_functions()) : $functions
        );
        $selected = sanitize_text_field((string) $selected);

        if ('' !== $selected && in_array($selected, $functions, true)) {
            return $selected;
        }

        $fallback = self::get_builtin_default_participant_function();

        if (in_array($fallback, $functions, true)) {
            return $fallback;
        }

        if (!empty($functions)) {
            return (string) reset($functions);
        }

        return $fallback;
    }

    public static function resolve_assignment_function($selected, $participant_defaults = [], $functions = null) {
        $functions = self::normalize_default_value_list(
            null === $functions ? get_option('feu_einsatz_functions', self::get_default_functions()) : $functions
        );
        $selected = sanitize_text_field((string) $selected);

        if ('Keine Funktion' === $selected) {
            return $selected;
        }

        if ('' !== $selected && in_array($selected, $functions, true)) {
            return $selected;
        }

        $participant_defaults = self::normalize_default_value_list($participant_defaults);

        foreach ($participant_defaults as $participant_default) {
            if (in_array($participant_default, $functions, true)) {
                return $participant_default;
            }
        }

        return self::resolve_default_participant_function(self::get_default_participant_function(), $functions);
    }

    public static function get_legacy_default_functions() {
        return [
            'Maschinist',
            'Gruppenführer',
            'PA TF Träger 1',
            'PA Träger 2',
            'Melder',
            'Wasser 1',
            'Wasser 2',
            'Schlauch 1',
            'Schlauch 2',
        ];
    }

    public static function get_default_organizations() {
        return [
            'Berufsfeuerwehr' => '#b91c1c',
            'Drehleiter' => '#ea580c',
            'Notarzt' => '#dc2626',
            'Polizei' => '#1d4ed8',
            'RTW' => '#0f766e',
            'THW' => '#d97706',
        ];
    }

    public static function get_default_categories() {
        return [
            'ALARM' => 'Alarm Meldung',
            'DRZF' => 'Droht zu fallen (z.B. Baum)',
            'FEU' => 'Feuer',
            'FEU2-5' => 'Alarmstufenerhöhungen FEUER (2-5 HLZ + Sonderkomponenten)',
            'FEUAUS' => 'Feuer bereits gelöscht / Überprüfung',
            'FEUBAB' => 'Feuer auf der Autobahn',
            'FEUBMA' => 'Feuermeldung durch Brandmeldeanlage',
            'FEUFLUG' => 'Feuer an/im Flugzeug',
            'FEUK' => 'Kleinalarm (Nur 1 HLF oder 1 FF, z.B. Müllcontainer, Pkw)',
            'FEUMANV' => 'Feuer mit einem Massenanfall von Verletzten (Großschadenlage) (ab fünf Verletzten)',
            'FEUTU' => 'Feuer im Tunnel',
            'FEUWA' => 'Feuer auf dem Wasser',
            'FEUX' => 'Mit Gefahrstoffen',
            'FEUY' => 'Menschenleben in Gefahr',
            'FEUZUG' => 'Feuer am/im Zug',
            'KMF' => 'Kampfmittelfund',
            'NIL' => 'Nicht in Liste erfasste Schadenslage',
            'NOTFAF' => 'Notfall',
            'PSCHL' => 'Person eingeschlossen (z.B. im Aufzug)',
            'TH' => 'Hilfeleistungseinsatz',
            'TH2-5' => 'Alarmstufenerhöhungen HILFE (2-5 HLZ + Sonderkomponenten)',
            'THBAB' => 'Hilfeleistung auf der Autobahn',
            'THFLUG' => 'Hilfeleistung an/im Flugzeug (u.a. Notlandung)',
            'THK' => 'Kleinalarm (z.B. Liegenbleiber, Verkehrshindernisse)',
            'THMANV' => 'Technische Hilfeleistung mit einem Massenanfall von Verletzten (ab fünf Verletzten)',
            'THTU' => 'Hilfeleistung im Tunnel',
            'THV' => 'Technische Hilfeleistung Einsturz / Verschüttung',
            'THWA' => 'Hilfeleistung auf dem Wasser',
            'THX' => 'Mit Gefahrstoffen',
            'THY' => 'Menschenleben in Gefahr (z.B. Verkehrsunfall)',
            'THYHOE' => 'Technische Hilfeleistung mit Menschenleben in Gefahr in großer Höhe',
            'THZUG' => 'Hilfeleistung am/im Zug',
            'TIER' => 'Tier in Notlage',
            'TV' => 'Tür verschlossen (wenn Notfall vermutet wird: TVNOT)',
            'WASSER' => 'Wasserschaden',
        ];
    }

    public static function install_default_categories(?array $selected_slugs = null) {
        $defaults = self::get_default_categories();
        if (null !== $selected_slugs) {
            $selected_slugs = array_values(array_unique(array_map('sanitize_title', $selected_slugs)));
            $defaults = array_filter($defaults, static function ($slug) use ($selected_slugs) {
                return in_array(sanitize_title($slug), $selected_slugs, true);
            }, ARRAY_FILTER_USE_KEY);
            if (!$defaults) {
                return new WP_Error('no_default_keywords', __('Mindestens ein Einsatzstichwort auswählen.', 'feuer-einsatzberichte'));
            }
            // Never take ownership of an unrelated blog category with the same slug.
            $existing_root = get_term_by('slug', 'einsatze', 'category');
            if (!$existing_root) {
                $existing_root = get_term_by('name', 'Einsätze', 'category');
            }
            $existing_root_id = $existing_root instanceof WP_Term ? (int) $existing_root->term_id : 0;
            foreach (array_keys($defaults) as $slug) {
                $existing = get_term_by('slug', sanitize_title($slug), 'category');
                if ($existing instanceof WP_Term && (int) $existing->parent !== $existing_root_id) {
                    return new WP_Error('keyword_slug_conflict', sprintf(__('Kategorie „%s“ ist bereits außerhalb von Einsätze vorhanden.', 'feuer-einsatzberichte'), $slug));
                }
            }
        }
        $root = get_term_by('slug', 'einsatze', 'category');
        if (!$root) {
            $root = get_term_by('name', 'Einsätze', 'category');
        }
        if (!$root || is_wp_error($root)) {
            $root_result = wp_insert_term('Einsätze', 'category', [
                'slug' => 'einsatze',
                'description' => 'Einsatzstichworte der Feuerwehr',
            ]);
            if (is_wp_error($root_result)) {
                return $root_result;
            }
            $root_id = (int) $root_result['term_id'];
        } else {
            $root_id = (int) $root->term_id;
        }

        $created = [];
        $selected_ids = [];
        foreach ($defaults as $slug => $description) {
            $term_slug = sanitize_title($slug);
            $term = get_term_by('slug', $term_slug, 'category');
            if (!$term) {
                $result = wp_insert_term($slug, 'category', [
                    'slug' => $term_slug,
                    'description' => $description,
                    'parent' => $root_id,
                ]);
                if (is_wp_error($result)) {
                    if (null !== $selected_slugs) {
                        return $result;
                    }
                    continue;
                }
                $created[] = (int) $result['term_id'];
                $selected_ids[] = (int) $result['term_id'];
                continue;
            }

            if ((int) $term->parent !== $root_id) {
                $updated = wp_update_term((int) $term->term_id, 'category', ['parent' => $root_id]);
                if (is_wp_error($updated) && null !== $selected_slugs) {
                    return $updated;
                }
            }
            $selected_ids[] = (int) $term->term_id;
        }

        update_option('feu_einsatz_default_categories_prompt', 0, false);
        return ['root_id' => $root_id, 'created' => $created, 'selected_ids' => $selected_ids];
    }
    
    public static function activate() {
        self::check_requirements();
        $fresh_install = null === get_option('feu_einsatz_schema_version', null)
            && null === get_option('feu_einsatz_categories', null)
            && !(FEU_Einsatz_Template_Helpers::find_root_category() instanceof WP_Term)
            && !self::has_existing_reports();
        self::create_tables();
        self::set_default_options();
        self::maybe_prepare_default_categories_prompt();
        if (null === get_option('feu_einsatz_setup_wizard_pending', null)) {
            update_option('feu_einsatz_setup_wizard_pending', 1, false);
        }
        if ($fresh_install) {
            update_option('feu_einsatz_setup_fresh_install', 1, false);
            update_option('feu_einsatz_setup_redirect_pending', 1, false);
        }
        $default_categories = $fresh_install ? null : self::install_default_categories();
        if (is_array($default_categories) && !empty($default_categories['root_id'])) {
            $default_category_ids = get_terms([
                'taxonomy' => 'category',
                'hide_empty' => false,
                'parent' => (int) $default_categories['root_id'],
                'fields' => 'ids',
            ]);
            if (!is_wp_error($default_category_ids) && !empty($default_category_ids)) {
                update_option('feu_einsatz_categories', array_map('absint', $default_category_ids), false);
            }
        }
        self::maybe_upgrade_default_functions_option();
        self::ensure_default_participant_function_option();
        self::retire_participant_ranking_pin();
        self::create_upload_directory();
        self::add_default_organizations();
        self::migrate_existing_data();
        update_option('feu_einsatz_schema_version', self::SCHEMA_VERSION);
        flush_rewrite_rules();
    }

    private static function has_existing_reports(): bool {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID WHERE pm.meta_key = %s AND pm.meta_value = '1' LIMIT 1",
            FEU_Einsatz_Report_Post_Type::MARKER_META
        ));
    }

    public static function activate_fresh_keyword_taxonomy(array $legacy_ids) {
        FEU_Einsatz_Report_Taxonomy::register();
        $keyword_ids = [];
        foreach ($legacy_ids as $legacy_id) {
            $keyword_id = FEU_Einsatz_Report_Taxonomy::copy_legacy_term((int) $legacy_id);
            if (is_wp_error($keyword_id)) {
                return $keyword_id; // Keep the usable legacy structure if a slug conflicts.
            }
            $keyword_ids[] = (int) $keyword_id;
        }
        if ($keyword_ids) {
            update_option(FEU_Einsatz_Report_Taxonomy::SELECTED_OPTION, array_values(array_unique($keyword_ids)), false);
            update_option(FEU_Einsatz_Report_Taxonomy::ENABLED_OPTION, 1, false);
        }
        return $keyword_ids;
    }
    
    public static function deactivate() {
        // Remove recurring and single background jobs. Leaving single jobs in
        // the cron array causes stale geocoding, map and media work to run
        // unexpectedly after the plugin is activated again.
        foreach ([
            'feu_einsatz_daily_image_integrity',
            'feu_einsatz_warm_report_cache',
            'feu_einsatz_generate_map_preview_background',
            'feu_einsatz_background_geocode',
            'feu_einsatz_prime_watermark_cache',
            'feu_einsatz_generate_share_card_background',
            'feu_einsatz_prime_public_map',
            'feu_einsatz_prime_public_station',
        ] as $hook) {
            wp_unschedule_hook($hook);
        }
        flush_rewrite_rules();
    }
    
    private static function check_requirements() {
        global $wp_version;
        $required_php_version = defined('FEU_EINSATZ_MIN_PHP_VERSION') ? FEU_EINSATZ_MIN_PHP_VERSION : '8.1';
        $required_wp_version = defined('FEU_EINSATZ_MIN_WP_VERSION') ? FEU_EINSATZ_MIN_WP_VERSION : '7.1';
        $plugin_basename = defined('FEU_EINSATZ_PLUGIN_FILE')
            ? plugin_basename(FEU_EINSATZ_PLUGIN_FILE)
            : plugin_basename(dirname(__DIR__) . '/feuer-einsatzberichte.php');
        
        if (version_compare(PHP_VERSION, $required_php_version, '<')) {
            deactivate_plugins($plugin_basename);
            wp_die(sprintf('Einsatzberichte benötigt PHP %s oder höher.', $required_php_version));
        }
        
        if (version_compare($wp_version, $required_wp_version, '<')) {
            deactivate_plugins($plugin_basename);
            wp_die(sprintf('Einsatzberichte benötigt WordPress %s oder höher.', $required_wp_version));
        }
    }
    
    private static function create_tables() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        
        $table_participants = $wpdb->prefix . 'feu_einsatz_teilnehmer';
        $table_stats = $wpdb->prefix . 'feu_einsatz_statistiken';
        $table_organizations = $wpdb->prefix . 'feu_einsatz_organisationen';
        $table_street_registry = $wpdb->prefix . 'feu_einsatz_street_registry';
        $table_statistics_cache = $wpdb->prefix . 'feu_einsatz_statistics_cache';
        $table_archives = $wpdb->prefix . 'feu_einsatz_archive';
        $table_logs = $wpdb->prefix . 'feu_einsatz_logs';
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        
        // Tabelle: Mannschaft
        $sql1 = "CREATE TABLE IF NOT EXISTS $table_participants (
            id int(11) NOT NULL AUTO_INCREMENT,
            vorname varchar(100) NOT NULL,
            nachname varchar(100) NOT NULL,
            job_title varchar(150) DEFAULT '',
            entry_date varchar(20) DEFAULT '',
            rank_title varchar(150) DEFAULT '',
            member_function varchar(150) DEFAULT '',
            education text NULL,
            description longtext NULL,
            sort_order int(11) DEFAULT 0,
            category_ids longtext NULL,
            gallery_ids longtext NULL,
            primary_image_id int(11) DEFAULT 0,
            default_functions longtext NULL,
            external_provider varchar(40) DEFAULT '',
            external_id bigint(20) unsigned DEFAULT 0,
            external_name_locked tinyint(1) DEFAULT 0,
            is_archived tinyint(1) DEFAULT 0,
            is_deleted tinyint(1) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY archived_order (is_archived, sort_order),
            KEY external_participant (external_provider, external_id)
        ) $charset_collate;";
        dbDelta($sql1);
        
        // Tabelle: Statistiken (Einsätze pro Mannschaftsmitglied)
        $sql2 = "CREATE TABLE IF NOT EXISTS $table_stats (
            id int(11) NOT NULL AUTO_INCREMENT,
            post_id int(11) NOT NULL,
            teilnehmer_id int(11) NOT NULL,
            funktion varchar(100) NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_einsatz_teilnehmer (post_id, teilnehmer_id),
            KEY post_id (post_id),
            KEY teilnehmer_id (teilnehmer_id)
        ) $charset_collate;";
        dbDelta($sql2);
        
        // Tabelle: Organisationen
        $sql3 = "CREATE TABLE IF NOT EXISTS $table_organizations (
            id int(11) NOT NULL AUTO_INCREMENT,
            name varchar(100) NOT NULL,
            color varchar(7) DEFAULT '#0a4b78',
            post_link varchar(255) DEFAULT '',
            is_archived tinyint(1) DEFAULT 0,
            sort_order int(11) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY archived_name (is_archived, name),
            KEY archived_order (is_archived, sort_order)
        ) $charset_collate;";
        dbDelta($sql3);

        $sql3b = "CREATE TABLE IF NOT EXISTS $table_street_registry (
            id int(11) NOT NULL AUTO_INCREMENT,
            street varchar(191) NOT NULL,
            postcode varchar(5) DEFAULT '',
            city varchar(120) DEFAULT 'Hamburg',
            districts text NULL,
            sort_order int(11) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY street_lookup (street, postcode, city),
            KEY street_order (sort_order, street)
        ) $charset_collate;";
        dbDelta($sql3b);
        
        // Tabelle: Statistik-Cache
        $sql4 = "CREATE TABLE IF NOT EXISTS $table_statistics_cache (
            id int(11) NOT NULL AUTO_INCREMENT,
            teilnehmer_id int(11) NOT NULL,
            jahr int(4) NOT NULL,
            maschinist int(11) DEFAULT 0,
            gruppenfuhrer int(11) DEFAULT 0,
            pa_tf_traeger1 int(11) DEFAULT 0,
            pa_traeger2 int(11) DEFAULT 0,
            melder int(11) DEFAULT 0,
            wasser1 int(11) DEFAULT 0,
            wasser2 int(11) DEFAULT 0,
            schlauch1 int(11) DEFAULT 0,
            schlauch2 int(11) DEFAULT 0,
            keine_funktion int(11) DEFAULT 0,
            gesamt_einsaetze int(11) DEFAULT 0,
            letztes_update datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_teilnehmer_jahr (teilnehmer_id, jahr),
            KEY teilnehmer_id (teilnehmer_id),
            KEY jahr (jahr)
        ) $charset_collate;";
        dbDelta($sql4);

        $sql5 = "CREATE TABLE IF NOT EXISTS $table_archives (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            archive_key varchar(64) NOT NULL,
            filename varchar(255) NOT NULL,
            label varchar(255) DEFAULT '',
            file_size bigint(20) unsigned DEFAULT 0,
            created_by bigint(20) unsigned DEFAULT 0,
            created_by_name varchar(191) DEFAULT '',
            source varchar(40) DEFAULT 'created',
            notes longtext NULL,
            manifest longtext NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            restored_at datetime NULL,
            PRIMARY KEY (id),
            UNIQUE KEY archive_key (archive_key),
            KEY created_at (created_at)
        ) $charset_collate;";
        dbDelta($sql5);

        $sql6 = "CREATE TABLE IF NOT EXISTS $table_logs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned DEFAULT 0,
            user_name varchar(191) DEFAULT '',
            action_type varchar(80) NOT NULL,
            entity_type varchar(80) DEFAULT '',
            entity_id bigint(20) unsigned DEFAULT 0,
            message text NULL,
            details longtext NULL,
            page_slug varchar(191) DEFAULT '',
            page_url text NULL,
            ip_address varchar(64) DEFAULT '',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY action_type (action_type),
            KEY created_at (created_at)
        ) $charset_collate;";
        dbDelta($sql6);
        
    }
    
    public static function get_default_options(): array {
        return [
            'feu_einsatz_version' => FEU_EINSATZ_VERSION,
            'feu_einsatz_update_manifest_url' => FEU_Einsatz_Updater::get_default_manifest_url(),
            'feu_einsatz_functions' => self::get_default_functions(),
            'feu_einsatz_default_participant_function' => self::get_builtin_default_participant_function(),
            'feu_einsatz_categories' => [],
            'feu_einsatz_default_categories_prompt' => 1,
            'feu_einsatz_setup_wizard_pending' => 1,
            'feu_einsatz_map_zoom' => 16,
            'feu_einsatz_map_height' => 400,
            'feu_einsatz_auto_map_image' => 1,
            'feu_einsatz_map_preview_heading_text' => '',
            'feu_einsatz_map_preview_show_panel' => 1,
            'feu_einsatz_map_preview_show_panel_heading' => 1,
            'feu_einsatz_map_preview_show_panel_address' => 1,
            'feu_einsatz_map_preview_panel_position' => 'bottom-left',
            'feu_einsatz_map_preview_show_street_label' => 1,
            'feu_einsatz_map_preview_street_label_prefix' => 'Einsatzort',
            'feu_einsatz_map_preview_street_label_position' => 'auto',
            'feu_einsatz_map_preview_show_attribution' => 1,
            'feu_einsatz_map_preview_attribution_text' => 'Leaflet | © OpenStreetMap contributors',
            'feu_einsatz_map_preview_attribution_position' => 'bottom-right',
            'feu_einsatz_map_label_style' => 'bubble',
            'feu_einsatz_map_label_text_color' => '#ffffff',
            'feu_einsatz_map_preview_highlight_color' => '#d92d20',
            'feu_einsatz_map_preview_stroke_width' => 8,
            'feu_einsatz_map_preview_font_family' => 'auto',
            'feu_einsatz_street_highlight_mode' => 'full',
            'feu_einsatz_street_highlight_length_meters' => 100,
            'feu_einsatz_street_highlight_radius_meters' => 100,
            'feu_einsatz_street_highlight_include_pedestrian' => 1,
            'feu_einsatz_area_page_enabled' => 0,
            'feu_einsatz_area_show_calls' => 1,
            'feu_einsatz_area_postcodes' => [],
            'feu_einsatz_area_station_street' => '',
            'feu_einsatz_area_station_name' => '',
            'feu_einsatz_area_station_postcode' => '',
            'feu_einsatz_area_station_city' => 'Hamburg',
            'feu_einsatz_area_station_logo_id' => 0,
            'feu_einsatz_area_station_logo_size' => 40,
            'feu_einsatz_default_comments_enabled' => 0,
            'feu_einsatz_default_card_variant' => 'modern',
            'feu_einsatz_template_single' => 'default',
            'feu_einsatz_template_overview' => 'default',
            'feu_einsatz_template_sidebar' => 'default',
            'feu_einsatz_backup_retention_limit' => 5,
            'feu_einsatz_related_reports_display' => 'cards',
            'feu_einsatz_related_reports_count' => 6,
            'feu_einsatz_single_desaturate_organizations' => 0,
            'feu_einsatz_single_organizations_display' => 'chips',
            'feu_einsatz_single_info_fields' => ['street', 'location', 'date', 'time', 'category', 'organizations'],
            'feu_einsatz_single_map_display_mode' => 'live',
            'feu_einsatz_single_map_privacy_mode' => 'always',
            'feu_einsatz_single_live_map_show_station' => 0,
            'feu_einsatz_overview_show_stats' => 1,
            'feu_einsatz_overview_show_year_filter' => 1,
            'feu_einsatz_overview_map_mode' => 'all',
            'feu_einsatz_social_share_enabled_networks' => FEU_Einsatz_Template_Helpers::get_default_social_share_networks(),
            'feu_einsatz_social_share_image_mode' => 'post_image',
            'feu_einsatz_social_share_background_id' => 0,
            'feu_einsatz_social_share_fields' => FEU_Einsatz_Template_Helpers::get_default_social_share_fields(),
            'feu_einsatz_social_share_layout' => 'wide',
            'feu_einsatz_social_share_logo_id' => 0,
            'feu_einsatz_social_share_badge_text' => 'PRESSEMITTEILUNG',
            'feu_einsatz_social_share_cta_text' => 'Weitere Infos',
            'feu_einsatz_social_share_title_color' => '#ffffff',
            'feu_einsatz_social_share_description_color' => '#dbeafe',
            'feu_einsatz_social_share_panel_color' => '#0f2f5f',
            'feu_einsatz_social_share_accent_color' => '#ef233c',
            'feu_einsatz_social_share_cta_fill_color' => '#ffffff',
            'feu_einsatz_social_share_cta_text_color' => '#0f2f5f',
            'feu_einsatz_social_share_title_scale' => 118,
            'feu_einsatz_social_share_description_scale' => 112,
            'feu_einsatz_social_share_description_max_lines' => 5,
            'feu_einsatz_social_share_logo_scale' => 100,
            'feu_einsatz_social_share_logo_width' => 220,
            'feu_einsatz_social_share_overlay_enabled' => 1,
            'feu_einsatz_social_share_image_blur' => 0,
            'feu_einsatz_social_share_panel_radius' => 30,
            'feu_einsatz_social_share_badge_radius' => 40,
            'feu_einsatz_social_share_link_radius' => 14,
            'feu_einsatz_social_share_text_align' => 'auto',
            'feu_einsatz_social_share_logo_position' => 'bottom-right',
            'feu_einsatz_social_meta_enabled' => 1,
            'feu_einsatz_social_meta_canonical_enabled' => 1,
            'feu_einsatz_social_meta_schema_enabled' => 1,
            'feu_einsatz_social_meta_twitter_site' => '',
            'feu_einsatz_role_access' => [],
            'feu_einsatz_participant_provider' => 'local',
            'feu_einsatz_public_participant_names' => 1,
            'feu_einsatz_participant_retention_years' => 0,
            'feu_einsatz_participant_data_version' => 0,
            'feu_einsatz_feature_organizations_enabled' => 1,
            'feu_einsatz_photo_watermark_enabled' => 1,
            'feu_einsatz_photo_watermark_text' => get_bloginfo('name'),
            'feu_einsatz_photo_watermark_image_id' => 0,
            'feu_einsatz_photo_watermark_opacity' => 36,
            'feu_einsatz_photo_watermark_scale' => 42,
        ];
    }

    private static function set_default_options() {
        $default_options = self::get_default_options();
        
        foreach ($default_options as $key => $value) {
            if (get_option($key) === false) {
                add_option($key, $value);
            }
        }
    }

    public static function reset_settings_to_defaults(): array {
        $was_keyword_mode = FEU_Einsatz_Report_Taxonomy::enabled();
        $default_options = self::get_default_options();

        foreach ($default_options as $key => $value) {
            update_option($key, $value, false);
        }

        $category_result = self::install_default_categories();
        if (is_array($category_result) && !empty($category_result['root_id'])) {
            $category_ids = get_terms([
                'taxonomy' => 'category',
                'hide_empty' => false,
                'parent' => (int) $category_result['root_id'],
                'fields' => 'ids',
            ]);
            if (!is_wp_error($category_ids)) {
                $category_ids = array_values(array_filter(array_map('absint', (array) $category_ids)));
                update_option('feu_einsatz_categories', $category_ids, false);
                if ($was_keyword_mode) {
                    self::activate_fresh_keyword_taxonomy($category_ids);
                }
            }
        }

        update_option('feu_einsatz_setup_wizard_pending', 0, false);
        update_option('feu_einsatz_version', FEU_EINSATZ_VERSION, false);
        delete_option('feu_einsatz_setup_wizard_snoozed_until');

        return $default_options;
    }

    /**
     * Removes every plugin option/transient and recreates a clean first-run state.
     * Content tables, reports and media are intentionally handled by their own
     * independently selectable purge sections.
     */
    public static function purge_settings_for_fresh_start(): array {
        global $wpdb;
        $was_keyword_mode = FEU_Einsatz_Report_Taxonomy::enabled();

        $option_patterns = [
            $wpdb->esc_like('feu_einsatz_') . '%',
            $wpdb->esc_like('_transient_feu_einsatz_') . '%',
            $wpdb->esc_like('_transient_timeout_feu_einsatz_') . '%',
        ];

        foreach ($option_patterns as $pattern) {
            $option_names = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                    $pattern
                )
            );
            foreach ((array) $option_names as $option_name) {
                delete_option((string) $option_name);
            }
        }

        self::set_default_options();
        self::install_default_categories();

        $root = get_term_by('slug', 'einsatze', 'category');
        if ($root && !is_wp_error($root)) {
            $category_ids = get_terms([
                'taxonomy' => 'category',
                'hide_empty' => false,
                'parent' => (int) $root->term_id,
                'fields' => 'ids',
            ]);
            if (!is_wp_error($category_ids)) {
                $category_ids = array_values(array_filter(array_map('absint', (array) $category_ids)));
                update_option('feu_einsatz_categories', $category_ids, false);
                if ($was_keyword_mode) {
                    self::activate_fresh_keyword_taxonomy($category_ids);
                }
            }
        }

        update_option('feu_einsatz_setup_wizard_pending', 1, false);
        update_option('feu_einsatz_schema_version', self::SCHEMA_VERSION, false);
        update_option('feu_einsatz_version', FEU_EINSATZ_VERSION, false);
        return self::get_default_options();
    }

    private static function maybe_prepare_default_categories_prompt() {
        $existing = get_term_by('slug', 'einsatze', 'category');
        if (!$existing) {
            update_option('feu_einsatz_default_categories_prompt', 1, false);
        }
    }

    private static function normalize_default_value_list($values) {
        return array_values(
            array_filter(
                array_map('sanitize_text_field', (array) $values),
                static function($value) {
                    return '' !== trim((string) $value);
                }
            )
        );
    }

    private static function maybe_upgrade_default_functions_option() {
        $current_functions = get_option('feu_einsatz_functions', false);

        if (false === $current_functions) {
            add_option('feu_einsatz_functions', self::get_default_functions());
            return;
        }

        $normalized_current = self::normalize_default_value_list($current_functions);
        $legacy_defaults = self::normalize_default_value_list(self::get_legacy_default_functions());

        if (empty($normalized_current) || $normalized_current === $legacy_defaults) {
            update_option('feu_einsatz_functions', self::get_default_functions());
        }
    }

    private static function ensure_default_participant_function_option() {
        $functions = get_option('feu_einsatz_functions', self::get_default_functions());
        $resolved = self::resolve_default_participant_function(
            get_option('feu_einsatz_default_participant_function', self::get_builtin_default_participant_function()),
            $functions
        );

        if (false === get_option('feu_einsatz_default_participant_function', false)) {
            add_option('feu_einsatz_default_participant_function', $resolved);
            return;
        }

        update_option('feu_einsatz_default_participant_function', $resolved);
    }

    private static function normalize_default_organization_key($name) {
        $name = sanitize_text_field((string) $name);
        $name = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);

        return sanitize_title(remove_accents($name));
    }

    private static function get_legacy_participant_ranking_pin_file_path() {
        return trailingslashit(FEU_EINSATZ_PLUGIN_DIR) . 'feuer-einsatzberichte-participant-ranking-pin.php';
    }

    private static function retire_participant_ranking_pin() {
        if (get_option('feu_einsatz_participant_ranking_pin_retired', false)) {
            return;
        }

        delete_option('feu_einsatz_participant_ranking_pin');
        foreach ([
            '_feu_einsatz_participant_ranking_unlocked_until',
            '_feu_einsatz_participant_ranking_failed_attempts',
            '_feu_einsatz_participant_ranking_locked_until',
        ] as $meta_key) {
            delete_metadata('user', 0, $meta_key, '', true);
        }
        self::cleanup_legacy_participant_ranking_pin_file();
        if (!file_exists(self::get_legacy_participant_ranking_pin_file_path())) {
            update_option('feu_einsatz_participant_ranking_pin_retired', 1, false);
        }
    }

    private static function cleanup_legacy_participant_ranking_pin_file() {
        $pin_file = self::get_legacy_participant_ranking_pin_file_path();

        if (!file_exists($pin_file)) {
            return;
        }

        if (function_exists('wp_delete_file')) {
            wp_delete_file($pin_file);
        } else {
            @unlink($pin_file);
        }
    }
    
    private static function create_upload_directory() {
        $upload_dir = wp_upload_dir();
        $directories = [
            [
                'path' => $upload_dir['basedir'] . '/feuer-einsatzberichte',
                'private' => false,
            ],
        ];

        foreach ($directories as $directory) {
            if (!file_exists($directory['path'])) {
                wp_mkdir_p($directory['path']);
            }

            $index_file = $directory['path'] . '/index.html';
            if (!file_exists($index_file)) {
                file_put_contents($index_file, '');
            }

            $index_php_file = $directory['path'] . '/index.php';
            if (!file_exists($index_php_file)) {
                file_put_contents($index_php_file, "<?php\n// Silence is golden.\n");
            }

            $htaccess_file = $directory['path'] . '/.htaccess';
            $web_config_file = $directory['path'] . '/web.config';

            if (!$directory['private']) {
                if (file_exists($htaccess_file)) {
                    @unlink($htaccess_file);
                }

                if (file_exists($web_config_file)) {
                    @unlink($web_config_file);
                }

                continue;
            }

            if (!file_exists($htaccess_file)) {
                file_put_contents(
                    $htaccess_file,
                    "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\ndeny from all\n</IfModule>\n"
                );
            }

            if (!file_exists($web_config_file)) {
                file_put_contents(
                    $web_config_file,
                    "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <directoryBrowse enabled=\"false\" />\n    <security>\n      <authorization>\n        <remove users=\"*\" roles=\"\" verbs=\"\" />\n        <add accessType=\"Deny\" users=\"*\" />\n      </authorization>\n    </security>\n  </system.webServer>\n</configuration>\n"
                );
            }
        }
    }
    
    private static function add_default_organizations() {
        global $wpdb;
        $table = $wpdb->prefix . 'feu_einsatz_organisationen';

        $existing_rows = $wpdb->get_results("SELECT name FROM $table");
        $existing_names = [];

        foreach ((array) $existing_rows as $row) {
            if (!isset($row->name)) {
                continue;
            }

            $existing_names[self::normalize_default_organization_key($row->name)] = true;
        }

        foreach (self::get_default_organizations() as $org => $color) {
            $organization_key = self::normalize_default_organization_key($org);

            if (isset($existing_names[$organization_key])) {
                continue;
            }

            $wpdb->insert($table, ['name' => $org, 'color' => $color], ['%s', '%s']);
            $existing_names[$organization_key] = true;
        }
    }
    
    private static function migrate_existing_data() {
        global $wpdb;
        $cache_table = $wpdb->prefix . 'feu_einsatz_statistics_cache';
        $stats_table = $wpdb->prefix . 'feu_einsatz_statistiken';
        
        // Prüfen ob bereits Daten im Cache existieren
        $cache_count = $wpdb->get_var("SELECT COUNT(*) FROM $cache_table");
        
        if ($cache_count == 0) {
            // Prüfen ob Daten in der Statistik-Tabelle existieren
            $stats_count = $wpdb->get_var("SELECT COUNT(*) FROM $stats_table");
            
            if ($stats_count > 0) {
                self::build_initial_cache();
            }
        }
    }
    
    private static function build_initial_cache() {
        global $wpdb;
        $cache_table = $wpdb->prefix . 'feu_einsatz_statistics_cache';
        $stats_table = $wpdb->prefix . 'feu_einsatz_statistiken';
        $event_year_sql = "CAST(LEFT(COALESCE(NULLIF(event_date.meta_value, ''), DATE(p.post_date)), 4) AS UNSIGNED)";
        
        // Cache mit Daten füllen
        $sql = "
            INSERT INTO $cache_table (teilnehmer_id, jahr, gesamt_einsaetze, maschinist, gruppenfuhrer, 
                                        pa_tf_traeger1, pa_traeger2, melder, wasser1, wasser2, 
                                        schlauch1, schlauch2, keine_funktion, letztes_update)
            SELECT 
                s.teilnehmer_id,
                {$event_year_sql} as jahr,
                COUNT(DISTINCT s.post_id) as gesamt_einsaetze,
                SUM(CASE WHEN s.funktion = 'Maschinist' THEN 1 ELSE 0 END) as maschinist,
                SUM(CASE WHEN s.funktion = 'Gruppenführer' THEN 1 ELSE 0 END) as gruppenfuhrer,
                SUM(CASE WHEN s.funktion IN ('PA TF Träger 1', 'ATF') THEN 1 ELSE 0 END) as pa_tf_traeger1,
                SUM(CASE WHEN s.funktion IN ('PA Träger 2', 'ATM') THEN 1 ELSE 0 END) as pa_traeger2,
                SUM(CASE WHEN s.funktion = 'Melder' THEN 1 ELSE 0 END) as melder,
                SUM(CASE WHEN s.funktion IN ('Wasser 1', 'WTF') THEN 1 ELSE 0 END) as wasser1,
                SUM(CASE WHEN s.funktion IN ('Wasser 2', 'WTM') THEN 1 ELSE 0 END) as wasser2,
                SUM(CASE WHEN s.funktion IN ('Schlauch 1', 'STF') THEN 1 ELSE 0 END) as schlauch1,
                SUM(CASE WHEN s.funktion IN ('Schlauch 2', 'STM') THEN 1 ELSE 0 END) as schlauch2,
                SUM(CASE WHEN s.funktion = 'Keine Funktion' OR s.funktion = '' OR s.funktion IS NULL THEN 1 ELSE 0 END) as keine_funktion,
                NOW() as letztes_update
            FROM $stats_table s
            INNER JOIN {$wpdb->posts} p ON p.ID = s.post_id
            LEFT JOIN {$wpdb->postmeta} event_date ON p.ID = event_date.post_id AND event_date.meta_key = '_feu_einsatz_datum'
            WHERE p.post_status = 'publish'
            GROUP BY s.teilnehmer_id, {$event_year_sql}
            ON DUPLICATE KEY UPDATE
                gesamt_einsaetze = VALUES(gesamt_einsaetze),
                maschinist = VALUES(maschinist),
                gruppenfuhrer = VALUES(gruppenfuhrer),
                pa_tf_traeger1 = VALUES(pa_tf_traeger1),
                pa_traeger2 = VALUES(pa_traeger2),
                melder = VALUES(melder),
                wasser1 = VALUES(wasser1),
                wasser2 = VALUES(wasser2),
                schlauch1 = VALUES(schlauch1),
                schlauch2 = VALUES(schlauch2),
                keine_funktion = VALUES(keine_funktion),
                letztes_update = VALUES(letztes_update)
        ";
        
        $wpdb->query($sql);
        
    }
    
    public static function update() {
        $current_version = get_option('feu_einsatz_version', '0.0.0');
        $schema_version = get_option('feu_einsatz_schema_version', '');

        // This method runs on plugins_loaded. A current installation must not
        // scan options or query the organizations table on every public page.
        // All maintenance below is versioned and therefore only belongs to an
        // actual plugin/schema upgrade.
        if (
            self::SCHEMA_VERSION === $schema_version
            && version_compare((string) $current_version, FEU_EINSATZ_VERSION, '>=')
        ) {
            return;
        }

        self::set_default_options();
        delete_option('feu_einsatz_single_preloader_css');
        delete_option('feu_einsatz_overview_enable_scroll_animations');
        delete_option('feu_einsatz_overview_scroll_animation');
        self::maybe_upgrade_default_functions_option();
        self::ensure_default_participant_function_option();
        self::retire_participant_ranking_pin();
        self::add_default_organizations();

        if (self::SCHEMA_VERSION !== $schema_version) {
            self::create_tables();
            update_option('feu_einsatz_schema_version', self::SCHEMA_VERSION);
            flush_rewrite_rules();
        }

        if (version_compare($current_version, FEU_EINSATZ_VERSION, '<')) {
            $station_name = get_option('feu_einsatz_area_station_name', '');
            $clean_station_name = FEU_Einsatz_Template_Helpers::sanitize_station_name($station_name);
            if (is_string($station_name) && $station_name !== $clean_station_name) {
                update_option('feu_einsatz_area_station_name', $clean_station_name, false);
            }
            if (version_compare($current_version, '3.2.44', '<')) {
                self::prepare_legacy_demo_map_repair();
            }
            if (version_compare($current_version, '3.2.46', '<')) {
                self::prepare_missing_map_geometry_repair();
            }
            self::migrate_existing_data();
            update_option('feu_einsatz_version', FEU_EINSATZ_VERSION);
        }
    }

    private static function prepare_legacy_demo_map_repair(): void {
        $demo_report_ids = get_posts([
            'post_type' => FEU_Einsatz_Report_Post_Type::readable_post_types(),
            'post_status' => ['draft', 'future', 'publish', 'pending', 'private'],
            'posts_per_page' => -1,
            'fields' => 'ids',
            'no_found_rows' => true,
            'meta_key' => '_feu_einsatz_demo_record',
            'meta_value' => '1',
        ]);

        if (empty($demo_report_ids)) {
            return;
        }

        $demo_report_ids = array_values(array_unique(array_filter(array_map('absint', $demo_report_ids))));

        FEU_Einsatz_Street_Cache::clear_all();

        foreach ($demo_report_ids as $post_id) {
            delete_post_meta($post_id, '_feu_einsatz_street_geometry_final');
            delete_post_meta($post_id, '_feu_einsatz_street_center_final');
            delete_post_meta($post_id, '_feu_einsatz_street_cache_version');
            delete_post_meta($post_id, '_feu_einsatz_street_cache_revision');
        }

        update_option('feu_einsatz_pending_demo_map_repair', $demo_report_ids, false);
    }

    private static function prepare_missing_map_geometry_repair(): void {
        $report_ids = get_posts([
            'post_type' => FEU_Einsatz_Report_Post_Type::readable_post_types(),
            'post_status' => ['draft', 'future', 'publish', 'pending', 'private'],
            'posts_per_page' => -1,
            'fields' => 'ids',
            'no_found_rows' => true,
            'meta_key' => '_feu_einsatz_einsatzbericht',
            'meta_value' => '1',
        ]);

        if (empty($report_ids)) {
            return;
        }

        $repair_ids = [];

        foreach (array_map('absint', $report_ids) as $post_id) {
            $geometry = get_post_meta($post_id, '_feu_einsatz_street_geometry_final', true);
            $center = get_post_meta($post_id, '_feu_einsatz_street_center_final', true);

            if (!is_array($geometry) || empty($geometry) || !is_array($center) || count($center) < 2) {
                $repair_ids[] = $post_id;
            }
        }

        if (!empty($repair_ids)) {
            update_option('feu_einsatz_pending_demo_map_repair', array_values(array_unique($repair_ids)), false);
        }
    }
    
    /**
     * Debug-Funktion: Zeigt den Status aller Tabellen
     */
    public static function debug_tables() {
        global $wpdb;
        
        $tables = [
            'feu_einsatz_teilnehmer',
            'feu_einsatz_statistiken',
            'feu_einsatz_organisationen',
            'feu_einsatz_statistics_cache'
        ];
        
        $html = '<h3>Datenbank-Status</h3>';
        $html .= '<table class="wp-list-table widefat fixed striped">';
        $html .= '<thead><tr><th>Tabelle</th><th>Existiert</th><th>Einträge</th></tr></thead>';
        $html .= '<tbody>';
        
        foreach ($tables as $table) {
            $full_name = $wpdb->prefix . $table;
            $exists = $wpdb->get_var("SHOW TABLES LIKE '$full_name'");
            $count = $exists ? $wpdb->get_var("SELECT COUNT(*) FROM $full_name") : 0;
            
            $html .= '<tr>';
            $html .= '<td>' . esc_html($table) . '</td>';
            $html .= '<td>' . ($exists ? 'вњ… Ja' : 'вќЊ Nein') . '</td>';
            $html .= '<td>' . intval($count) . '</td>';
            $html .= '</tr>';
        }
        
        $html .= '</tbody></table>';
        
        return $html;
    }
}
