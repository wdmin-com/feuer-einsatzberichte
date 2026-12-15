<?php
if (!defined('ABSPATH')) {
    exit;
}

require_once FEU_EINSATZ_PLUGIN_DIR . 'includes/class-report-logger.php';
require_once FEU_EINSATZ_PLUGIN_DIR . 'includes/class-report-share.php';
require_once FEU_EINSATZ_PLUGIN_DIR . 'includes/class-schnelleingabe.php';

class FEU_Einsatz_Admin {

    use FEU_Einsatz_Admin_Map_Preview_Trait;
    use FEU_Einsatz_Admin_Report_Workflow_Trait;
    use FEU_Einsatz_Admin_Setup_Trait;
    use FEU_Einsatz_Admin_Participants_Trait;
    use FEU_Einsatz_Admin_Dashboard_Trait;
    use FEU_Einsatz_Admin_Street_Geometry_Trait;

    const GENERATED_MAP_THUMBNAIL_META = '_feu_einsatz_generated_map_thumbnail_id';
    const GENERATED_MAP_ATTACHMENT_META = '_feu_einsatz_generated_map_preview';
    const GENERATED_MAP_PREVIEW_URL_META = '_feu_einsatz_generated_map_preview_url';
    const GENERATED_MAP_PREVIEW_FILE_META = '_feu_einsatz_generated_map_preview_file';
    const GENERATED_MAP_PREVIEW_REVISION_META = '_feu_einsatz_generated_map_preview_revision';
    const GENERATED_MAP_SIGNATURE_META = '_feu_einsatz_generated_map_signature';
    const GENERATED_MAP_QUEUE_META = '_feu_einsatz_generated_map_queue';
    const GENERATED_MAP_STATUS_META = '_feu_einsatz_generated_map_status';
    const GENERATED_MAP_PUBLISH_HOLD_META = '_feu_einsatz_generated_map_publish_hold';
    const GENERATED_MAP_BACKGROUND_HOOK = 'feu_einsatz_generate_map_preview_background';
    const GENERATED_MAP_PROCESS_LOCK_PREFIX = 'feu_einsatz_generate_map_lock_';
    const BACKGROUND_GEOCODE_HOOK = 'feu_einsatz_background_geocode';
    const ROLE_ACCESS_OPTION = 'feu_einsatz_role_access';
    const SETTINGS_SECTION_VISIBILITY_OPTION = 'feu_einsatz_settings_section_visibility';
    const NOMINATIM_SEARCH_URL = 'https://nominatim.openstreetmap.org/search';
    const OVERPASS_API_URL = 'https://overpass-api.de/api/interpreter';

    private $db;
    private $generated_map_upload_subdir = '';

    /** @var FEU_Einsatz_Report_Logger */
    private $report_logger;

    /** @var FEU_Einsatz_Report_Share */
    private $report_share;

    /** @var FEU_Einsatz_Schnelleingabe */
    private $schnelleingabe;

    /** @var FEU_Einsatz_Operations_Center|null */
    private $operations_center = null;

    public function get_report_share(): FEU_Einsatz_Report_Share {
        return $this->report_share;
    }

    public function set_operations_center(FEU_Einsatz_Operations_Center $center): void {
        $this->operations_center = $center;
    }

    public function get_operations_center(): ?FEU_Einsatz_Operations_Center {
        return $this->operations_center;
    }

    public function __construct($database) {
        $this->db           = $database;
        $this->report_logger = new FEU_Einsatz_Report_Logger();
        $this->report_share  = new FEU_Einsatz_Report_Share(
            fn($c, $x, $y, $t, $s, $col, $mw) => $this->draw_map_preview_text($c, $x, $y, $t, $s, $col, $mw),
            fn()                                => $this->get_map_preview_font_path(),
            fn($text)                           => $this->prepare_map_preview_text($text),
            fn($t, $s, $p)                      => $this->get_map_preview_ttf_text_width($t, $s, $p),
            fn($t, $s, $p, $mw)                 => $this->fit_map_preview_text_to_width($t, $s, $p, $mw),
            fn($post)                            => $this->is_einsatzbericht_post($post),
            fn($post_id)                         => $this->get_editable_report($post_id)
        );
        $this->schnelleingabe = new FEU_Einsatz_Schnelleingabe($this->db);
        $this->init_hooks();
        try {
            $this->repair_pending_demo_maps();
        } catch (Throwable $error) {
            if (class_exists('FEU_Einsatz_Logger')) {
                FEU_Einsatz_Logger::log(
                    'map_repair_queue_failed',
                    'system',
                    0,
                    sanitize_text_field($error->getMessage())
                );
            }
        }
    }

    public static function get_plugin_full_access_roles() {
        return ['administrator'];
    }

    public static function get_plugin_admin_only_sections() {
        return ['settings', 'archives', 'logs'];
    }

    /**
     * Settings pages which may be hidden from the navigation without changing
     * the feature itself. This is deliberately separate from permissions and
     * feature flags: hiding a page must never remove report data, disable a
     * shortcode, or make an existing public view fail.
     */
    public static function get_settings_section_definitions() {
        return [
            'categories' => [
                'tab' => 'kategorien',
                'label' => __('Einsatzstichworte', 'feuer-einsatzberichte'),
                'description' => __('Kategoriezuordnung und Einsatzstichworte für neue Berichte.', 'feuer-einsatzberichte'),
                'icon' => 'ti ti-tags',
            ],
            'organizations' => [
                'tab' => 'organisationen',
                'label' => __('Kräfte vor Ort', 'feuer-einsatzberichte'),
                'description' => __('Organisationen, Fahrzeuge und deren Darstellung im Einsatzbericht.', 'feuer-einsatzberichte'),
                'icon' => 'ti ti-building',
            ],
            'functions' => [
                'tab' => 'funktionen',
                'label' => __('Funktionen', 'feuer-einsatzberichte'),
                'description' => __('Dienstfunktionen für die Mannschaft verwalten.', 'feuer-einsatzberichte'),
                'icon' => 'ti ti-badge',
            ],
            'maps' => [
                'tab' => 'karten',
                'label' => __('Karten', 'feuer-einsatzberichte'),
                'description' => __('Kartenbild, Straßenmarkierung, Feuerwehrhaus und Einsatzgebiet.', 'feuer-einsatzberichte'),
                'icon' => 'ti ti-map-2',
            ],
            'media' => [
                'tab' => 'medien',
                'label' => __('Medien', 'feuer-einsatzberichte'),
                'description' => __('Wasserzeichen und Medienvorgaben für Einsatzfotos.', 'feuer-einsatzberichte'),
                'icon' => 'ti ti-photo',
            ],
            'social' => [
                'tab' => 'sozial',
                'label' => __('Soziale Netzwerke', 'feuer-einsatzberichte'),
                'description' => __('Teilen-Buttons, Vorschaubilder und Metadaten für soziale Netzwerke.', 'feuer-einsatzberichte'),
                'icon' => 'ti ti-share-3',
            ],
            'access' => [
                'tab' => 'zugriff',
                'label' => __('Zugriff', 'feuer-einsatzberichte'),
                'description' => __('Rollen und sichtbare Plugin-Bereiche im WordPress-Backend.', 'feuer-einsatzberichte'),
                'icon' => 'ti ti-lock',
            ],
            'street_registry' => [
                'tab' => 'strassenregister',
                'label' => __('Straßenregister', 'feuer-einsatzberichte'),
                'description' => __('Lokale Straßen, PLZ, Orte und Stadtteile pflegen.', 'feuer-einsatzberichte'),
                'icon' => 'ti ti-road',
            ],
            'local_operation' => [
                'tab' => 'manifest',
                'label' => __('Lokaler Betrieb', 'feuer-einsatzberichte'),
                'description' => __('Update-Manifest, Paketstatus und technische Wartung.', 'feuer-einsatzberichte'),
                'icon' => 'ti ti-package',
            ],
            'shortcodes' => [
                'tab' => 'shortcodes',
                'label' => __('Shortcodes', 'feuer-einsatzberichte'),
                'description' => __('Dokumentation und Beispiele für verfügbare Shortcodes.', 'feuer-einsatzberichte'),
                'icon' => 'ti ti-code',
            ],
            'templates' => [
                'tab' => 'vorlagen',
                'label' => __('Vorlagen', 'feuer-einsatzberichte'),
                'description' => __('Eigene HTML- und PHP-Vorlagen für Übersicht, Sidebar und Einzelbeiträge.', 'feuer-einsatzberichte'),
                'icon' => 'ti ti-layout-template',
            ],
            'data_cleanup' => [
                'tab' => 'daten',
                'label' => __('Daten löschen', 'feuer-einsatzberichte'),
                'description' => __('Geschützte Verwaltung für vollständige, bestätigte Datenlöschungen.', 'feuer-einsatzberichte'),
                'icon' => 'ti ti-shield-lock',
            ],
        ];
    }

    public static function get_settings_tab_section_map() {
        $map = [];

        foreach (self::get_settings_section_definitions() as $section_key => $definition) {
            $tab = sanitize_key((string) ($definition['tab'] ?? ''));
            if ('' !== $tab) {
                $map[$tab] = $section_key;
            }
        }

        return $map;
    }

    public static function normalize_settings_section_visibility($settings, $default_visible = true) {
        $settings = is_array($settings) ? $settings : [];
        $default_visible = (bool) $default_visible;
        $normalized = [];

        foreach (self::get_settings_section_definitions() as $section_key => $definition) {
            // New and upgraded installations keep every section visible until
            // an administrator explicitly personalises this navigation. During
            // a submitted form, unchecked checkboxes are omitted by browsers,
            // so callers can explicitly choose a false default instead.
            $normalized[$section_key] = !array_key_exists($section_key, $settings)
                ? ($default_visible ? 1 : 0)
                : (!empty($settings[$section_key]) ? 1 : 0);
        }

        return $normalized;
    }

    public static function get_settings_section_visibility() {
        return self::normalize_settings_section_visibility(
            get_option(self::SETTINGS_SECTION_VISIBILITY_OPTION, [])
        );
    }

    public static function is_settings_tab_visible($tab) {
        $tab = sanitize_key((string) $tab);
        $section_map = self::get_settings_tab_section_map();

        if (!isset($section_map[$tab])) {
            // General settings and the visibility manager can never disappear;
            // otherwise an administrator could not restore a hidden page.
            return in_array($tab, ['allgemein', 'module'], true);
        }

        $visibility = self::get_settings_section_visibility();
        return !empty($visibility[$section_map[$tab]]);
    }

    public static function get_plugin_legacy_full_roles() {
        return [];
    }

    public static function get_plugin_access_sections($include_hidden = false) {
        $sections = [
            'dashboard' => [
                'label' => __('Dashboard', 'feuer-einsatzberichte'),
                'description' => __('Startseite des Plugins.', 'feuer-einsatzberichte'),
            ],
            'reports' => [
                'label' => __('Alle Berichte', 'feuer-einsatzberichte'),
                'description' => __('Listenansicht aller Einsatzberichte im WordPress-Backend.', 'feuer-einsatzberichte'),
            ],
            'create_report' => [
                'label' => __('Neuer Bericht', 'feuer-einsatzberichte'),
                'description' => __('Neuen Einsatzbericht anlegen und bearbeiten.', 'feuer-einsatzberichte'),
            ],
            'quick_entry' => [
                'label' => __('Schnelleingabe', 'feuer-einsatzberichte'),
                'description' => __('Mobile Schnelleingabe für neue Einsatzberichte.', 'feuer-einsatzberichte'),
            ],
            'participants' => [
                'label' => __('Mannschaft', 'feuer-einsatzberichte'),
                'description' => __('Mannschaftsliste und Standardfunktionen verwalten.', 'feuer-einsatzberichte'),
            ],
            'statistics' => [
                'label' => __('Statistiken', 'feuer-einsatzberichte'),
                'description' => __('Statistiken, Aktivitätskarte und Auswertungen ansehen.', 'feuer-einsatzberichte'),
            ],
            'settings' => [
                'label' => __('Einstellungen', 'feuer-einsatzberichte'),
                'description' => __('Plugin-Einstellungen und technische Optionen verwalten.', 'feuer-einsatzberichte'),
            ],
            'archives' => [
                'label' => __('Archive', 'feuer-einsatzberichte'),
                'description' => __('Archive erstellen, einspielen und verwalten.', 'feuer-einsatzberichte'),
            ],
            'logs' => [
                'label' => __('Logs', 'feuer-einsatzberichte'),
                'description' => __('Änderungs- und Systemprotokolle einsehen.', 'feuer-einsatzberichte'),
            ],
            'edit_report' => [
                'label' => __('Einsatzbericht bearbeiten', 'feuer-einsatzberichte'),
                'description' => __('Interne Bearbeitungsseite für bestehende Einsatzberichte.', 'feuer-einsatzberichte'),
                'hidden' => true,
                'alias' => 'create_report',
            ],
        ];

        if ($include_hidden) {
            return $sections;
        }

        return array_filter($sections, static function ($section) {
            return empty($section['hidden']);
        });
    }

    public static function get_plugin_access_roles() {
        $wp_roles = wp_roles();

        if (!($wp_roles instanceof WP_Roles)) {
            return [];
        }

        $roles = [];

        foreach ((array) $wp_roles->roles as $role_key => $role_data) {
            $roles[$role_key] = translate_user_role((string) ($role_data['name'] ?? $role_key));
        }

        return $roles;
    }

    public static function get_default_plugin_role_access_settings() {
        $sections = array_keys(self::get_plugin_access_sections());
        $roles = self::get_plugin_access_roles();
        $wp_roles = wp_roles();
        $defaults = [];
        $basic_sections = ['dashboard', 'reports', 'create_report', 'quick_entry', 'participants'];

        foreach ($sections as $section_key) {
            $defaults[$section_key] = [];
        }

        $default_full_roles = array_merge(self::get_plugin_full_access_roles(), self::get_plugin_legacy_full_roles());

        foreach ($roles as $role_key => $role_label) {
            if (in_array($role_key, $default_full_roles, true)) {
                foreach ($sections as $section_key) {
                    $defaults[$section_key][] = $role_key;
                }

                continue;
            }

            $role_capabilities = (array) (($wp_roles instanceof WP_Roles && isset($wp_roles->roles[$role_key]['capabilities']))
                ? $wp_roles->roles[$role_key]['capabilities']
                : []);

            if (!empty($role_capabilities['edit_posts'])) {
                foreach ($basic_sections as $section_key) {
                    $defaults[$section_key][] = $role_key;
                }
            }
        }

        foreach ($defaults as $section_key => $allowed_roles) {
            $defaults[$section_key] = array_values(array_unique($allowed_roles));
        }

        return $defaults;
    }

    public static function normalize_plugin_role_access_settings($settings) {
        $roles = array_keys(self::get_plugin_access_roles());
        $defaults = self::get_default_plugin_role_access_settings();
        $normalized = [];
        $has_explicit_settings = is_array($settings) && !empty($settings);

        foreach (self::get_plugin_access_sections() as $section_key => $section_definition) {
            $is_admin_only_section = in_array($section_key, self::get_plugin_admin_only_sections(), true);

            if (is_array($settings) && array_key_exists($section_key, $settings)) {
                $raw_roles = is_array($settings[$section_key]) ? $settings[$section_key] : [];
                $submitted_roles = array_map('sanitize_key', $raw_roles);
            } elseif ($has_explicit_settings) {
                $submitted_roles = [];
            } else {
                $submitted_roles = (array) ($defaults[$section_key] ?? []);
            }

            if ($is_admin_only_section) {
                $submitted_roles = [];
            }

            $allowed_roles = array_values(array_unique(array_intersect($roles, $submitted_roles)));

            foreach (self::get_plugin_full_access_roles() as $full_role) {
                if (in_array($full_role, $roles, true) && !in_array($full_role, $allowed_roles, true)) {
                    $allowed_roles[] = $full_role;
                }
            }

            $normalized[$section_key] = array_values(array_unique($allowed_roles));
        }

        return $normalized;
    }

    public static function get_plugin_role_access_settings() {
        return self::normalize_plugin_role_access_settings(
            get_option(self::ROLE_ACCESS_OPTION, [])
        );
    }

    private static function normalize_plugin_access_section_key($section_key) {
        $section_key = sanitize_key((string) $section_key);
        $sections = self::get_plugin_access_sections(true);

        if (!isset($sections[$section_key])) {
            return '';
        }

        if (!empty($sections[$section_key]['alias'])) {
            return sanitize_key((string) $sections[$section_key]['alias']);
        }

        return $section_key;
    }

    public static function current_user_can_access_plugin_section($section_key) {
        $section_key = self::normalize_plugin_access_section_key($section_key);

        if ('' === $section_key || !is_user_logged_in()) {
            return false;
        }

        if (current_user_can('manage_options')) {
            return true;
        }

        $user = wp_get_current_user();
        $user_roles = is_array($user->roles) ? $user->roles : [];

        if (empty($user_roles)) {
            return false;
        }

        if (!empty(array_intersect($user_roles, self::get_plugin_full_access_roles()))) {
            return true;
        }

        if (in_array($section_key, self::get_plugin_admin_only_sections(), true)) {
            return false;
        }

        $settings = self::get_plugin_role_access_settings();
        $allowed_roles = isset($settings[$section_key]) && is_array($settings[$section_key])
            ? $settings[$section_key]
            : [];

        return !empty(array_intersect($user_roles, $allowed_roles));
    }

    private function enforce_plugin_section_access($section_key) {
        if (!self::current_user_can_access_plugin_section($section_key)) {
            wp_die(esc_html__('Keine Berechtigung', 'feuer-einsatzberichte'));
        }
    }

    private function get_first_accessible_plugin_admin_url() {
        $can_edit_posts = current_user_can('edit_posts');

        $candidates = [
            'dashboard' => admin_url('admin.php?page=feuer-einsatzberichte'),
            'reports' => $can_edit_posts ? admin_url('admin.php?page=feu-einsatz-berichte') : '',
            'create_report' => $can_edit_posts ? admin_url('admin.php?page=feu-einsatz-neuer-bericht') : '',
            'quick_entry' => $can_edit_posts ? admin_url('admin.php?page=feu-einsatz-schnelleingabe') : '',
            'participants' => admin_url('admin.php?page=feu-einsatz-teilnehmer'),
            'statistics' => admin_url('admin.php?page=feu-einsatz-statistiken'),
            'settings' => admin_url('admin.php?page=feu-einsatz-einstellungen'),
            'archives' => admin_url('admin.php?page=feu-einsatz-archive'),
            'logs' => admin_url('admin.php?page=feu-einsatz-logs'),
        ];

        foreach ($candidates as $section_key => $url) {
            if ('' !== $url && self::current_user_can_access_plugin_section($section_key)) {
                return $url;
            }
        }

        return '';
    }

    private function init_hooks() {
        add_action('admin_init', [$this, 'redirect_to_first_setup']);
        add_action('admin_init', [$this, 'redirect_legacy_report_list']);
        add_action('admin_menu', [$this, 'add_admin_menus']);
        add_action('current_screen', [$this, 'guard_report_post_type_screen']);
        add_action('admin_head', [$this, 'hide_internal_admin_page_links']);
        add_action('admin_head-index.php', [$this, 'print_wp_dashboard_widget_styles']);
        add_action('admin_notices', [$this, 'render_setup_required_notice']);
        add_action('admin_notices', [$this, 'render_report_permalink_notice']);
        add_action('admin_notices', [$this, 'render_migration_notice']);
        add_action('admin_notices', [$this, 'render_plugin_setup_status_panel'], 25);
        add_action('admin_post_feu_einsatz_complete_setup', [$this, 'handle_setup_wizard']);
        add_filter('admin_body_class', [$this, 'filter_admin_body_class']);
        add_action('pre_get_posts', [$this, 'hide_generated_maps_from_media_library']);
        add_filter('ajax_query_attachments_args', [$this, 'exclude_generated_maps_from_media_query']);
        add_action('save_post', [$this, 'clear_street_cache'], 10, 3);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_scripts']);
        add_action('admin_post_feu_einsatz_create_report', [$this, 'handle_create_report']);
        add_action('admin_post_feu_einsatz_update_report', [$this, 'handle_update_report']);
        add_action('admin_post_feu_einsatz_duplicate_report', [$this, 'handle_duplicate_report']);
        add_action('admin_post_feu_einsatz_keywords_migrate', [$this, 'handle_keywords_migrate']);
        add_action('admin_post_feu_einsatz_keywords_rollback', [$this, 'handle_keywords_rollback']);
        add_action('admin_post_feu_einsatz_accept_migration', [$this, 'handle_accept_migration']);
        add_action('admin_post_feu_einsatz_post_migration', [$this, 'handle_post_migration_action']);
        add_action('admin_post_feu_einsatz_generate_map_image_now', [$this, 'handle_generate_map_image_now']);
        add_action('admin_post_feu_einsatz_delete_map_image', [$this, 'handle_delete_map_image']);
        add_action('admin_post_feu_einsatz_save_mannschaft_source', [$this, 'handle_mannschaft_source_save']);
        add_action('admin_post_feu_einsatz_sync_mannschaft_participants', [$this, 'handle_mannschaft_participant_sync']);
        add_action('admin_post_feu_einsatz_connect_mannschaft_profile', [$this, 'handle_mannschaft_profile_connection']);
        add_action('admin_post_feu_einsatz_disconnect_mannschaft_profile', [$this, 'handle_mannschaft_profile_disconnect']);
        add_action('admin_post_feu_einsatz_allow_mannschaft_profile', [$this, 'handle_mannschaft_profile_allow']);
        add_action('admin_post_feu_einsatz_merge_participant_profiles', [$this, 'handle_mannschaft_profile_merge']);
        add_action('admin_post_feu_einsatz_share_image',              [$this->report_share, 'handle_share_image_download']);
        add_action('admin_post_feu_einsatz_share_image_public',         [$this->report_share, 'handle_public_share_image_request']);
        add_action('admin_post_nopriv_feu_einsatz_share_image_public',  [$this->report_share, 'handle_public_share_image_request']);
        add_action('wp_ajax_feu_einsatz_share_image_public',            [$this->report_share, 'handle_public_share_image_request']);
        add_action('wp_ajax_nopriv_feu_einsatz_share_image_public',     [$this->report_share, 'handle_public_share_image_request']);
        add_action('add_meta_boxes', [$this, 'add_meta_boxes'], 10, 2);
        add_action('save_post', [$this, 'save_post_data'], 10, 3);
        add_action('post_updated', [$this, 'on_einsatz_updated'], 10, 1);
        add_action('save_post', [$this, 'on_einsatz_updated'], 20, 1);
        add_action('trashed_post', [$this, 'invalidate_statistics_cache_for_post']);
        add_action('before_delete_post', [$this, 'invalidate_statistics_cache_for_post']);
        add_action('trashed_post',      [$this->report_logger, 'log_trashed_report']);
        add_action('before_delete_post', [$this->report_logger, 'log_deleted_report']);
        add_filter('manage_post_posts_columns', [$this, 'add_custom_columns']);
        add_action('manage_post_posts_custom_column', [$this, 'render_custom_columns'], 10, 2);
        add_filter('manage_einsatzbericht_posts_columns', [$this, 'add_custom_columns']);
        add_action('manage_einsatzbericht_posts_custom_column', [$this, 'render_custom_columns'], 10, 2);
        add_filter('get_edit_post_link', [$this, 'filter_edit_post_link'], 10, 3);
        add_filter('parent_file', [$this, 'filter_admin_parent_file']);
        add_filter('submenu_file', [$this, 'filter_admin_submenu_file']);
        add_action('pre_get_posts', [$this, 'filter_admin_post_list']);
        add_filter('posts_clauses', [$this, 'filter_report_list_query_clauses'], 10, 2);
        add_action('wp_ajax_feu_einsatz_generate_map_image', [$this, 'ajax_generate_map_image']);
        add_action('wp_ajax_feu_einsatz_preview_street_highlight', [$this, 'ajax_preview_street_highlight']);
        add_action('wp_ajax_feu_einsatz_review_report_url', [$this, 'ajax_review_report_url']);
        add_action('wp_ajax_feu_einsatz_validate_recovery_gallery', [$this, 'ajax_validate_recovery_gallery']);
        add_action('feu_einsatz_reports_restored', [$this, 'queue_restored_report_maps']);
        add_action(self::GENERATED_MAP_BACKGROUND_HOOK, [$this, 'handle_background_map_preview_generation']);
        add_action('feu_einsatz_background_geocode', [$this, 'handle_background_geocode']);
        add_action(
            FEU_Einsatz_Image_Protection::BACKGROUND_HOOK,
            ['FEU_Einsatz_Image_Protection', 'handle_background_generation'],
            10,
            2
        );
        add_action('admin_post_feu_einsatz_schnelleingabe', [$this->schnelleingabe, 'handle_post']);
        add_action('admin_enqueue_scripts',                 [$this->schnelleingabe, 'enqueue_assets']);
        add_action('wp_dashboard_setup', [$this, 'register_wp_dashboard_widgets']);
    }

    public function redirect_to_first_setup(): void {
        if (1 !== (int) get_option('feu_einsatz_setup_redirect_pending', 0)
            || !current_user_can('manage_options')
            || wp_doing_ajax()
            || wp_doing_cron()
            || 'GET' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
            return;
        }
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ('feuer-einsatzberichte' === $page) {
            delete_option('feu_einsatz_setup_redirect_pending');
            return;
        }
        delete_option('feu_einsatz_setup_redirect_pending');
        wp_safe_redirect(admin_url('admin.php?page=feuer-einsatzberichte'));
        exit;
    }

    public function redirect_legacy_report_list(): void {
        if (
            'edit.php' !== ($GLOBALS['pagenow'] ?? '')
            || 'GET' !== ($_SERVER['REQUEST_METHOD'] ?? 'GET')
            || '1' !== (isset($_GET['feu_einsatz_filter']) ? sanitize_text_field(wp_unslash($_GET['feu_einsatz_filter'])) : '')
            || !current_user_can('edit_posts')
            || !self::current_user_can_access_plugin_section('reports')
        ) {
            return;
        }

        $args = ['page' => 'feu-einsatz-berichte'];
        if (isset($_GET['s'])) {
            $args['report_search'] = sanitize_text_field(wp_unslash($_GET['s']));
        }
        if (isset($_GET['post_status'])) {
            $args['report_status'] = sanitize_key(wp_unslash($_GET['post_status']));
        }
        if (isset($_GET['paged'])) {
            $args['report_page'] = max(1, absint(wp_unslash($_GET['paged'])));
        }
        foreach (['feu_einsatz_street', 'feu_einsatz_city'] as $key) {
            if (isset($_GET[$key])) {
                $args[$key] = sanitize_text_field(wp_unslash($_GET[$key]));
            }
        }
        if (isset($_GET['feu_einsatz_postcode'])) {
            $args['feu_einsatz_postcode'] = preg_replace('/\D+/', '', (string) wp_unslash($_GET['feu_einsatz_postcode']));
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    private function is_plugin_admin_screen_context(string $hook = ''): bool {
        $hook = (string) $hook;

        if (
            false !== strpos($hook, 'feuer-einsatzberichte')
            || false !== strpos($hook, 'feu-einsatz-')
        ) {
            return true;
        }

        if ('edit.php' === $hook) {
            $is_report_list_screen = isset($_GET['feu_einsatz_filter'])
                && '1' === sanitize_text_field(wp_unslash($_GET['feu_einsatz_filter']));

            if ($is_report_list_screen) {
                return true;
            }
        }

        return false;
    }

    private function should_load_plugin_dashboard_ui(string $hook = ''): bool {
        $hook = (string) $hook;

        if ('index.php' !== $hook && 'dashboard' !== $hook) {
            return false;
        }

        return self::current_user_can_access_plugin_section('dashboard')
            || self::current_user_can_access_plugin_section('quick_entry')
            || self::current_user_can_access_plugin_section('statistics');
    }

    private function should_use_modern_shell(string $hook = '', ?WP_Screen $screen = null): bool {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $hook = (string) $hook;
        $screen_base = $screen ? (string) $screen->base : '';

        if ($this->should_load_plugin_dashboard_ui($hook) || $this->should_load_plugin_dashboard_ui($screen_base)) {
            return true;
        }

        $modern_pages = [
            'feuer-einsatzberichte',
            'feu-einsatz-statistiken',
            'feu-einsatz-teilnehmer',
            'feu-einsatz-einstellungen',
            'feu-einsatz-archive',
            'feu-einsatz-logs',
            'feu-einsatz-neuer-bericht',
            'feu-einsatz-berichte',
            'feu-einsatz-bericht-bearbeiten',
            'feu-einsatz-schnelleingabe',
        ];

        return in_array($page, $modern_pages, true);
    }

    public function filter_admin_body_class($classes) {
        $classes = trim((string) $classes);
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $hook = $screen ? (string) $screen->id : '';
        $screen_base = $screen ? (string) $screen->base : '';

        if ($this->is_plugin_admin_screen_context($hook) || $this->should_load_plugin_dashboard_ui($hook) || $this->should_load_plugin_dashboard_ui($screen_base)) {
            $classes .= ' feu-admin-ui';
        }

        if ($this->should_use_modern_shell($hook, $screen)) {
            $classes .= ' feu-admin-ui--modern-shell';
        }

        if (false !== strpos($page, 'feu-einsatz-neuer-bericht') || false !== strpos($page, 'feu-einsatz-bericht-bearbeiten')) {
            $classes .= ' feu-apple-workspace';
        }

        if (false !== strpos($page, 'feu-einsatz-einstellungen')) {
            $classes .= ' feu-apple-settings';
        }

        if ('' !== $page && 0 === strpos($page, 'feu-')) {
            $classes .= ' feu-admin-ui--' . sanitize_html_class($page);
        }

        if ($this->should_load_plugin_dashboard_ui($hook) || $this->should_load_plugin_dashboard_ui($screen_base)) {
            $classes .= ' feu-admin-ui--dashboard';
        }

        return trim($classes);
    }


    // Rueckwaertskompatible Share-Weiterleitung fuer Templates.

    public function get_single_share_box_data($post, array $context = []) {
        // Delegiere an class-public.php (unverändert) oder report_share je nach Kontext
        // Diese Methode existiert in class-public.php; hier nur fuer den Admin-Kontext.
        if (!($post instanceof WP_Post)) {
            return [];
        }
        return $this->report_share->build_admin_share_box_data($post);
    }

    // в”Ђв”Ђ Rückwärts-Kompatibilität: Logger-Forwards в”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђ

    public function log_trashed_report($post_id) {
        $this->report_logger->log_trashed_report((int) $post_id);
    }

    public function log_deleted_report($post_id) {
        $this->report_logger->log_deleted_report((int) $post_id);
    }

    private function get_report_log_payload($post_id) {
        return $this->report_logger->get_payload((int) $post_id);
    }

    private function get_report_log_change_set($before, $after) {
        return $this->report_logger->get_change_set(
            is_array($before) ? $before : [],
            is_array($after)  ? $after  : []
        );
    }

    // в”Ђв”Ђ Rückwärts-Kompatibilität: Share-Forwards в”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђв”Ђ

    public function handle_share_image_download() {
        $this->report_share->handle_share_image_download();
    }

    public function handle_public_share_image_request() {
        $this->report_share->handle_public_share_image_request();
    }

    public function invalidate_share_card_cache($post_id) {
        $this->report_share->invalidate_share_card_cache((int) $post_id);
    }

    public function handle_background_geocode(int $post_id): void {
        $post_id = absint($post_id);

        if (!$post_id) {
            return;
        }

        $strasse = trim((string) get_post_meta($post_id, '_feu_einsatz_strasse', true));
        $hausnummer = trim((string) get_post_meta($post_id, '_feu_einsatz_hausnummer', true));
        $plz = trim((string) get_post_meta($post_id, '_feu_einsatz_plz', true));
        $stadt = trim((string) get_post_meta($post_id, '_feu_einsatz_stadt', true));

        if ('' === $strasse) {
            return;
        }

        $lat = $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_latitude', true), 'lat');
        $lng = $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_longitude', true), 'lng');

        if (!is_numeric($lat) || !is_numeric($lng)) {
            $this->get_and_save_coordinates($post_id, $strasse, $plz, $stadt, $hausnummer);
            $lat = $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_latitude', true), 'lat');
            $lng = $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_longitude', true), 'lng');
        }

        if (
            (int) get_option('feu_einsatz_auto_map_image', 1)
            && !wp_next_scheduled(self::GENERATED_MAP_BACKGROUND_HOOK, [$post_id])
            && !get_post_meta($post_id, self::GENERATED_MAP_QUEUE_META, true)
        ) {
            $this->maybe_queue_generated_map_preview_generation(
                $post_id,
                $strasse,
                $plz,
                $stadt,
                true,
                $this->get_generated_map_generation_delay_seconds(),
                'background_geocode'
            );
        }
    }

    public function invalidate_all_share_card_caches() {
        $this->report_share->invalidate_all_share_card_caches();
    }

    public function on_einsatz_updated($post_id): void {
        $post_id = absint($post_id);

        if (!$post_id || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        if ('1' !== get_post_meta($post_id, '_feu_einsatz_einsatzbericht', true)) {
            return;
        }

        $this->report_share->invalidate_share_card_cache($post_id);
        $this->report_share->queue_share_card_generation($post_id);
        $this->db->invalidate_statistics_dashboard_cache();
    }

    public function invalidate_statistics_cache_for_post($post_id): void {
        $post_id = absint($post_id);

        if ($post_id && '1' === get_post_meta($post_id, '_feu_einsatz_einsatzbericht', true)) {
            $this->db->invalidate_statistics_dashboard_cache();
        }
    }

    private function build_admin_share_box_data($post) {
        if (!($post instanceof WP_Post)) { return []; }
        return $this->report_share->build_admin_share_box_data($post);
    }

    private function get_generated_map_date_segments($post_id) {
        $post_id = absint($post_id);
        $event_date = trim((string) get_post_meta($post_id, '_feu_einsatz_datum', true));

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $event_date, $matches)) {
            return [$matches[1], $matches[2]];
        }

        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $event_date, $matches)) {
            return [$matches[3], $matches[2]];
        }

        $current_datetime = current_datetime();

        return [$current_datetime->format('Y'), $current_datetime->format('m')];
    }

    private function get_generated_map_upload_subdir($post_id) {
        [$year, $month] = $this->get_generated_map_date_segments($post_id);

        return '/feuer-einsatzberichte/' . $year . '/' . $month;
    }

    private function get_generated_map_storage_paths($post_id) {
        $upload_dir = wp_upload_dir();

        if (!empty($upload_dir['error'])) {
            return new WP_Error(
                'feu_einsatz_map_preview_upload_dir_failed',
                __('Der Upload-Ordner für die Kartenvorschau ist nicht verfügbar.', 'feuer-einsatzberichte')
            );
        }

        $subdir = ltrim($this->get_generated_map_upload_subdir($post_id), '/');

        return [
            'subdir' => '/' . $subdir,
            'dir' => trailingslashit($upload_dir['basedir']) . $subdir,
            'url' => trailingslashit($upload_dir['baseurl']) . str_replace('\\', '/', $subdir),
        ];
    }

    private function ensure_generated_map_public_access($base_dir) {
        $base_dir = rtrim((string) $base_dir, '/\\');

        if ('' === $base_dir) {
            return;
        }

        $public_root = $base_dir . DIRECTORY_SEPARATOR . 'feuer-einsatzberichte';

        if (!file_exists($public_root)) {
            wp_mkdir_p($public_root);
        }

        $index_file = $public_root . DIRECTORY_SEPARATOR . 'index.html';
        if (!file_exists($index_file)) {
            @file_put_contents($index_file, '');
        }

        $index_php_file = $public_root . DIRECTORY_SEPARATOR . 'index.php';
        if (!file_exists($index_php_file)) {
            @file_put_contents($index_php_file, "<?php\n// Silence is golden.\n");
        }
    }

    public function filter_generated_map_upload_dir($uploads) {
        if ('' === $this->generated_map_upload_subdir) {
            return $uploads;
        }

        if (!empty($uploads['basedir'])) {
            $this->ensure_generated_map_public_access($uploads['basedir']);
        }

        $subdir = '/' . ltrim($this->generated_map_upload_subdir, '/');
        $uploads['subdir'] = $subdir;
        $uploads['path'] = $uploads['basedir'] . $subdir;
        $uploads['url'] = $uploads['baseurl'] . $subdir;

        if (!file_exists($uploads['path'])) {
            wp_mkdir_p($uploads['path']);
        }

        return $uploads;
    }

    public function add_admin_menus() {
        if ('' === $this->get_first_accessible_plugin_admin_url()) {
            return;
        }

        $can_edit_posts = current_user_can('edit_posts');

        add_menu_page(
            __('Einsatzberichte', 'feuer-einsatzberichte'),
            __('Einsatzberichte', 'feuer-einsatzberichte'),
            'read',
            'feuer-einsatzberichte',
            [$this, 'render_dashboard'],
            'dashicons-megaphone',
            25
        );

        if (self::current_user_can_access_plugin_section('dashboard')) {
            add_submenu_page(
                'feuer-einsatzberichte',
                __('Dashboard', 'feuer-einsatzberichte'),
                __('Dashboard', 'feuer-einsatzberichte'),
                'read',
                'feuer-einsatzberichte',
                [$this, 'render_dashboard']
            );
        }

        if ($can_edit_posts && self::current_user_can_access_plugin_section('reports')) {
            add_submenu_page(
                'feuer-einsatzberichte',
                __('Alle Berichte', 'feuer-einsatzberichte'),
                __('Alle Berichte', 'feuer-einsatzberichte'),
                'edit_posts',
                'feu-einsatz-berichte',
                [$this, 'render_reports']
            );
        }

        if ($can_edit_posts && self::current_user_can_access_plugin_section('create_report')) {
            add_submenu_page(
                'feuer-einsatzberichte',
                __('Neuer Bericht', 'feuer-einsatzberichte'),
                __('Neuer Bericht', 'feuer-einsatzberichte'),
                'read',
                'feu-einsatz-neuer-bericht',
                [$this, 'render_create_report']
            );
        }

        if ($can_edit_posts && self::current_user_can_access_plugin_section('quick_entry')) {
            add_submenu_page(
                'feuer-einsatzberichte',
                __('Schnelleingabe', 'feuer-einsatzberichte'),
                __('Schnelleingabe', 'feuer-einsatzberichte'),
                'read',
                'feu-einsatz-schnelleingabe',
                [$this->schnelleingabe, 'render']
            );
        }

        if ($can_edit_posts && self::current_user_can_access_plugin_section('create_report')) {
            add_submenu_page(
                'feuer-einsatzberichte',
                __('Einsatzbericht bearbeiten', 'feuer-einsatzberichte'),
                __('Einsatzbericht bearbeiten', 'feuer-einsatzberichte'),
                'read',
                'feu-einsatz-bericht-bearbeiten',
                [$this, 'render_edit_report']
            );
        }

        if (self::current_user_can_access_plugin_section('participants')) {
            add_submenu_page(
                'feuer-einsatzberichte',
                __('Mannschaft', 'feuer-einsatzberichte'),
                __('Mannschaft', 'feuer-einsatzberichte'),
                'read',
                'feu-einsatz-teilnehmer',
                [$this, 'render_participants']
            );
        }

        if (self::current_user_can_access_plugin_section('statistics')) {
            add_submenu_page(
                'feuer-einsatzberichte',
                __('Statistiken', 'feuer-einsatzberichte'),
                __('Statistiken', 'feuer-einsatzberichte'),
                'read',
                'feu-einsatz-statistiken',
                [$this, 'render_statistics']
            );
        }

        if (self::current_user_can_access_plugin_section('settings')) {
            add_submenu_page(
                'feuer-einsatzberichte',
                __('Einstellungen', 'feuer-einsatzberichte'),
                __('Einstellungen', 'feuer-einsatzberichte'),
                'read',
                'feu-einsatz-einstellungen',
                [$this, 'render_settings']
            );
        }

        if (self::current_user_can_access_plugin_section('archives')) {
            add_submenu_page(
                'feuer-einsatzberichte',
                __('Archive', 'feuer-einsatzberichte'),
                __('Archive', 'feuer-einsatzberichte'),
                'read',
                'feu-einsatz-archive',
                [$this, 'render_archives']
            );
        }

        if (self::current_user_can_access_plugin_section('logs')) {
            add_submenu_page(
                'feuer-einsatzberichte',
                __('Logs', 'feuer-einsatzberichte'),
                __('Logs', 'feuer-einsatzberichte'),
                'read',
                'feu-einsatz-logs',
                [$this, 'render_logs']
            );
        }

        if (current_user_can('manage_options')) {
            $migration_completed = FEU_Einsatz_Migration_Overview::complete_verified_migration();
            if (!$migration_completed && FEU_Einsatz_Migration_Overview::status()['needs_attention']) {
                add_submenu_page(
                    'feuer-einsatzberichte',
                    __('Datenmigration', 'feuer-einsatzberichte'),
                    __('Datenmigration', 'feuer-einsatzberichte'),
                    'manage_options',
                    'feu-einsatz-datenmigration',
                    [$this, 'render_migration_overview']
                );
            }
        }
    }

    public function register_wp_dashboard_widgets(): void {
        if (!is_admin() || !current_user_can('read')) {
            return;
        }

        if (self::current_user_can_access_plugin_section('quick_entry') && current_user_can('edit_posts')) {
            wp_add_dashboard_widget(
                'feu_einsatz_dashboard_quick_entry',
                __('Schnelleingabe', 'feuer-einsatzberichte'),
                [$this->schnelleingabe, 'render_dashboard_widget']
            );
        }

        if (self::current_user_can_access_plugin_section('statistics')) {
            wp_add_dashboard_widget(
                'feu_einsatz_dashboard_statistics',
                __('Einsatz-Statistiken', 'feuer-einsatzberichte'),
                [$this, 'render_wp_dashboard_statistics_widget']
            );
        }

        if (self::current_user_can_access_plugin_section('create_report') && current_user_can('edit_posts')) {
            wp_add_dashboard_widget(
                'feu_einsatz_dashboard_map_queue',
                __('Kartenbild-Status', 'feuer-einsatzberichte'),
                [$this, 'render_wp_dashboard_map_queue_widget']
            );
        }

        if (self::current_user_can_access_plugin_section('reports') && current_user_can('edit_posts')) {
            wp_add_dashboard_widget(
                'feu_einsatz_dashboard_recent_reports',
                __('Letzte Einsatzberichte', 'feuer-einsatzberichte'),
                [$this, 'render_wp_dashboard_recent_reports_widget']
            );
        }

        $this->move_dashboard_widget_to_top('feu_einsatz_dashboard_quick_entry');
    }

    private function move_dashboard_widget_to_top(string $widget_id): void {
        global $wp_meta_boxes;

        if (
            empty($wp_meta_boxes['dashboard']['normal']['core'][$widget_id])
            && empty($wp_meta_boxes['dashboard']['side']['core'][$widget_id])
        ) {
            return;
        }

        foreach (['normal', 'side'] as $context) {
            if (empty($wp_meta_boxes['dashboard'][$context]['core'][$widget_id])) {
                continue;
            }

            $widget = [$widget_id => $wp_meta_boxes['dashboard'][$context]['core'][$widget_id]];
            unset($wp_meta_boxes['dashboard'][$context]['core'][$widget_id]);
            $wp_meta_boxes['dashboard'][$context]['core'] = $widget + $wp_meta_boxes['dashboard'][$context]['core'];
        }
    }

    public function print_wp_dashboard_widget_styles(): void {
        if (
            !self::current_user_can_access_plugin_section('quick_entry')
            && !self::current_user_can_access_plugin_section('statistics')
            && !self::current_user_can_access_plugin_section('reports')
        ) {
            return;
        }

        echo '<style>
            .feu-einsatz-dashboard-widget-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:12px;margin:0}
            .feu-einsatz-dashboard-stat{padding:14px;border:1px solid #d8e0ec;border-radius:14px;background:#fff}
            .feu-einsatz-dashboard-stat strong{display:block;font-size:22px;line-height:1.1;margin-bottom:4px}
            .feu-einsatz-dashboard-stat span{color:#475569;font-size:12px;font-weight:600}
            .feu-einsatz-dashboard-widget-links{display:flex;flex-wrap:wrap;gap:10px;margin-top:14px}
            .feu-einsatz-dashboard-recent-list{display:grid;gap:12px;margin:0}
            .feu-einsatz-dashboard-recent-item{padding:14px;border:1px solid #d8e0ec;border-radius:14px;background:#fff}
            .feu-einsatz-dashboard-recent-top{display:flex;justify-content:space-between;gap:12px;align-items:flex-start}
            .feu-einsatz-dashboard-recent-title{font-weight:700;color:#0f172a;text-decoration:none}
            .feu-einsatz-dashboard-recent-meta{margin-top:6px;color:#475569;font-size:13px}
            .feu-einsatz-dashboard-recent-actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
            .feu-einsatz-dashboard-widget-note{color:#475569;margin:0 0 12px}
            .feu-einsatz-dashboard-mapqueue-list{display:grid;gap:8px;margin:0}
            .feu-einsatz-dashboard-mapqueue-item{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:10px 12px;padding:10px 12px;border:1px solid #d8e0ec;border-radius:10px;background:#fff;align-items:start}
            .feu-einsatz-dashboard-mapqueue-main{min-width:0}
            .feu-einsatz-dashboard-mapqueue-head{display:flex;align-items:center;gap:8px;min-width:0}
            .feu-einsatz-dashboard-mapqueue-title{font-weight:700;color:#0f172a;text-decoration:none;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
            .feu-einsatz-dashboard-mapqueue-meta{margin-top:4px;color:#475569;font-size:12px;line-height:1.45}
            .feu-einsatz-dashboard-mapqueue-status{display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:700}
            .feu-einsatz-dashboard-mapqueue-status--geocode{background:#eefafe;color:#0f7490}
            .feu-einsatz-dashboard-mapqueue-status--map{background:#eff6ff;color:#1d4ed8}
            .feu-einsatz-dashboard-mapqueue-status--queued{background:#eff6ff;color:#1d4ed8}
            .feu-einsatz-dashboard-mapqueue-status--processing{background:#fff7ed;color:#c2410c}
            .feu-einsatz-dashboard-mapqueue-status--error{background:#fef2f2;color:#b91c1c}
            .feu-einsatz-dashboard-mapqueue-actions{display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end;align-self:center}
            .feu-einsatz-dashboard-mapqueue-count{display:inline-flex;align-items:center;justify-content:center;min-width:22px;height:22px;padding:0 8px;border-radius:999px;background:#e5edf8;color:#123b67;font-size:12px;font-weight:700}
            .feu-einsatz-dashboard-inline-form{display:inline-flex}
            @media (max-width: 782px){.feu-einsatz-dashboard-mapqueue-item{grid-template-columns:1fr}.feu-einsatz-dashboard-mapqueue-actions{justify-content:flex-start}}
        </style>';
    }

    public function hide_internal_admin_page_links() {
        if (!current_user_can('edit_posts') || !self::current_user_can_access_plugin_section('create_report')) {
            return;
        }

        echo '<style>#adminmenu a[href="admin.php?page=feu-einsatz-bericht-bearbeiten"]{display:none !important;}</style>';
    }

    public function filter_admin_post_list($query) {
        if (!is_admin() || !$query->is_main_query()) {
            return;
        }

        $feu_einsatz_filter = isset($_GET['feu_einsatz_filter']) ? sanitize_text_field(wp_unslash($_GET['feu_einsatz_filter'])) : '';

        if ('1' === $feu_einsatz_filter) {
            $query->set('post_type', FEU_Einsatz_Report_Post_Type::readable_post_types());
            $meta_query = [
                [
                    'key' => '_feu_einsatz_einsatzbericht',
                    'value' => '1',
                    'compare' => '=',
                ],
            ];

            $street_filter = isset($_GET['feu_einsatz_street'])
                ? sanitize_text_field(wp_unslash($_GET['feu_einsatz_street']))
                : '';
            $postcode_filter = isset($_GET['feu_einsatz_postcode'])
                ? preg_replace('/\D+/', '', (string) wp_unslash($_GET['feu_einsatz_postcode']))
                : '';
            $city_filter = isset($_GET['feu_einsatz_city'])
                ? sanitize_text_field(wp_unslash($_GET['feu_einsatz_city']))
                : '';

            if ('' !== trim($street_filter)) {
                $meta_query[] = [
                    'key' => '_feu_einsatz_strasse',
                    'value' => trim($street_filter),
                    'compare' => '=',
                ];
            }

            if ('' !== $postcode_filter) {
                $meta_query[] = [
                    'key' => '_feu_einsatz_plz',
                    'value' => $postcode_filter,
                    'compare' => '=',
                ];
            }

            if ('' !== trim($city_filter)) {
                $meta_query[] = [
                    'key' => '_feu_einsatz_stadt',
                    'value' => trim($city_filter),
                    'compare' => '=',
                ];
            }

            if (count($meta_query) > 1) {
                $meta_query['relation'] = 'AND';
            }

            $query->set('meta_query', $meta_query);
        }
    }

    public function hide_generated_maps_from_media_library($query): void {
        if (
            !is_admin()
            || !$query instanceof WP_Query
            || !$query->is_main_query()
            || 'attachment' !== $query->get('post_type')
        ) {
            return;
        }

        $query->set(
            'meta_query',
            $this->exclude_generated_maps_from_media_query([
                'meta_query' => $query->get('meta_query'),
            ])['meta_query']
        );
    }

    public function exclude_generated_maps_from_media_query($query_args): array {
        $query_args = is_array($query_args) ? $query_args : [];
        $existing_meta_query = isset($query_args['meta_query']) && is_array($query_args['meta_query'])
            ? $query_args['meta_query']
            : [];
        $generated_map_exclusion = [
            'relation' => 'OR',
            [
                'key' => self::GENERATED_MAP_ATTACHMENT_META,
                'compare' => 'NOT EXISTS',
            ],
            [
                'key' => self::GENERATED_MAP_ATTACHMENT_META,
                'value' => '1',
                'compare' => '!=',
            ],
        ];

        if (empty($existing_meta_query)) {
            $query_args['meta_query'] = $generated_map_exclusion;
        } else {
            $query_args['meta_query'] = [
                'relation' => 'AND',
                $existing_meta_query,
                $generated_map_exclusion,
            ];
        }

        return $query_args;
    }

    public function filter_report_list_query_clauses($clauses, $query) {
        if ('1' !== (string) $query->get('feu_einsatz_report_list')) {
            return $clauses;
        }

        global $wpdb;

        $event_date_alias = 'feu_report_event_date';
        if (false === strpos((string) $clauses['join'], $event_date_alias)) {
            $clauses['join'] .= " LEFT JOIN (
                SELECT post_id, MAX(meta_value) AS meta_value
                FROM {$wpdb->postmeta}
                WHERE meta_key = '_feu_einsatz_datum'
                GROUP BY post_id
            ) AS {$event_date_alias} ON ({$wpdb->posts}.ID = {$event_date_alias}.post_id)";
        }

        $event_date_sql = $this->get_report_list_event_date_sql($event_date_alias . '.meta_value', $wpdb->posts . '.post_date');
        $date_from = (string) $query->get('feu_einsatz_date_from');
        $date_to = (string) $query->get('feu_einsatz_date_to');

        if ('' !== $date_from) {
            $prepared_date_from = $wpdb->prepare('%s', $date_from);
            $clauses['where'] .= " AND ({$event_date_sql}) >= {$prepared_date_from}";
        }
        if ('' !== $date_to) {
            $prepared_date_to = $wpdb->prepare('%s', $date_to);
            $clauses['where'] .= " AND ({$event_date_sql}) <= {$prepared_date_to}";
        }

        $direction = 'ASC' === strtoupper((string) $query->get('feu_einsatz_date_order')) ? 'ASC' : 'DESC';
        $clauses['orderby'] = "{$event_date_sql} {$direction}, {$wpdb->posts}.post_date {$direction}, {$wpdb->posts}.ID {$direction}";

        return $clauses;
    }

    private function get_report_list_event_date_sql(string $metadata_field, string $post_date_field): string {
        return "COALESCE(DATE(CASE
            WHEN {$metadata_field} REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' THEN {$metadata_field}
            WHEN {$metadata_field} REGEXP '^[0-9]{2}[.][0-9]{2}[.][0-9]{4}$'
                THEN CONCAT(SUBSTR({$metadata_field}, 7, 4), '-', SUBSTR({$metadata_field}, 4, 2), '-', SUBSTR({$metadata_field}, 1, 2))
            ELSE NULL
        END), DATE({$post_date_field}))";
    }

    public function guard_report_post_type_screen($screen): void {
        if (!($screen instanceof WP_Screen) || FEU_Einsatz_Report_Post_Type::POST_TYPE !== $screen->post_type) {
            return;
        }

        $section = 'edit' === $screen->base ? 'reports' : 'create_report';
        if (!self::current_user_can_access_plugin_section($section) || !current_user_can('edit_posts')) {
            wp_die(esc_html__('Keine Berechtigung für Einsatzberichte.', 'feuer-einsatzberichte'), '', ['response' => 403]);
        }
    }

    public function clear_street_cache($post_id, $post, $update) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (wp_is_post_revision($post_id)) {
            return;
        }

        if (!FEU_Einsatz_Report_Post_Type::is_marked_report($post)) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        if (!$this->has_address_changed_from_request($post_id)) {
            return;
        }

        FEU_Einsatz_Street_Cache::clear_post_cache($post_id);
    }

    private function has_address_changed_from_request($post_id) {
        foreach (['strasse', 'plz', 'stadt'] as $field) {
            $request_key = 'feu_einsatz_' . $field;

            if (!isset($_POST[$request_key])) {
                continue;
            }

            $submitted_value = sanitize_text_field(wp_unslash($_POST[$request_key]));
            $current_value = (string) get_post_meta($post_id, '_feu_einsatz_' . $field, true);

            if (trim($submitted_value) !== trim($current_value)) {
                return true;
            }
        }

        return false;
    }

    private function sanitize_coordinate_value($value, $type) {
        $value = trim((string) $value);

        if ('' === $value) {
            return '';
        }

        $value = str_replace(',', '.', $value);

        if (!is_numeric($value)) {
            return '';
        }

        $value = (float) $value;

        if ('lat' === $type && ($value < -90 || $value > 90)) {
            return '';
        }

        if ('lng' === $type && ($value < -180 || $value > 180)) {
            return '';
        }

        return (string) round($value, 6);
    }

    private function get_cached_coordinates($post_id) {
        $latitude = get_post_meta($post_id, '_feu_einsatz_latitude', true);
        $longitude = get_post_meta($post_id, '_feu_einsatz_longitude', true);

        if (is_numeric($latitude) && is_numeric($longitude)) {
            return [
                'lat' => (float) $latitude,
                'lng' => (float) $longitude,
            ];
        }

        $strasse = (string) get_post_meta($post_id, '_feu_einsatz_strasse', true);
        $hausnummer = (string) get_post_meta($post_id, '_feu_einsatz_hausnummer', true);
        $plz = (string) get_post_meta($post_id, '_feu_einsatz_plz', true);
        $stadt = (string) get_post_meta($post_id, '_feu_einsatz_stadt', true);

        if ('' !== trim($strasse)) {
            $remote_coordinates = $this->get_and_save_coordinates($post_id, $strasse, $plz, $stadt, $hausnummer);

            if ($remote_coordinates) {
                return $remote_coordinates;
            }
        }

        $geometry_payload = $this->get_map_preview_geometry($post_id);

        if (
            is_array($geometry_payload)
            && !empty($geometry_payload['center'])
            && isset($geometry_payload['center'][0], $geometry_payload['center'][1])
        ) {
            $latitude = (float) $geometry_payload['center'][0];
            $longitude = (float) $geometry_payload['center'][1];

            update_post_meta($post_id, '_feu_einsatz_latitude', (string) round($latitude, 6));
            update_post_meta($post_id, '_feu_einsatz_longitude', (string) round($longitude, 6));

            return [
                'lat' => $latitude,
                'lng' => $longitude,
            ];
        }

        return false;
    }


    public function enqueue_scripts($hook) {
        $is_plugin_screen = $this->is_plugin_admin_screen_context((string) $hook);
        $is_report_list_screen = 'edit.php' === $hook
            && isset($_GET['feu_einsatz_filter'])
            && '1' === sanitize_text_field(wp_unslash($_GET['feu_einsatz_filter']));
        $is_dashboard_widget_screen = $this->should_load_plugin_dashboard_ui((string) $hook);
        $is_statistics_screen = false !== strpos((string) $hook, 'feu-einsatz-statistiken');
        $is_settings_screen = false !== strpos((string) $hook, 'feu-einsatz-einstellungen');
        $is_report_editor_screen = false !== strpos((string) $hook, 'feu-einsatz-neuer-bericht') || false !== strpos((string) $hook, 'feu-einsatz-bericht-bearbeiten');

        if (!$is_plugin_screen && 'post.php' !== $hook && 'post-new.php' !== $hook && !$is_report_list_screen && !$is_dashboard_widget_screen) {
            return;
        }

        $admin_style_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/css/admin-style.css';
        $admin_modern_style_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/css/admin-modern.css';
        $admin_wordpress_style_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/css/admin-wordpress.css';
        $apple_workspace_style_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/css/apple-workspace.css';
        $apple_admin_system_style_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/css/apple-admin-system.css';
        $admin_script_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/js/admin-script.js';
        $apple_workspace_script_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/js/apple-workspace.js';
        $report_validation_script_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/js/report-create-validation.js';
        $chart_script_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/vendor/chartjs/chart.min.js';
        $tabler_style_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/vendor/tabler/css/tabler.min.css';
        $tabler_icons_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/vendor/tabler-icons/tabler-icons.min.css';
        $tabler_script_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/vendor/tabler/js/tabler.min.js';
        $admin_style_version = file_exists($admin_style_path) ? (string) filemtime($admin_style_path) : FEU_EINSATZ_VERSION;
        $admin_modern_style_version = file_exists($admin_modern_style_path) ? (string) filemtime($admin_modern_style_path) : FEU_EINSATZ_VERSION;
        $admin_wordpress_style_version = file_exists($admin_wordpress_style_path) ? (string) filemtime($admin_wordpress_style_path) : FEU_EINSATZ_VERSION;
        $apple_workspace_style_version = file_exists($apple_workspace_style_path) ? (string) filemtime($apple_workspace_style_path) : FEU_EINSATZ_VERSION;
        $apple_admin_system_style_version = file_exists($apple_admin_system_style_path) ? (string) filemtime($apple_admin_system_style_path) : FEU_EINSATZ_VERSION;
        $admin_script_version = file_exists($admin_script_path) ? (string) filemtime($admin_script_path) : FEU_EINSATZ_VERSION;
        $apple_workspace_script_version = file_exists($apple_workspace_script_path) ? (string) filemtime($apple_workspace_script_path) : FEU_EINSATZ_VERSION;
        $report_validation_script_version = file_exists($report_validation_script_path) ? (string) filemtime($report_validation_script_path) : FEU_EINSATZ_VERSION;
        $chart_script_version = file_exists($chart_script_path) ? (string) filemtime($chart_script_path) : FEU_EINSATZ_VERSION;
        $tabler_style_version = file_exists($tabler_style_path) ? (string) filemtime($tabler_style_path) : FEU_EINSATZ_VERSION;
        $tabler_icons_version = file_exists($tabler_icons_path) ? (string) filemtime($tabler_icons_path) : FEU_EINSATZ_VERSION;
        $tabler_script_version = file_exists($tabler_script_path) ? (string) filemtime($tabler_script_path) : FEU_EINSATZ_VERSION;

        if ($is_plugin_screen || $is_dashboard_widget_screen) {
            wp_enqueue_style(
                'feu-einsatz-admin-tabler',
                FEU_EINSATZ_PLUGIN_URL . 'assets/vendor/tabler/css/tabler.min.css',
                [],
                $tabler_style_version
            );

            wp_enqueue_style(
                'feu-einsatz-admin-tabler-icons',
                FEU_EINSATZ_PLUGIN_URL . 'assets/vendor/tabler-icons/tabler-icons.min.css',
                ['feu-einsatz-admin-tabler'],
                $tabler_icons_version
            );

            wp_enqueue_script(
                'feu-einsatz-admin-tabler',
                FEU_EINSATZ_PLUGIN_URL . 'assets/vendor/tabler/js/tabler.min.js',
                [],
                $tabler_script_version,
                true
            );
        }

        wp_enqueue_style(
            'feu-einsatz-admin-style',
            FEU_EINSATZ_PLUGIN_URL . 'assets/admin/css/admin-style.css',
            $is_plugin_screen || $is_dashboard_widget_screen ? ['feu-einsatz-admin-tabler', 'feu-einsatz-admin-tabler-icons'] : [],
            $admin_style_version
        );

        wp_enqueue_style(
            'feu-einsatz-admin-modern-style',
            FEU_EINSATZ_PLUGIN_URL . 'assets/admin/css/admin-modern.css',
            ['feu-einsatz-admin-style'],
            $admin_modern_style_version
        );

        wp_enqueue_style(
            'feu-einsatz-admin-wordpress-style',
            FEU_EINSATZ_PLUGIN_URL . 'assets/admin/css/admin-wordpress.css',
            ['feu-einsatz-admin-modern-style'],
            $admin_wordpress_style_version
        );

        if ($is_settings_screen || $is_report_editor_screen) {
            wp_enqueue_style(
                'feu-einsatz-apple-workspace',
                FEU_EINSATZ_PLUGIN_URL . 'assets/admin/css/apple-workspace.css',
                ['feu-einsatz-admin-wordpress-style'],
                $apple_workspace_style_version
            );
        }

        // This is deliberately last: it is the shared component system for all
        // plugin-owned admin screens and replaces the former mixed visual layers.
        wp_enqueue_style(
            'feu-einsatz-apple-admin-system',
            FEU_EINSATZ_PLUGIN_URL . 'assets/admin/css/apple-admin-system.css',
            $is_settings_screen || $is_report_editor_screen
                ? ['feu-einsatz-apple-workspace']
                : ['feu-einsatz-admin-wordpress-style'],
            $apple_admin_system_style_version
        );

        if (current_user_can('manage_options')
            && 1 === (int) get_option('feu_einsatz_setup_wizard_pending', 0)
            && (false !== strpos((string) $hook, 'feuer-einsatzberichte') || $is_settings_screen)) {
            $wizard_css = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/css/setup-wizard.css';
            $wizard_js = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/js/setup-wizard.js';
            wp_enqueue_style('feu-einsatz-setup-wizard', FEU_EINSATZ_PLUGIN_URL . 'assets/admin/css/setup-wizard.css', ['feu-einsatz-apple-admin-system'], (string) filemtime($wizard_css));
            wp_enqueue_media();
            wp_enqueue_script('feu-einsatz-setup-wizard', FEU_EINSATZ_PLUGIN_URL . 'assets/admin/js/setup-wizard.js', ['media-views'], (string) filemtime($wizard_js), true);
            wp_add_inline_script('feu-einsatz-setup-wizard', 'window.feuSetupWizardDefaultLogo = ' . wp_json_encode(FEU_EINSATZ_PLUGIN_URL . 'assets/images/ff-logo.png') . ';', 'before');
        }

        wp_enqueue_script(
            'feu-einsatz-admin-script',
            FEU_EINSATZ_PLUGIN_URL . 'assets/admin/js/admin-script.js',
            $is_report_editor_screen || 'post.php' === $hook || 'post-new.php' === $hook
                ? ['jquery', 'jquery-ui-datepicker', 'feu-einsatz-admin-leaflet']
                : ['jquery', 'jquery-ui-datepicker'],
            $admin_script_version,
            true
        );

        if (false !== strpos((string) $hook, 'feu-einsatz-berichte')) {
            $report_list_style = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/css/report-list.css';
            $report_list_script = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/js/report-map-review.js';
            wp_enqueue_style('feu-einsatz-report-list', FEU_EINSATZ_PLUGIN_URL . 'assets/admin/css/report-list.css', ['feu-einsatz-apple-admin-system'], (string) filemtime($report_list_style));
            wp_enqueue_script('feu-einsatz-report-map-review', FEU_EINSATZ_PLUGIN_URL . 'assets/admin/js/report-map-review.js', [], (string) filemtime($report_list_script), true);
        }

        if ($is_settings_screen || $is_report_editor_screen) {
            wp_enqueue_script(
                'feu-einsatz-apple-workspace',
                FEU_EINSATZ_PLUGIN_URL . 'assets/admin/js/apple-workspace.js',
                ['feu-einsatz-admin-script'],
                $apple_workspace_script_version,
                true
            );
        }

        wp_enqueue_script(
            'chart-js',
            FEU_EINSATZ_PLUGIN_URL . 'assets/vendor/chartjs/chart.min.js',
            [],
            $chart_script_version,
            true
        );

        if ($is_report_editor_screen) {
            $report_autofill_script_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/js/report-autofill.js';
            wp_enqueue_script(
                'feu-einsatz-report-autofill',
                FEU_EINSATZ_PLUGIN_URL . 'assets/admin/js/report-autofill.js',
                [],
                file_exists($report_autofill_script_path) ? (string) filemtime($report_autofill_script_path) : FEU_EINSATZ_VERSION,
                true
            );
            wp_enqueue_script(
                'feu-einsatz-report-create-validation',
                FEU_EINSATZ_PLUGIN_URL . 'assets/admin/js/report-create-validation.js',
                [],
                $report_validation_script_version,
                true
            );
            $report_recovery_script_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/js/report-draft-recovery.js';
            wp_enqueue_script(
                'feu-einsatz-report-draft-recovery',
                FEU_EINSATZ_PLUGIN_URL . 'assets/admin/js/report-draft-recovery.js',
                ['feu-einsatz-report-create-validation'],
                file_exists($report_recovery_script_path) ? (string) filemtime($report_recovery_script_path) : FEU_EINSATZ_VERSION,
                true
            );
            wp_add_inline_script(
                'feu-einsatz-report-draft-recovery',
                'window.feuEinsatzDraftRecovery = ' . wp_json_encode([
                    'ajaxUrl' => admin_url('admin-ajax.php'),
                    'nonce' => wp_create_nonce('feu_einsatz_validate_recovery_gallery'),
                    'strings' => [
                        'participant' => __('Mannschaftsmitglied %s konnte nicht wiederhergestellt werden.', 'feuer-einsatzberichte'),
                        'organization' => __('Organisation %s konnte nicht wiederhergestellt werden.', 'feuer-einsatzberichte'),
                        'category' => __('Einsatzstichwort %s konnte nicht wiederhergestellt werden. Bitte ein neues wählen.', 'feuer-einsatzberichte'),
                        'photo' => __('Foto-ID %s ist nicht mehr verfügbar.', 'feuer-einsatzberichte'),
                        'photoPreview' => __('Die Vorschau für Foto-ID %s konnte nicht geladen werden. Bitte das Foto prüfen.', 'feuer-einsatzberichte'),
                        'galleryUnchecked' => __('Die wiederhergestellten Fotos konnten nicht geprüft werden. Bitte die Fotogalerie vor dem Speichern kontrollieren.', 'feuer-einsatzberichte'),
                        'restoreFailed' => __('Einige Formulardaten konnten nicht wiederhergestellt werden. Bitte die Angaben vor dem Speichern kontrollieren.', 'feuer-einsatzberichte'),
                    ],
                ]) . ';',
                'before'
            );
            $report_review_script_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/js/report-prepublish-review.js';
            wp_enqueue_script(
                'feu-einsatz-report-prepublish-review',
                FEU_EINSATZ_PLUGIN_URL . 'assets/admin/js/report-prepublish-review.js',
                ['feu-einsatz-report-create-validation'],
                file_exists($report_review_script_path) ? (string) filemtime($report_review_script_path) : FEU_EINSATZ_VERSION,
                true
            );
            wp_add_inline_script(
                'feu-einsatz-report-prepublish-review',
                'window.feuEinsatzReportUrlReview = ' . wp_json_encode([
                    'ajaxUrl' => admin_url('admin-ajax.php'),
                    'nonce' => wp_create_nonce('feu_einsatz_review_report_url'),
                    'strings' => [
                        'checking' => __('URL wird geprüft …', 'feuer-einsatzberichte'),
                        'available' => __('Die endgültige URL wird beim Speichern von WordPress festgelegt. Doppelte Titel erhalten automatisch einen eindeutigen Zusatz.', 'feuer-einsatzberichte'),
                        'conflict' => __('WordPress ergänzt bei doppelten Titeln automatisch einen eindeutigen Zusatz zur URL.', 'feuer-einsatzberichte'),
                        'missingCategory' => __('Bitte ein ausgewähltes Einsatzstichwort als Hauptkategorie wählen.', 'feuer-einsatzberichte'),
                        'unavailable' => __('Die URL kann gerade nicht geprüft werden. Beim Veröffentlichen wird sie erneut geprüft.', 'feuer-einsatzberichte'),
                        'legacy' => __('Die URL dieses älteren Berichts wird beim Speichern festgelegt.', 'feuer-einsatzberichte'),
                    ],
                ]) . ';',
                'before'
            );
            wp_add_inline_script(
                'feu-einsatz-report-create-validation',
                'window.feuEinsatzReportValidation = ' . wp_json_encode([
                    'strings' => [
                        'street' => __('Straße', 'feuer-einsatzberichte'),
                        'streetRequired' => __('Bitte gib eine Straße an.', 'feuer-einsatzberichte'),
                        'houseNumber' => __('Hausnummer', 'feuer-einsatzberichte'),
                        'houseNumberRequired' => __('Für Abschnitt oder Radius bitte eine Hausnummer eingeben oder genaue Koordinaten wählen.', 'feuer-einsatzberichte'),
                        'postcode' => __('PLZ', 'feuer-einsatzberichte'),
                        'postcodeInvalid' => __('Bitte gib eine fuenfstellige PLZ an.', 'feuer-einsatzberichte'),
                        'city' => __('Stadt', 'feuer-einsatzberichte'),
                        'cityRequired' => __('Bitte gib eine Stadt an.', 'feuer-einsatzberichte'),
                        'latitude' => __('Breitengrad', 'feuer-einsatzberichte'),
                        'latitudeInvalid' => __('Bitte einen gültigen Breitengrad von -90 bis 90 eingeben.', 'feuer-einsatzberichte'),
                        'longitude' => __('Längengrad', 'feuer-einsatzberichte'),
                        'longitudeInvalid' => __('Bitte einen gültigen Längengrad von -180 bis 180 eingeben.', 'feuer-einsatzberichte'),
                        'date' => __('Datum', 'feuer-einsatzberichte'),
                        'dateInvalid' => __('Bitte gib ein gueltiges Datum im Format TT.MM.JJJJ an.', 'feuer-einsatzberichte'),
                        'time' => __('Uhrzeit', 'feuer-einsatzberichte'),
                        'timeInvalid' => __('Bitte gib eine Uhrzeit im Format HH:MM an.', 'feuer-einsatzberichte'),
                        'categoriesLabel' => __('Einsatzstichworte', 'feuer-einsatzberichte'),
                        'categoryRequired' => __('Bitte wähle mindestens ein Einsatzstichwort aus.', 'feuer-einsatzberichte'),
                        'primaryCategoryLabel' => __('Hauptkategorie für die URL', 'feuer-einsatzberichte'),
                        'primaryCategoryRequired' => __('Bitte eines der ausgewählten Einsatzstichworte als Hauptkategorie wählen.', 'feuer-einsatzberichte'),
                    ],
                ]) . ';',
                'before'
            );
        }

        if (false !== strpos((string) $hook, 'feu-einsatz-archive')) {
            $archive_picker_script_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/admin/js/archive-file-picker.js';
            wp_enqueue_script(
                'feu-einsatz-archive-file-picker',
                FEU_EINSATZ_PLUGIN_URL . 'assets/admin/js/archive-file-picker.js',
                [],
                file_exists($archive_picker_script_path) ? (string) filemtime($archive_picker_script_path) : FEU_EINSATZ_VERSION,
                true
            );
        }

        if (
            $is_statistics_screen
            || $is_settings_screen
            || false !== strpos((string) $hook, 'feu-einsatz-neuer-bericht')
            || false !== strpos((string) $hook, 'feu-einsatz-bericht-bearbeiten')
            || 'post.php' === $hook
            || 'post-new.php' === $hook
        ) {
            $leaflet_style_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/vendor/leaflet/leaflet.css';
            $leaflet_script_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/vendor/leaflet/leaflet.js';
            $leaflet_style_version = file_exists($leaflet_style_path) ? (string) filemtime($leaflet_style_path) : FEU_EINSATZ_VERSION;
            $leaflet_script_version = file_exists($leaflet_script_path) ? (string) filemtime($leaflet_script_path) : FEU_EINSATZ_VERSION;

            wp_enqueue_style(
                'feu-einsatz-admin-leaflet',
                FEU_EINSATZ_PLUGIN_URL . 'assets/vendor/leaflet/leaflet.css',
                [],
                $leaflet_style_version
            );

            wp_enqueue_script(
                'feu-einsatz-admin-leaflet',
                FEU_EINSATZ_PLUGIN_URL . 'assets/vendor/leaflet/leaflet.js',
                [],
                $leaflet_script_version,
                true
            );
        }

        if ('post.php' === $hook || 'post-new.php' === $hook || false !== strpos((string) $hook, 'feu-einsatz-einstellungen') || false !== strpos((string) $hook, 'feu-einsatz-neuer-bericht') || false !== strpos((string) $hook, 'feu-einsatz-bericht-bearbeiten')) {
            wp_enqueue_media();
        }

        wp_localize_script('feu-einsatz-admin-script', 'feu_einsatz_ajax', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'admin_post_url' => admin_url('admin-post.php'),
            'nonce' => wp_create_nonce('feu_einsatz_ajax_nonce'),
            'street_suggestions' => FEU_Einsatz_Template_Helpers::get_street_suggestions(),
            'street_suggestion_records' => FEU_Einsatz_Template_Helpers::get_street_suggestion_records(),
            'strings' => [
                'confirm_delete' => __('Sind Sie sicher?', 'feuer-einsatzberichte'),
                'error' => __('Ein Fehler ist aufgetreten', 'feuer-einsatzberichte'),
                'success' => __('Erfolgreich gespeichert', 'feuer-einsatzberichte'),
            ],
        ]);
    }

    public function add_meta_boxes($post_type, $post) {
        if (!in_array($post_type, FEU_Einsatz_Report_Post_Type::readable_post_types(), true) || !$this->is_einsatzbericht_context($post)) {
            return;
        }

        add_meta_box(
            'feu_einsatz_einsatz_details',
            __('Einsatzdetails', 'feuer-einsatzberichte'),
            [$this, 'render_einsatz_details_meta_box'],
            $post_type,
            'normal',
            'high'
        );

        add_meta_box(
            'feu_einsatz_teilnehmer',
            __('Mannschaft & Kräfte vor Ort', 'feuer-einsatzberichte'),
            [$this, 'render_teilnehmer_meta_box'],
            $post_type,
            'normal',
            'high'
        );
    }

    private function is_einsatzbericht_context($post = null) {
        $requested_type = isset($_GET['feu_einsatz_einsatzbericht']) ? sanitize_text_field(wp_unslash($_GET['feu_einsatz_einsatzbericht'])) : '';

        if ('1' === $requested_type) {
            return true;
        }

        if ($post instanceof WP_Post && !empty($post->ID)) {
            return '1' === get_post_meta($post->ID, '_feu_einsatz_einsatzbericht', true);
        }

        return false;
    }

    public function render_einsatz_details_meta_box($post) {
        include FEU_EINSATZ_PLUGIN_DIR . 'templates/admin/meta-box-details.php';
    }

    public function render_teilnehmer_meta_box($post) {
        include FEU_EINSATZ_PLUGIN_DIR . 'templates/admin/meta-box-teilnehmer.php';
    }

    public function save_post_data($post_id, $post, $update) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (wp_is_post_revision($post_id)) {
            return;
        }

        if (!FEU_Einsatz_Report_Post_Type::is_marked_report($post)) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        if (!isset($_POST['feu_einsatz_meta_box_nonce'])) {
            return;
        }

        $nonce = sanitize_text_field(wp_unslash($_POST['feu_einsatz_meta_box_nonce']));
        if (!wp_verify_nonce($nonce, 'feu_einsatz_save_post_data')) {
            return;
        }

        $is_einsatzbericht = isset($_POST['feu_einsatz_is_einsatzbericht']) && '1' === sanitize_text_field(wp_unslash($_POST['feu_einsatz_is_einsatzbericht']));

        if (!$is_einsatzbericht) {
            delete_post_meta($post_id, '_feu_einsatz_einsatzbericht');
            delete_post_meta($post_id, '_feu_einsatz_teilnehmer');
            delete_post_meta($post_id, '_feu_einsatz_organisationen');
            delete_post_meta($post_id, '_feu_einsatz_gallery');
            delete_post_meta($post_id, '_feu_einsatz_comments_enabled');
            $this->clear_generated_map_queue($post_id, true);
            $this->clear_background_geocode_schedule($post_id);
            $this->clear_generated_map_publish_hold($post_id);
            $this->cleanup_previous_generated_map_thumbnail($post_id);
            $this->cleanup_generated_map_preview_file($post_id);
            delete_post_meta($post_id, self::GENERATED_MAP_SIGNATURE_META);
            $this->db->save_participant_stats($post_id, []);
            return;
        }

        update_post_meta($post_id, '_feu_einsatz_einsatzbericht', '1');

        $this->save_einsatz_details($post_id);

        $strasse = get_post_meta($post_id, '_feu_einsatz_strasse', true);
        $plz = get_post_meta($post_id, '_feu_einsatz_plz', true);
        $stadt = get_post_meta($post_id, '_feu_einsatz_stadt', true);
        $lat = get_post_meta($post_id, '_feu_einsatz_latitude', true);
        $lng = get_post_meta($post_id, '_feu_einsatz_longitude', true);

        if ((empty($lat) || empty($lng)) && !empty($strasse)) {
            $this->schedule_background_geocode($post_id);
        }

        $this->save_teilnehmer($post_id);
        $this->save_organisationen($post_id);
        $this->save_gallery($post_id);
        $this->maybe_apply_report_availability($post_id, $post->post_status);

        $auto_map_image = (int) get_option('feu_einsatz_auto_map_image', 1);
        if ($auto_map_image) {
            $this->maybe_queue_generated_map_preview_generation(
                $post_id,
                $strasse,
                $plz,
                $stadt,
                false,
                $this->get_generated_map_generation_delay_seconds(),
                'save_post'
            );
        }
    }

    private function normalize_report_date_value($value) {
        $value = trim((string) $value);

        if ('' === $value) {
            return '';
        }

        if (preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $value)) {
            $date = DateTime::createFromFormat('d.m.Y', $value);
            if ($date instanceof DateTime) {
                return $date->format('Y-m-d');
            }
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $value;
        }

        $timestamp = strtotime($value);

        if (false !== $timestamp) {
            return date('Y-m-d', $timestamp);
        }

        return $value;
    }

    private function normalize_report_time_value($value) {
        $value = trim((string) $value);

        if (preg_match('/^(2[0-3]|[01]\d):([0-5]\d)$/', $value)) {
            return $value;
        }

        return '08:00';
    }

    private function build_report_datetime($date, $time = '08:00') {
        $date = $this->normalize_report_date_value($date);

        if ('' === $date) {
            return false;
        }

        $time = $this->normalize_report_time_value($time);
        $datetime = DateTimeImmutable::createFromFormat(
            'Y-m-d H:i',
            $date . ' ' . $time,
            wp_timezone()
        );

        return ($datetime instanceof DateTimeImmutable) ? $datetime : false;
    }

    private function get_report_event_datetime_from_request($fallback_post_id = 0) {
        $date = isset($_POST['feu_einsatz_datum'])
            ? $this->normalize_report_date_value(sanitize_text_field(wp_unslash($_POST['feu_einsatz_datum'])))
            : '';
        $time = isset($_POST['feu_einsatz_uhrzeit'])
            ? $this->normalize_report_time_value(sanitize_text_field(wp_unslash($_POST['feu_einsatz_uhrzeit'])))
            : '08:00';

        if ('' === $date && $fallback_post_id > 0) {
            $date = $this->normalize_report_date_value((string) get_post_meta($fallback_post_id, '_feu_einsatz_datum', true));
            $time = $this->normalize_report_time_value((string) get_post_meta($fallback_post_id, '_feu_einsatz_uhrzeit', true));
        }

        return $this->build_report_datetime($date, $time);
    }

    private function get_report_event_datetime_from_validation(array $validation = [], $fallback_post_id = 0) {
        $date = isset($validation['date']) ? (string) $validation['date'] : '';
        $time = isset($validation['time']) ? (string) $validation['time'] : '08:00';
        $datetime = $this->build_report_datetime($date, $time);

        if ($datetime instanceof DateTimeImmutable) {
            return $datetime;
        }

        return $this->get_report_event_datetime_from_request($fallback_post_id);
    }

    private function is_valid_report_date_input($value) {
        $value = trim((string) $value);

        if ('' === $value) {
            return false;
        }

        if (preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $value)) {
            $date = DateTime::createFromFormat('d.m.Y', $value);

            return $date instanceof DateTime && $date->format('d.m.Y') === $value;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            $date = DateTime::createFromFormat('Y-m-d', $value);

            return $date instanceof DateTime && $date->format('Y-m-d') === $value;
        }

        return false;
    }

    private function is_valid_report_time_input($value) {
        return 1 === preg_match('/^(2[0-3]|[01]\d):([0-5]\d)$/', trim((string) $value));
    }

    private function validate_report_submission_request($post_id = 0) {
        $post_id = absint($post_id);
        $location_mode = isset($_POST['feu_einsatz_map_location_mode'])
            ? sanitize_key(wp_unslash($_POST['feu_einsatz_map_location_mode']))
            : ($post_id ? FEU_Einsatz_Template_Helpers::get_report_map_location_mode($post_id) : 'address');
        $location_mode = 'coordinates' === $location_mode ? 'coordinates' : 'address';
        $street = isset($_POST['feu_einsatz_strasse'])
            ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_strasse']))
            : ($post_id ? (string) get_post_meta($post_id, '_feu_einsatz_strasse', true) : '');
        $house_number = isset($_POST['feu_einsatz_hausnummer'])
            ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_hausnummer']))
            : ($post_id ? (string) get_post_meta($post_id, '_feu_einsatz_hausnummer', true) : '');
        $plz = isset($_POST['feu_einsatz_plz'])
            ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_plz']))
            : ($post_id ? (string) get_post_meta($post_id, '_feu_einsatz_plz', true) : '');
        $city = isset($_POST['feu_einsatz_stadt'])
            ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_stadt']))
            : ($post_id ? (string) get_post_meta($post_id, '_feu_einsatz_stadt', true) : '');
        $date_raw = isset($_POST['feu_einsatz_datum'])
            ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_datum']))
            : ($post_id ? (string) get_post_meta($post_id, '_feu_einsatz_datum', true) : '');
        $time_raw = isset($_POST['feu_einsatz_uhrzeit'])
            ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_uhrzeit']))
            : ($post_id ? (string) get_post_meta($post_id, '_feu_einsatz_uhrzeit', true) : '');
        $latitude = isset($_POST['feu_einsatz_latitude'])
            ? $this->sanitize_coordinate_value(wp_unslash($_POST['feu_einsatz_latitude']), 'lat')
            : ($post_id ? $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_latitude', true), 'lat') : '');
        $longitude = isset($_POST['feu_einsatz_longitude'])
            ? $this->sanitize_coordinate_value(wp_unslash($_POST['feu_einsatz_longitude']), 'lng')
            : ($post_id ? $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_longitude', true), 'lng') : '');
        $submitted_categories = isset($_POST['post_category']) ? array_map('absint', (array) wp_unslash($_POST['post_category'])) : [];
        $allowed_category_ids = wp_list_pluck($this->get_available_report_categories($post_id), 'term_id');
        $selected_categories = array_values(array_intersect($submitted_categories, array_map('absint', $allowed_category_ids)));
        $errors = [];

        $street = trim($street);
        $house_number = trim($house_number);
        $plz = trim($plz);
        $city = trim($city);
        $date_raw = trim($date_raw);
        $time_raw = trim($time_raw);
        $precise_address_mode = false;

        if ('coordinates' === $location_mode) {
            if ('' === $latitude) {
                $errors[] = __('Breitengrad fehlt oder liegt außerhalb von -90 bis 90.', 'feuer-einsatzberichte');
            }
            if ('' === $longitude) {
                $errors[] = __('Längengrad fehlt oder liegt außerhalb von -180 bis 180.', 'feuer-einsatzberichte');
            }
        } else {
            if ('' === $street) {
                $errors[] = __('Straße ist ein Pflichtfeld.', 'feuer-einsatzberichte');
            }

            if (!preg_match('/^\d{5}$/', $plz)) {
                $errors[] = __('PLZ ist ein Pflichtfeld und muss genau 5 Ziffern enthalten.', 'feuer-einsatzberichte');
            }

            if ('' === $city) {
                $errors[] = __('Stadt ist ein Pflichtfeld.', 'feuer-einsatzberichte');
            }

            $highlight_override = isset($_POST['feu_einsatz_map_highlight_override'])
                ? sanitize_key(wp_unslash($_POST['feu_einsatz_map_highlight_override']))
                : 'default';
            $highlight_mode = 'default' === $highlight_override
                ? FEU_Einsatz_Template_Helpers::get_street_highlight_settings()['mode']
                : $highlight_override;
            $precise_address_mode = in_array($highlight_mode, ['length', 'radius'], true);
            if ($precise_address_mode && '' === $house_number) {
                $errors[] = __('Für einen Straßenabschnitt oder Radius ist eine Hausnummer erforderlich. Alternativ genaue Koordinaten wählen.', 'feuer-einsatzberichte');
            }
        }

        if (!$this->is_valid_report_date_input($date_raw)) {
            $errors[] = __('Datum ist ein Pflichtfeld und muss im Format TT.MM.JJJJ angegeben werden.', 'feuer-einsatzberichte');
        }

        if (!$this->is_valid_report_time_input($time_raw)) {
            $errors[] = __('Uhrzeit ist ein Pflichtfeld und muss im Format HH:MM angegeben werden.', 'feuer-einsatzberichte');
        }

        if (empty($selected_categories)) {
            $errors[] = __('Mindestens ein Einsatzstichwort ist ein Pflichtfeld.', 'feuer-einsatzberichte');
        }

        $geocoded_data = false;

        if (empty($errors) && $post_id > 0) {
            $stored_street = trim((string) get_post_meta($post_id, '_feu_einsatz_strasse', true));
            $stored_house_number = trim((string) get_post_meta($post_id, '_feu_einsatz_hausnummer', true));
            $stored_plz = trim((string) get_post_meta($post_id, '_feu_einsatz_plz', true));
            $stored_city = trim((string) get_post_meta($post_id, '_feu_einsatz_stadt', true));
            $stored_latitude = get_post_meta($post_id, '_feu_einsatz_latitude', true);
            $stored_longitude = get_post_meta($post_id, '_feu_einsatz_longitude', true);
            $address_is_unchanged = $street === $stored_street
                && $house_number === $stored_house_number
                && $plz === $stored_plz
                && $city === $stored_city;
            $stored_anchor_verified = (string) get_post_meta($post_id, FEU_Einsatz_Template_Helpers::ADDRESS_COORDINATES_META, true)
                === FEU_Einsatz_Template_Helpers::get_report_address_coordinates_key($street, $house_number, $plz, $city);

            if (
                'address' === FEU_Einsatz_Template_Helpers::get_report_map_location_mode($post_id)
                &&
                $address_is_unchanged
                && (!$precise_address_mode || $stored_anchor_verified)
                && is_numeric($stored_latitude)
                && is_numeric($stored_longitude)
            ) {
                $geocoded_data = [
                    'lat' => round((float) $stored_latitude, 6),
                    'lng' => round((float) $stored_longitude, 6),
                    'display_name' => (string) get_post_meta($post_id, '_feu_einsatz_display_address', true),
                    'house_number' => $stored_anchor_verified ? $house_number : '',
                ];
            }
        }

        if (empty($errors) && $precise_address_mode && !$geocoded_data) {
            $candidate = $this->request_geocoded_address_data($street, $plz, $city, $house_number);
            $requested_number = strtolower((string) preg_replace('/\s+/', '', $house_number));
            $confirmed_number = strtolower((string) preg_replace('/\s+/', '', (string) ($candidate['house_number'] ?? '')));
            if ($candidate && $requested_number === $confirmed_number) {
                $geocoded_data = $candidate;
            } else {
                $errors[] = __('Die Hausnummer konnte für diese Straße, PLZ und Stadt nicht bestätigt werden. Bitte Adresse korrigieren oder genaue Koordinaten wählen.', 'feuer-einsatzberichte');
            }
        }

        return [
            'location_mode' => $location_mode,
            'street' => $street,
            'house_number' => $house_number,
            'plz' => $plz,
            'city' => $city,
            'date' => $date_raw,
            'time' => $time_raw,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'categories' => $selected_categories,
            'errors' => $errors,
            'geocoded_data' => $geocoded_data,
        ];
    }

    private function abort_invalid_report_submission($errors, $context = 'report_validation') {
        $errors = array_values(array_filter(array_map('trim', (array) $errors)));

        if (empty($errors)) {
            $errors = [__('Der Einsatzbericht konnte nicht gespeichert werden.', 'feuer-einsatzberichte')];
        }

        FEU_Einsatz_Logger::log_runtime_error(
            $context,
            __('Einsatzbericht konnte wegen unvollständiger oder ungültiger Pflichtfelder nicht gespeichert werden.', 'feuer-einsatzberichte'),
            [
                'errors' => $errors,
            ]
        );

        wp_die(
            wp_kses_post(implode('<br>', array_map('esc_html', $errors))),
            esc_html__('Pflichtfelder prüfen', 'feuer-einsatzberichte'),
            ['back_link' => true]
        );
    }

    private function get_report_availability_request() {
        $mode = isset($_POST['feu_einsatz_availability_mode']) ? sanitize_key(wp_unslash($_POST['feu_einsatz_availability_mode'])) : 'date';

        if ('plus3' === $mode) {
            $mode = 'plus2';
        }

        if (!in_array($mode, ['sofort', 'date', 'plus2'], true)) {
            $mode = 'date';
        }

        $event_date = isset($_POST['feu_einsatz_datum'])
            ? $this->normalize_report_date_value(sanitize_text_field(wp_unslash($_POST['feu_einsatz_datum'])))
            : '';
        $event_time = isset($_POST['feu_einsatz_uhrzeit'])
            ? $this->normalize_report_time_value(sanitize_text_field(wp_unslash($_POST['feu_einsatz_uhrzeit'])))
            : '08:00';
        $date = isset($_POST['feu_einsatz_available_date'])
            ? $this->normalize_report_date_value(sanitize_text_field(wp_unslash($_POST['feu_einsatz_available_date'])))
            : $event_date;
        $time = isset($_POST['feu_einsatz_available_time'])
            ? $this->normalize_report_time_value(sanitize_text_field(wp_unslash($_POST['feu_einsatz_available_time'])))
            : $event_time;

        return [
            'mode' => $mode,
            'date' => $date,
            'time' => $time,
        ];
    }

    private function get_report_availability_datetime($availability_request) {
        $timezone = wp_timezone();
        $now = new DateTimeImmutable('now', $timezone);
        $mode = isset($availability_request['mode']) ? $availability_request['mode'] : 'date';

        if ('plus2' === $mode) {
            $event_datetime = $this->get_report_event_datetime_from_request();

            if ($event_datetime instanceof DateTimeImmutable) {
                $plus48 = $event_datetime->modify('+48 hours');
                return ($plus48 > $now) ? $plus48 : $now->modify('+48 hours');
            }

            if (!empty($availability_request['date'])) {
                $datetime = DateTimeImmutable::createFromFormat(
                    'Y-m-d H:i',
                    $availability_request['date'] . ' ' . $availability_request['time'],
                    $timezone
                );

                if ($datetime instanceof DateTimeImmutable) {
                    $plus48 = $datetime->modify('+48 hours');
                    return ($plus48 > $now) ? $plus48 : $now->modify('+48 hours');
                }
            }

            return $now->modify('+48 hours');
        }

        if ('date' === $mode) {
            $event_datetime = $this->get_report_event_datetime_from_request();

            if ($event_datetime instanceof DateTimeImmutable) {
                return $event_datetime;
            }

            if (!empty($availability_request['date'])) {
                $datetime = DateTimeImmutable::createFromFormat(
                    'Y-m-d H:i',
                    $availability_request['date'] . ' ' . $availability_request['time'],
                    $timezone
                );

                if ($datetime instanceof DateTimeImmutable) {
                    return $datetime;
                }
            }
        }

        return $now;
    }

    private function store_report_availability_meta($post_id, $availability_request, $availability_datetime) {
        update_post_meta($post_id, '_feu_einsatz_availability_mode', $availability_request['mode']);

        if ($availability_datetime instanceof DateTimeInterface) {
            update_post_meta($post_id, '_feu_einsatz_available_from', $availability_datetime->format('Y-m-d H:i:s'));
            return;
        }

        delete_post_meta($post_id, '_feu_einsatz_available_from');
    }

    private function maybe_apply_report_availability($post_id, $current_status) {
        if (!isset($_POST['feu_einsatz_availability_mode'])) {
            return;
        }

        $availability_request = $this->get_report_availability_request();
        $availability_datetime = $this->get_report_availability_datetime($availability_request);
        $this->store_report_availability_meta($post_id, $availability_request, $availability_datetime);

        if (!in_array($current_status, ['publish', 'future'], true)) {
            return;
        }

        if ('sofort' === $availability_request['mode']) {
            $target_status = 'publish';
            $event_datetime = $this->get_report_event_datetime_from_request($post_id);
            $target_date = $event_datetime instanceof DateTimeImmutable
                ? $event_datetime->format('Y-m-d H:i:s')
                : current_time('mysql');

            if ($current_status === $target_status && $target_date === get_post_field('post_date', $post_id, 'raw')) {
                return;
            }
        } else {
            $now = new DateTimeImmutable('now', wp_timezone());
            $target_date = $availability_datetime->format('Y-m-d H:i:s');
            $target_status = ($availability_datetime > $now) ? 'future' : 'publish';

            if ($current_status === $target_status && $target_date === get_post_field('post_date', $post_id, 'raw')) {
                return;
            }
        }

        remove_action('save_post', [$this, 'save_post_data'], 10);
        try {
            wp_update_post([
                'ID' => $post_id,
                'post_status' => $target_status,
                'post_date' => $target_date,
                'post_date_gmt' => get_gmt_from_date($target_date),
            ]);
        } finally {
            add_action('save_post', [$this, 'save_post_data'], 10, 3);
        }
    }

    private function get_and_save_coordinates($post_id, $strasse, $plz = '', $stadt = 'Hamburg', $hausnummer = '') {
        if ('coordinates' === FEU_Einsatz_Template_Helpers::get_report_map_location_mode($post_id)) {
            return false;
        }

        $geocoded_data = $this->request_geocoded_address_data($strasse, $plz, $stadt, $hausnummer);

        if (!$geocoded_data) {
            return false;
        }

        $requested_house_number = strtolower((string) preg_replace('/\s+/', '', trim((string) $hausnummer)));
        $resolved_house_number = strtolower((string) preg_replace('/\s+/', '', trim((string) ($geocoded_data['house_number'] ?? ''))));
        $precise_mode = in_array(FEU_Einsatz_Template_Helpers::get_report_street_highlight_settings($post_id)['mode'], ['length', 'radius'], true);
        if ($precise_mode && ('' === $requested_house_number || $requested_house_number !== $resolved_house_number)) {
            return false;
        }

        update_post_meta($post_id, '_feu_einsatz_latitude', (string) $geocoded_data['lat']);
        update_post_meta($post_id, '_feu_einsatz_longitude', (string) $geocoded_data['lng']);

        if (!empty($geocoded_data['display_name'])) {
            update_post_meta($post_id, '_feu_einsatz_display_address', $geocoded_data['display_name']);
        }

        if (
            class_exists('FEU_Einsatz_Template_Helpers')
            && ('' === $requested_house_number || $requested_house_number === $resolved_house_number)
        ) {
            FEU_Einsatz_Template_Helpers::mark_report_address_coordinates(
                $post_id,
                $strasse,
                $hausnummer,
                $plz,
                $stadt
            );
        }

        return [
            'lat' => (float) $geocoded_data['lat'],
            'lng' => (float) $geocoded_data['lng'],
        ];
    }

    private function save_einsatz_details($post_id, $geocoded_data = null) {
        $fields = ['strasse', 'hausnummer', 'plz', 'stadt', 'stadtteil', 'datum', 'uhrzeit'];
        $previous_location_mode = FEU_Einsatz_Template_Helpers::get_report_map_location_mode($post_id);
        $previous_map_profile = [
            'location_mode' => $previous_location_mode,
            'highlight' => FEU_Einsatz_Template_Helpers::get_report_street_highlight_settings($post_id),
            'extra_streets' => FEU_Einsatz_Template_Helpers::get_report_map_extra_streets($post_id),
            'area' => FEU_Einsatz_Template_Helpers::get_report_map_area_geojson($post_id),
            'precision' => FEU_Einsatz_Template_Helpers::get_report_map_public_precision($post_id),
        ];
        $location_mode = isset($_POST['feu_einsatz_map_location_mode'])
            ? sanitize_key(wp_unslash($_POST['feu_einsatz_map_location_mode']))
            : FEU_Einsatz_Template_Helpers::get_report_map_location_mode($post_id);
        $location_mode = 'coordinates' === $location_mode ? 'coordinates' : 'address';
        update_post_meta($post_id, FEU_Einsatz_Template_Helpers::MAP_LOCATION_MODE_META, $location_mode);

        $highlight_override = isset($_POST['feu_einsatz_map_highlight_override'])
            ? sanitize_key(wp_unslash($_POST['feu_einsatz_map_highlight_override']))
            : 'default';
        $highlight_override = in_array($highlight_override, ['full', 'length', 'radius'], true)
            ? $highlight_override
            : 'default';

        $submitted_street = isset($_POST['feu_einsatz_strasse'])
            ? FEU_Einsatz_Template_Helpers::strip_house_number_from_street(sanitize_text_field(wp_unslash($_POST['feu_einsatz_strasse'])))
            : '';
        // Coordinate-only incidents have no street geometry to render. A
        // radius is the only honest, useful representation in that case.
        $global_highlight_mode = FEU_Einsatz_Template_Helpers::get_street_highlight_settings()['mode'];
        if (
            'coordinates' === $location_mode
            && '' === $submitted_street
            && (
                in_array($highlight_override, ['full', 'length'], true)
                || ('default' === $highlight_override && in_array($global_highlight_mode, ['full', 'length'], true))
            )
        ) {
            $highlight_override = 'radius';
        }
        update_post_meta($post_id, FEU_Einsatz_Template_Helpers::MAP_HIGHLIGHT_OVERRIDE_META, $highlight_override);

        $profile_length = isset($_POST['feu_einsatz_map_highlight_length_meters'])
            ? max(20, min(5000, absint(wp_unslash($_POST['feu_einsatz_map_highlight_length_meters'])) ?: 100))
            : 100;
        $profile_radius = isset($_POST['feu_einsatz_map_highlight_radius_meters'])
            ? max(20, min(5000, absint(wp_unslash($_POST['feu_einsatz_map_highlight_radius_meters'])) ?: 100))
            : 100;
        update_post_meta($post_id, FEU_Einsatz_Template_Helpers::MAP_HIGHLIGHT_LENGTH_META, $profile_length);
        update_post_meta($post_id, FEU_Einsatz_Template_Helpers::MAP_HIGHLIGHT_RADIUS_META, $profile_radius);

        $extra_streets = isset($_POST['feu_einsatz_map_extra_streets'])
            ? FEU_Einsatz_Template_Helpers::normalize_report_map_extra_streets(wp_unslash($_POST['feu_einsatz_map_extra_streets']))
            : [];
        update_post_meta($post_id, FEU_Einsatz_Template_Helpers::MAP_EXTRA_STREETS_META, $extra_streets);

        $area_geojson = isset($_POST['feu_einsatz_map_area_geojson'])
            ? FEU_Einsatz_Template_Helpers::normalize_report_map_area_geojson(wp_unslash($_POST['feu_einsatz_map_area_geojson']))
            : [];
        if (!empty($area_geojson)) {
            update_post_meta($post_id, FEU_Einsatz_Template_Helpers::MAP_AREA_GEOJSON_META, $area_geojson);
        } else {
            delete_post_meta($post_id, FEU_Einsatz_Template_Helpers::MAP_AREA_GEOJSON_META);
        }

        $public_precision = isset($_POST['feu_einsatz_map_public_precision'])
            ? FEU_Einsatz_Template_Helpers::normalize_report_map_public_precision(wp_unslash($_POST['feu_einsatz_map_public_precision']))
            : $previous_map_profile['precision'];
        update_post_meta($post_id, FEU_Einsatz_Template_Helpers::MAP_PUBLIC_PRECISION_META, $public_precision);
        $previous_address_parts = [
            'strasse' => (string) get_post_meta($post_id, '_feu_einsatz_strasse', true),
            'hausnummer' => (string) get_post_meta($post_id, '_feu_einsatz_hausnummer', true),
            'plz' => (string) get_post_meta($post_id, '_feu_einsatz_plz', true),
            'stadt' => (string) get_post_meta($post_id, '_feu_einsatz_stadt', true),
        ];
        $updated_address_parts = $previous_address_parts;

        foreach ($fields as $field) {
            if (isset($_POST['feu_einsatz_' . $field])) {
                $sanitized_value = sanitize_text_field(wp_unslash($_POST['feu_einsatz_' . $field]));

                if ('datum' === $field) {
                    $sanitized_value = $this->normalize_report_date_value($sanitized_value);
                }

                update_post_meta(
                    $post_id,
                    '_feu_einsatz_' . $field,
                    $sanitized_value
                );

                if (isset($updated_address_parts[$field])) {
                    $updated_address_parts[$field] = $sanitized_value;
                }
            }
        }

        update_post_meta($post_id, '_feu_einsatz_comments_enabled', isset($_POST['feu_einsatz_comments_enabled']) ? '1' : '0');

        $previous_address = $this->build_full_address(
            $previous_address_parts['strasse'],
            $previous_address_parts['plz'],
            $previous_address_parts['stadt'],
            $previous_address_parts['hausnummer']
        );
        $updated_address = $this->build_full_address(
            $updated_address_parts['strasse'],
            $updated_address_parts['plz'],
            $updated_address_parts['stadt'],
            $updated_address_parts['hausnummer']
        );

        // A focused street result belongs to one concrete address. Do not let
        // an earlier result suppress a fresh geometry lookup after an editor
        // changes the street, house number, postcode, or city.
        if (($previous_address !== $updated_address || 'coordinates' === $previous_location_mode) && 'address' === $location_mode) {
            delete_post_meta($post_id, FEU_Einsatz_Template_Helpers::FOCUSED_GEOMETRY_SOURCE_META);
            delete_post_meta($post_id, FEU_Einsatz_Template_Helpers::ADDRESS_COORDINATES_META);
        }

        $latitude = isset($_POST['feu_einsatz_latitude'])
            ? $this->sanitize_coordinate_value(wp_unslash($_POST['feu_einsatz_latitude']), 'lat')
            : '';
        $longitude = isset($_POST['feu_einsatz_longitude'])
            ? $this->sanitize_coordinate_value(wp_unslash($_POST['feu_einsatz_longitude']), 'lng')
            : '';

        if ('coordinates' === $location_mode && '' !== $latitude && '' !== $longitude) {
            update_post_meta($post_id, '_feu_einsatz_latitude', $latitude);
            update_post_meta($post_id, '_feu_einsatz_longitude', $longitude);
            delete_post_meta($post_id, FEU_Einsatz_Template_Helpers::ADDRESS_COORDINATES_META);
        } elseif (
            'address' === $location_mode
            && is_array($geocoded_data)
            && isset($geocoded_data['lat'], $geocoded_data['lng'])
            && is_numeric($geocoded_data['lat'])
            && is_numeric($geocoded_data['lng'])
        ) {
            update_post_meta($post_id, '_feu_einsatz_latitude', (string) round((float) $geocoded_data['lat'], 6));
            update_post_meta($post_id, '_feu_einsatz_longitude', (string) round((float) $geocoded_data['lng'], 6));
            $requested_number = strtolower((string) preg_replace('/\s+/', '', (string) ($updated_address_parts['hausnummer'] ?? '')));
            $confirmed_number = strtolower((string) preg_replace('/\s+/', '', (string) ($geocoded_data['house_number'] ?? '')));
            if ('' !== $requested_number && $requested_number === $confirmed_number) {
                FEU_Einsatz_Template_Helpers::mark_report_address_coordinates(
                    $post_id,
                    $updated_address_parts['strasse'],
                    $updated_address_parts['hausnummer'],
                    $updated_address_parts['plz'],
                    $updated_address_parts['stadt']
                );
            }
        } elseif ('address' === $location_mode && ($previous_address !== $updated_address || 'coordinates' === $previous_location_mode)) {
            delete_post_meta($post_id, '_feu_einsatz_latitude');
            delete_post_meta($post_id, '_feu_einsatz_longitude');
        }

        if (
            is_array($geocoded_data)
            && !empty($geocoded_data['display_name'])
        ) {
            update_post_meta($post_id, '_feu_einsatz_display_address', sanitize_text_field((string) $geocoded_data['display_name']));
        } elseif ($previous_address !== $updated_address || 'coordinates' === $previous_location_mode) {
            delete_post_meta($post_id, '_feu_einsatz_display_address');
        }

        $current_map_profile = [
            'location_mode' => $location_mode,
            'highlight' => FEU_Einsatz_Template_Helpers::get_report_street_highlight_settings($post_id),
            'extra_streets' => $extra_streets,
            'area' => $area_geojson,
            'precision' => $public_precision,
        ];
        if (wp_json_encode($previous_map_profile) !== wp_json_encode($current_map_profile)) {
            $history = get_post_meta($post_id, FEU_Einsatz_Template_Helpers::MAP_HISTORY_META, true);
            $history = is_array($history) ? $history : [];
            $history_label = sprintf(
                __('Kartenprofil: %1$s · %2$s', 'feuer-einsatzberichte'),
                'coordinates' === $location_mode ? __('Koordinaten', 'feuer-einsatzberichte') : __('Adresse', 'feuer-einsatzberichte'),
                'hidden' === $public_precision ? __('nicht öffentlich', 'feuer-einsatzberichte') : __('aktualisiert', 'feuer-einsatzberichte')
            );
            array_unshift($history, [
                'changed_at' => current_time('d.m.Y H:i'),
                'user_id' => get_current_user_id(),
                'label' => $history_label,
                'profile' => $current_map_profile,
            ]);
            update_post_meta($post_id, FEU_Einsatz_Template_Helpers::MAP_HISTORY_META, array_slice($history, 0, 10));
        }

        // An old exact generated map must never remain publicly reachable
        // while the editor switches the report to an approximate map. Remove
        // it before the queued renderer creates the new, privacy-safe asset.
        if ($previous_map_profile['precision'] !== $public_precision) {
            $this->delete_generated_map_assets($post_id);
        }

        if ('hidden' === $public_precision) {
            // This only detaches plugin-generated assets; editor-uploaded
            // photos are never removed by a map privacy setting.
            $this->delete_generated_map_assets($post_id);
            $this->update_generated_map_status($post_id, 'privacy_hidden', [
                'stage' => 'privacy',
                'message' => __('Öffentliche Karte und automatisch erzeugtes Kartenbild sind für diesen Bericht deaktiviert.', 'feuer-einsatzberichte'),
            ]);
        }
    }

    public function rebuild_statistics_cache() {
        if (!self::current_user_can_access_plugin_section('statistics')) {
            wp_die(esc_html__('Keine Berechtigung', 'feuer-einsatzberichte'));
        }

        if (!method_exists($this->db, 'rebuild_all_statistics')) {
            wp_die(esc_html__('Statistik-Rebuild ist aktuell nicht verfügbar.', 'feuer-einsatzberichte'));
        }

        $this->db->rebuild_all_statistics();
        $this->db->invalidate_statistics_dashboard_cache();

        wp_redirect(admin_url('admin.php?page=feu-einsatz-statistiken&cache_rebuilt=1'));
        exit;
    }

    public function clear_all_street_cache_storage() {
        if (!self::current_user_can_access_plugin_section('settings')) {
            return false;
        }

        FEU_Einsatz_Street_Cache::clear_all();
        FEU_Einsatz_Street_Cache::clear_all_post_caches();
        wp_cache_flush();

        return true;
    }

    private function get_generated_map_rebuild_candidate_post_ids($filters = []) {
        $filters = $this->normalize_generated_map_rebuild_filters($filters);
        $query = new WP_Query([
            'post_type' => FEU_Einsatz_Report_Post_Type::readable_post_types(),
            'post_status' => ['publish', 'future', 'draft', 'pending', 'private'],
            'posts_per_page' => -1,
            'fields' => 'ids',
            'no_found_rows' => true,
            'meta_query' => [
                [
                    'key' => '_feu_einsatz_einsatzbericht',
                    'value' => '1',
                    'compare' => '=',
                ],
            ],
        ]);

        if (empty($query->posts) || !is_array($query->posts)) {
            return [];
        }

        $candidate_ids = [];

        foreach ($query->posts as $post_id) {
            $post_id = absint($post_id);

            if (!$post_id) {
                continue;
            }

            $generated_thumbnail_id = $this->get_generated_map_thumbnail_id($post_id);
            $has_generated_preview = '' !== trim((string) get_post_meta($post_id, self::GENERATED_MAP_PREVIEW_URL_META, true));
            $current_thumbnail_id = absint(get_post_thumbnail_id($post_id));
            $has_manual_thumbnail = $current_thumbnail_id > 0
                && $current_thumbnail_id !== $generated_thumbnail_id
                && '1' !== (string) get_post_meta($current_thumbnail_id, self::GENERATED_MAP_ATTACHMENT_META, true);

            if ($has_manual_thumbnail && !$has_generated_preview) {
                continue;
            }

            $street = trim((string) get_post_meta($post_id, '_feu_einsatz_strasse', true));
            $latitude = trim((string) get_post_meta($post_id, '_feu_einsatz_latitude', true));
            $longitude = trim((string) get_post_meta($post_id, '_feu_einsatz_longitude', true));

            if ('' === $street && !(is_numeric($latitude) && is_numeric($longitude))) {
                continue;
            }

            if ('' !== $filters['date_from'] || '' !== $filters['date_to']) {
                $reference_date = $this->get_generated_map_rebuild_reference_date($post_id);

                if ('' === $reference_date) {
                    continue;
                }

                if ('' !== $filters['date_from'] && $reference_date < $filters['date_from']) {
                    continue;
                }

                if ('' !== $filters['date_to'] && $reference_date > $filters['date_to']) {
                    continue;
                }
            }

            $candidate_ids[] = $post_id;
        }

        return array_values(array_unique($candidate_ids));
    }

    /**
     * Rebuild missing map data after an archive restore without blocking the restore request.
     *
     * @param int[] $post_ids Restored report IDs.
     */
    public function queue_restored_report_maps($post_ids): void {
        if (1 !== (int) get_option('feu_einsatz_auto_map_image', 1)) {
            return;
        }

        $delay_seconds = 5;

        foreach (array_values(array_unique(array_map('absint', (array) $post_ids))) as $post_id) {
            if (!$post_id || '1' !== (string) get_post_meta($post_id, '_feu_einsatz_einsatzbericht', true)) {
                continue;
            }

            if ($this->has_generated_map_asset($post_id)) {
                continue;
            }

            $street = trim((string) get_post_meta($post_id, '_feu_einsatz_strasse', true));
            $postcode = trim((string) get_post_meta($post_id, '_feu_einsatz_plz', true));
            $city = trim((string) get_post_meta($post_id, '_feu_einsatz_stadt', true));

            if ('' === $street) {
                continue;
            }

            $this->maybe_queue_generated_map_preview_generation(
                $post_id,
                $street,
                $postcode,
                $city,
                false,
                $delay_seconds,
                'archive_restore'
            );
            $delay_seconds += 15;
        }
    }

    private function repair_pending_demo_maps(): void {
        $post_ids = array_values(array_unique(array_filter(array_map(
            'absint',
            (array) get_option('feu_einsatz_pending_demo_map_repair', [])
        ))));

        if (empty($post_ids)) {
            return;
        }

        delete_option('feu_einsatz_pending_demo_map_repair');
        $delay_seconds = 5;

        foreach ($post_ids as $post_id) {
            $street = trim((string) get_post_meta($post_id, '_feu_einsatz_strasse', true));
            if ('' === $street) {
                continue;
            }

            $this->delete_generated_map_assets($post_id);
            $this->maybe_queue_generated_map_preview_generation(
                $post_id,
                $street,
                trim((string) get_post_meta($post_id, '_feu_einsatz_plz', true)),
                trim((string) get_post_meta($post_id, '_feu_einsatz_stadt', true)),
                true,
                $delay_seconds,
                'missing_geometry_repair'
            );
            $delay_seconds += 15;
        }
    }

    public function count_generated_map_rebuild_candidates() {
        if (!self::current_user_can_access_plugin_section('settings')) {
            return 0;
        }

        return count($this->get_generated_map_rebuild_candidate_post_ids());
    }

    private function sanitize_generated_map_rebuild_date($value) {
        $value = trim((string) $value);

        if ('' === $value) {
            return '';
        }

        return $this->normalize_report_date_value($value);
    }

    private function normalize_generated_map_rebuild_filters($filters = []) {
        $filters = is_array($filters) ? $filters : [];
        $date_from = $this->sanitize_generated_map_rebuild_date($filters['date_from'] ?? '');
        $date_to = $this->sanitize_generated_map_rebuild_date($filters['date_to'] ?? '');

        if ('' !== $date_from && '' !== $date_to && strtotime($date_from) > strtotime($date_to)) {
            [$date_from, $date_to] = [$date_to, $date_from];
        }

        return [
            'date_from' => $date_from,
            'date_to' => $date_to,
        ];
    }

    private function get_generated_map_rebuild_reference_date($post_id) {
        $post_id = absint($post_id);

        if (!$post_id) {
            return '';
        }

        $report_date = $this->normalize_report_date_value((string) get_post_meta($post_id, '_feu_einsatz_datum', true));

        if ('' !== $report_date) {
            return $report_date;
        }

        $post_date = (string) get_post_field('post_date', $post_id, 'raw');

        if ('' === trim($post_date) || '0000-00-00 00:00:00' === $post_date) {
            return '';
        }

        $timestamp = strtotime($post_date);

        return false !== $timestamp ? gmdate('Y-m-d', $timestamp + (int) (get_option('gmt_offset', 0) * HOUR_IN_SECONDS)) : '';
    }

    private function get_generated_map_generation_delay_seconds() {
        return 0;
    }

    private function get_generated_map_recovery_delay_seconds() {
        return 60;
    }

    private function get_generated_map_recovery_attempt_limit() {
        return 2;
    }

    private function get_background_geocode_delay_seconds() {
        return 0;
    }

    private function build_generated_map_signature($strasse, $plz = '', $stadt = 'Hamburg', $post_id = 0) {
        $post_id = absint($post_id);
        $display_street = FEU_Einsatz_Template_Helpers::strip_house_number_from_street((string) $strasse);
        $display_street = trim((string) $display_street);
        $plz = trim((string) $plz);
        $stadt = trim((string) $stadt);
        $location_mode = $post_id ? FEU_Einsatz_Template_Helpers::get_report_map_location_mode($post_id) : 'address';
        $latitude = $post_id ? $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_latitude', true), 'lat') : '';
        $longitude = $post_id ? $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_longitude', true), 'lng') : '';

        if ('' === $display_street && !('coordinates' === $location_mode && '' !== $latitude && '' !== $longitude)) {
            return '';
        }

        if ('' === $stadt) {
            $stadt = 'Hamburg';
        }

        return hash('sha256', wp_json_encode([
            'street' => $display_street,
            'plz' => $plz,
            'city' => $stadt,
            'location_mode' => $location_mode,
            'coordinates' => 'coordinates' === $location_mode ? [$latitude, $longitude] : [],
            'report_highlight' => $post_id ? FEU_Einsatz_Template_Helpers::get_report_street_highlight_settings($post_id) : [],
            'extra_streets' => $post_id ? FEU_Einsatz_Template_Helpers::get_report_map_extra_streets($post_id) : [],
            'area_geometry' => $post_id ? FEU_Einsatz_Template_Helpers::get_report_map_area_geojson($post_id) : [],
            'public_precision' => FEU_Einsatz_Template_Helpers::get_report_map_public_precision($post_id),
            'public_renderer' => FEU_Einsatz_Template_Helpers::PUBLIC_MAP_RENDER_REVISION,
            'incident_label' => FEU_Einsatz_Template_Helpers::get_incident_location_label(),
            'map_style' => [
                'zoom' => (int) get_option('feu_einsatz_map_zoom', 16),
                'heading' => $this->get_map_preview_heading(),
                'show_panel' => $this->is_map_preview_info_panel_enabled(),
                'show_panel_heading' => $this->is_map_preview_panel_heading_enabled(),
                'show_panel_address' => $this->is_map_preview_panel_address_enabled(),
                'panel_position' => $this->get_map_preview_panel_position(),
                'show_street_label' => $this->is_map_preview_street_label_enabled(),
                'street_label_prefix' => $this->get_map_preview_street_label_prefix(),
                'street_label_position' => $this->get_map_preview_street_label_position(),
                'show_attribution' => $this->is_map_preview_attribution_enabled(),
                'attribution_text' => $this->get_map_preview_attribution_text(),
                'attribution_position' => $this->get_map_preview_attribution_position(),
                'highlight_color' => $this->get_map_preview_highlight_hex_color(),
                'stroke_width' => $this->get_map_preview_stroke_width(),
                'font_family' => $this->get_map_preview_font_family(),
                'street_highlight_mode' => (string) get_option('feu_einsatz_street_highlight_mode', 'full'),
                'street_highlight_length_meters' => (int) get_option('feu_einsatz_street_highlight_length_meters', 100),
                'street_highlight_radius_meters' => (int) get_option('feu_einsatz_street_highlight_radius_meters', 100),
            ],
        ]));
    }

    private function has_generated_map_asset($post_id) {
        $post_id = absint($post_id);
        return $post_id > 0 && '' !== FEU_Einsatz_Template_Helpers::get_generated_map_preview_public_url($post_id, false);
    }

    private function has_generated_map_thumbnail_fallback($post_id) {
        $post_id = absint($post_id);

        if (!$post_id) {
            return false;
        }

        $attachment_id = $this->get_generated_map_thumbnail_id($post_id);

        if (!$attachment_id || $attachment_id !== (int) get_post_thumbnail_id($post_id)) {
            return false;
        }

        $attached_file = (string) get_attached_file($attachment_id);

        if ('' !== $attached_file && is_file($attached_file) && is_readable($attached_file) && filesize($attached_file) > 0) {
            return true;
        }

        $metadata = wp_get_attachment_metadata($attachment_id);
        $thumbnail_file = is_array($metadata) && !empty($metadata['sizes']['thumbnail']['file'])
            ? (string) $metadata['sizes']['thumbnail']['file']
            : '';

        if ('' === $thumbnail_file || '' === $attached_file) {
            return false;
        }

        $thumbnail_path = trailingslashit(dirname($attached_file)) . wp_basename($thumbnail_file);

        return is_file($thumbnail_path) && is_readable($thumbnail_path) && filesize($thumbnail_path) > 0;
    }

    private function has_current_generated_map_signature($post_id, $strasse, $plz = '', $stadt = 'Hamburg') {
        $post_id = absint($post_id);
        $expected_signature = $this->build_generated_map_signature($strasse, $plz, $stadt, $post_id);
        $stored_signature = trim((string) get_post_meta($post_id, self::GENERATED_MAP_SIGNATURE_META, true));
        $has_generated_asset = $this->has_generated_map_asset($post_id);

        if (!$post_id || '' === $expected_signature || !$has_generated_asset) {
            return false;
        }

        return hash_equals($stored_signature, $expected_signature);
    }

    public function retry_generated_map_from_operations(int $post_id): bool {
        if (!current_user_can('edit_post', $post_id) || !self::current_user_can_access_plugin_section('reports')) {
            return false;
        }
        return (bool) $this->maybe_queue_generated_map_preview_generation(
            $post_id,
            (string) get_post_meta($post_id, '_feu_einsatz_strasse', true),
            (string) get_post_meta($post_id, '_feu_einsatz_plz', true),
            (string) get_post_meta($post_id, '_feu_einsatz_stadt', true),
            true,
            5,
            'operations_retry'
        );
    }

    private function maybe_queue_generated_map_preview_generation($post_id, $strasse, $plz = '', $stadt = 'Hamburg', $force = false, $delay_seconds = null, $reason = 'save') {
        $post_id = absint($post_id);
        $strasse = trim((string) $strasse);
        $plz = trim((string) $plz);
        $stadt = trim((string) $stadt);
        $force = !empty($force);

        $uses_manual_coordinates = 'coordinates' === FEU_Einsatz_Template_Helpers::get_report_map_location_mode($post_id)
            && '' !== $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_latitude', true), 'lat')
            && '' !== $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_longitude', true), 'lng');

        if (!$post_id || ('' === $strasse && !$uses_manual_coordinates)) {
            return false;
        }

        if ('hidden' === FEU_Einsatz_Template_Helpers::get_report_map_public_precision($post_id)) {
            $this->clear_generated_map_queue($post_id);
            return false;
        }

        if ('' === $stadt) {
            $stadt = 'Hamburg';
        }

        $signature = $this->build_generated_map_signature($strasse, $plz, $stadt, $post_id);

        if (!$force && $this->has_current_generated_map_signature($post_id, $strasse, $plz, $stadt)) {
            $this->clear_generated_map_queue($post_id);
            $this->maybe_release_deferred_publication($post_id);
            $this->update_generated_map_status(
                $post_id,
                'ready',
                [
                    'stage' => 'map',
                    'message' => __('Kartenbild ist bereits aktuell.', 'feuer-einsatzberichte'),
                    'completed_at' => time(),
                ]
            );

            return false;
        }

        $queue_payload = get_post_meta($post_id, self::GENERATED_MAP_QUEUE_META, true);
        $queue_payload = is_array($queue_payload) ? $queue_payload : [];
        $is_locked = $this->is_generated_map_process_locked($post_id);
        $has_matching_queue = !$force
            && '' !== $signature
            && !empty($queue_payload['signature'])
            && hash_equals((string) $queue_payload['signature'], $signature);

        if ($has_matching_queue && ($is_locked || wp_next_scheduled(self::GENERATED_MAP_BACKGROUND_HOOK, [$post_id]))) {
            return false;
        }

        return $this->queue_map_preview_generation($post_id, $strasse, $plz, $stadt, $force, $delay_seconds, $reason);
    }

    private function clear_generated_map_publish_hold($post_id) {
        delete_post_meta(absint($post_id), self::GENERATED_MAP_PUBLISH_HOLD_META);
    }

    private function should_defer_publication_until_map_ready($target_status, $street, $post_id = 0, $is_new_report = false) {
        $target_status = sanitize_key((string) $target_status);
        $street = trim((string) $street);
        $post_id = absint($post_id);

        if (!in_array($target_status, ['publish', 'future'], true)) {
            return false;
        }

        if (1 !== (int) get_option('feu_einsatz_auto_map_image', 1)) {
            return false;
        }

        if ('' === $street) {
            return false;
        }

        if (
            $post_id > 0
            && $this->has_current_generated_map_signature(
                $post_id,
                $street,
                (string) get_post_meta($post_id, '_feu_einsatz_plz', true),
                (string) get_post_meta($post_id, '_feu_einsatz_stadt', true)
            )
        ) {
            return false;
        }

        if (!$is_new_report && 'publish' === get_post_status($post_id)) {
            return false;
        }

        return true;
    }

    private function store_generated_map_publish_hold($post_id, $target_status, array $postarr = []) {
        $post_id = absint($post_id);
        $target_status = sanitize_key((string) $target_status);

        if (!$post_id || !in_array($target_status, ['publish', 'future'], true)) {
            $this->clear_generated_map_publish_hold($post_id);
            return;
        }

        update_post_meta($post_id, self::GENERATED_MAP_PUBLISH_HOLD_META, [
            'target_status' => $target_status,
            'post_date' => isset($postarr['post_date']) ? (string) $postarr['post_date'] : '',
            'post_date_gmt' => isset($postarr['post_date_gmt']) ? (string) $postarr['post_date_gmt'] : '',
            'created_at' => time(),
        ]);
    }

    private function maybe_release_deferred_publication($post_id) {
        $post_id = absint($post_id);

        if (!$post_id) {
            return false;
        }

        $hold = get_post_meta($post_id, self::GENERATED_MAP_PUBLISH_HOLD_META, true);

        if (!is_array($hold) || empty($hold['target_status'])) {
            return false;
        }

        $post = get_post($post_id);

        if (!($post instanceof WP_Post) || 'trash' === $post->post_status) {
            $this->clear_generated_map_publish_hold($post_id);
            return false;
        }

        $target_status = sanitize_key((string) $hold['target_status']);

        if (!in_array($target_status, ['publish', 'future'], true)) {
            $this->clear_generated_map_publish_hold($post_id);
            return false;
        }

        $street = (string) get_post_meta($post_id, '_feu_einsatz_strasse', true);
        $plz = (string) get_post_meta($post_id, '_feu_einsatz_plz', true);
        $city = (string) get_post_meta($post_id, '_feu_einsatz_stadt', true);

        if (!$this->has_current_generated_map_signature($post_id, $street, $plz, $city)) {
            return false;
        }

        $postarr = [
            'ID' => $post_id,
            'post_status' => $target_status,
        ];

        $post_date = isset($hold['post_date']) ? trim((string) $hold['post_date']) : '';
        $post_date_gmt = isset($hold['post_date_gmt']) ? trim((string) $hold['post_date_gmt']) : '';

        if ('' !== $post_date) {
            $postarr['post_date'] = $post_date;
            $postarr['post_date_gmt'] = '' !== $post_date_gmt ? $post_date_gmt : get_gmt_from_date($post_date);
        }

        if ('future' === $target_status && '' !== $post_date) {
            $scheduled_timestamp = strtotime($postarr['post_date_gmt'] . ' GMT');

            if (false === $scheduled_timestamp || $scheduled_timestamp <= time()) {
                $postarr['post_status'] = 'publish';
            }
        }

        remove_action('save_post', [$this, 'save_post_data'], 10);
        try {
            $result = wp_update_post($postarr, true);
        } finally {
            add_action('save_post', [$this, 'save_post_data'], 10, 3);
        }

        if (is_wp_error($result)) {
            FEU_Einsatz_Logger::log_runtime_error(
                'report_publish_hold_release_failed',
                __('Der Einsatzbericht konnte nach Karten-Generierung nicht freigegeben werden.', 'feuer-einsatzberichte'),
                [
                    'post_id' => $post_id,
                    'message' => $result->get_error_message(),
                ]
            );
            return false;
        }

        $this->clear_generated_map_publish_hold($post_id);

        return true;
    }

    private function get_generated_map_status_payload($post_id) {
        $payload = get_post_meta(absint($post_id), self::GENERATED_MAP_STATUS_META, true);

        return is_array($payload) ? $payload : [];
    }

    private function update_generated_map_status($post_id, $status, $data = []) {
        $post_id = absint($post_id);
        $status = sanitize_key((string) $status);

        if (!$post_id) {
            return;
        }

        if ('idle' === $status || '' === $status) {
            delete_post_meta($post_id, self::GENERATED_MAP_STATUS_META);
            return;
        }

        $payload = array_merge(
            $this->get_generated_map_status_payload($post_id),
            is_array($data) ? $data : []
        );

        $payload['status'] = $status;
        $payload['updated_at'] = time();

        update_post_meta($post_id, self::GENERATED_MAP_STATUS_META, $payload);
    }

    private function clear_background_geocode_schedule($post_id) {
        $post_id = absint($post_id);

        if ($post_id > 0) {
            wp_clear_scheduled_hook(self::BACKGROUND_GEOCODE_HOOK, [$post_id]);
        }
    }

    private function clear_generated_map_queue($post_id, $clear_status = false) {
        $post_id = absint($post_id);

        if (!$post_id) {
            return;
        }

        delete_post_meta($post_id, self::GENERATED_MAP_QUEUE_META);
        wp_clear_scheduled_hook(self::GENERATED_MAP_BACKGROUND_HOOK, [$post_id]);
        $this->release_generated_map_process_lock($post_id);

        if ($clear_status) {
            delete_post_meta($post_id, self::GENERATED_MAP_STATUS_META);
        }
    }

    private function schedule_background_geocode($post_id, $delay_seconds = null) {
        $post_id = absint($post_id);

        if (!$post_id) {
            return 0;
        }

        $delay_seconds = null === $delay_seconds ? $this->get_background_geocode_delay_seconds() : absint($delay_seconds);
        $scheduled_for = time() + max(0, $delay_seconds);

        wp_clear_scheduled_hook(self::BACKGROUND_GEOCODE_HOOK, [$post_id]);
        if (!wp_schedule_single_event($scheduled_for, self::BACKGROUND_GEOCODE_HOOK, [$post_id])) {
            $existing_event = wp_next_scheduled(self::BACKGROUND_GEOCODE_HOOK, [$post_id]);
            if (!$existing_event) {
                $this->update_generated_map_status($post_id, 'error', [
                    'stage' => 'geocode',
                    'message' => __('Die Adressprüfung konnte nicht im Hintergrund eingeplant werden. Bitte erneut versuchen oder WP-Cron prüfen.', 'feuer-einsatzberichte'),
                    'scheduled_for' => 0,
                    'reason' => 'cron_schedule_failed',
                ]);
                return 0;
            }
            $scheduled_for = (int) $existing_event;
        }
        $this->update_generated_map_status(
            $post_id,
            'queued',
            [
                'stage' => 'geocode',
                'message' => __('Adresse wird im Hintergrund vorbereitet. Das Kartenbild folgt automatisch.', 'feuer-einsatzberichte'),
                'scheduled_for' => $scheduled_for,
                'reason' => 'background_geocode',
            ]
        );

        if ($delay_seconds <= 60 && function_exists('spawn_cron')) {
            spawn_cron(time());
        }

        return $scheduled_for;
    }

    private function maybe_recover_generated_map_schedule($post_id, $queue_payload = []) {
        $post_id = absint($post_id);

        if (!$post_id || !is_array($queue_payload) || empty($queue_payload['street'])) {
            return 0;
        }

        $next_scheduled = wp_next_scheduled(self::GENERATED_MAP_BACKGROUND_HOOK, [$post_id]);
        $now = time();

        if ($next_scheduled && $next_scheduled >= ($now - 120)) {
            return (int) $next_scheduled;
        }

        $attempts = !empty($queue_payload['recovery_attempts']) ? absint($queue_payload['recovery_attempts']) : 0;
        $queued_at = !empty($queue_payload['queued_at']) ? absint($queue_payload['queued_at']) : $now;

        if ($attempts >= $this->get_generated_map_recovery_attempt_limit() && ($now - $queued_at) >= 120) {
            wp_clear_scheduled_hook(self::GENERATED_MAP_BACKGROUND_HOOK, [$post_id]);
            $this->update_generated_map_status(
                $post_id,
                'error',
                [
                    'stage' => 'map',
                    'message' => __('Die Hintergrund-Generierung wurde mehrfach eingeplant, aber nicht ausgeführt. Bitte manuell anstoßen oder WP-Cron prüfen.', 'feuer-einsatzberichte'),
                    'scheduled_for' => 0,
                    'reason' => 'cron_stalled',
                ]
            );

            return -1;
        }

        $scheduled_for = $now + $this->get_generated_map_recovery_delay_seconds();

        wp_clear_scheduled_hook(self::GENERATED_MAP_BACKGROUND_HOOK, [$post_id]);
        if (!wp_schedule_single_event($scheduled_for, self::GENERATED_MAP_BACKGROUND_HOOK, [$post_id])) {
            $existing_event = wp_next_scheduled(self::GENERATED_MAP_BACKGROUND_HOOK, [$post_id]);
            if (!$existing_event) {
                $queue_payload['recovery_attempts'] = $attempts + 1;
                update_post_meta($post_id, self::GENERATED_MAP_QUEUE_META, $queue_payload);
                $this->update_generated_map_status($post_id, 'error', [
                    'stage' => 'map',
                    'message' => __('Die Karten-Generierung konnte nicht erneut eingeplant werden. Bitte WP-Cron prüfen.', 'feuer-einsatzberichte'),
                    'scheduled_for' => 0,
                    'reason' => 'cron_schedule_failed',
                ]);
                return -1;
            }
            $scheduled_for = (int) $existing_event;
        }

        $queue_payload['queued_at'] = isset($queue_payload['queued_at']) ? absint($queue_payload['queued_at']) : $now;
        $queue_payload['scheduled_for'] = $scheduled_for;
        $queue_payload['reason'] = 'recovery';
        $queue_payload['recovery_attempts'] = $attempts + 1;
        update_post_meta($post_id, self::GENERATED_MAP_QUEUE_META, $queue_payload);

        $this->update_generated_map_status(
            $post_id,
            'queued',
            [
                'stage' => 'map',
                'message' => __('Die Karten-Generierung wurde erneut im Hintergrund eingeplant.', 'feuer-einsatzberichte'),
                'scheduled_for' => $scheduled_for,
                'reason' => 'recovery',
            ]
        );

        if (function_exists('spawn_cron')) {
            spawn_cron(time());
        }

        return $scheduled_for;
    }

    private function maybe_recover_missing_generated_map_queue($post_id, $status_payload = []) {
        $post_id = absint($post_id);

        if (!$post_id || $this->has_generated_map_asset($post_id)) {
            return false;
        }

        if (1 !== (int) get_option('feu_einsatz_auto_map_image', 1)) {
            return false;
        }

        if (get_post_meta($post_id, self::GENERATED_MAP_QUEUE_META, true)) {
            return false;
        }

        if (wp_next_scheduled(self::GENERATED_MAP_BACKGROUND_HOOK, [$post_id])) {
            return false;
        }

        $street = trim((string) get_post_meta($post_id, '_feu_einsatz_strasse', true));
        $plz = trim((string) get_post_meta($post_id, '_feu_einsatz_plz', true));
        $city = trim((string) get_post_meta($post_id, '_feu_einsatz_stadt', true));
        $publish_hold = get_post_meta($post_id, self::GENERATED_MAP_PUBLISH_HOLD_META, true);
        $status_key = !empty($status_payload['status']) ? sanitize_key((string) $status_payload['status']) : '';
        $stage = !empty($status_payload['stage']) ? sanitize_key((string) $status_payload['stage']) : '';

        if ('error' === $status_key && 'cron_schedule_failed' === ($status_payload['reason'] ?? '')) {
            return false;
        }

        if ('' === $street) {
            return false;
        }

        if (
            !is_array($publish_hold)
            && !('queued' === $status_key && in_array($stage, ['geocode', 'map'], true))
        ) {
            return false;
        }

        return $this->maybe_queue_generated_map_preview_generation(
            $post_id,
            $street,
            $plz,
            $city,
            true,
            $this->get_generated_map_generation_delay_seconds(),
            'status_recovery'
        );
    }

    public function get_generated_map_admin_status($post_id) {
        $post_id = absint($post_id);

        if (!$post_id) {
            return [
                'status' => 'idle',
                'stage' => '',
                'class_name' => '',
                'message' => '',
                'scheduled_for' => 0,
                'scheduled_for_display' => '',
            ];
        }

        if ('hidden' === FEU_Einsatz_Template_Helpers::get_report_map_public_precision($post_id)) {
            return [
                'status' => 'privacy_hidden',
                'stage' => '',
                'class_name' => 'feu-einsatz-map-generation-status feu-einsatz-map-generation-status--privacy-hidden',
                'message' => __('Öffentliche Karte und automatisch erzeugtes Kartenbild sind für diesen Bericht deaktiviert.', 'feuer-einsatzberichte'),
                'scheduled_for' => 0,
                'scheduled_for_display' => '',
            ];
        }

        $queue_payload = get_post_meta($post_id, self::GENERATED_MAP_QUEUE_META, true);
        $queue_payload = is_array($queue_payload) ? $queue_payload : [];
        $status_payload = $this->get_generated_map_status_payload($post_id);
        $lock_active = $this->is_generated_map_process_locked($post_id);
        $has_generated_asset = $this->has_generated_map_asset($post_id);
        $has_thumbnail_fallback = !$has_generated_asset && $this->has_generated_map_thumbnail_fallback($post_id);
        $scheduled_for = 0;
        $status = 'idle';
        $message = '';
        $stage = isset($status_payload['stage']) ? sanitize_key((string) $status_payload['stage']) : '';

        if ($lock_active) {
            $status = 'processing';
            $message = __('Kartenbild wird gerade im Hintergrund erstellt.', 'feuer-einsatzberichte');
        } elseif (empty($queue_payload) && $has_generated_asset) {
            if (!empty($status_payload)) {
                delete_post_meta($post_id, self::GENERATED_MAP_STATUS_META);
            }

            $status = 'ready';
            $message = __('Kartenbild ist aktuell.', 'feuer-einsatzberichte');
        } elseif (
            empty($queue_payload)
            && !empty($status_payload['status'])
            && 'geocode' === $stage
            && 'queued' === sanitize_key((string) $status_payload['status'])
            && absint(wp_next_scheduled(self::BACKGROUND_GEOCODE_HOOK, [$post_id])) > 0
        ) {
            $status = 'queued';
            $scheduled_for = absint(wp_next_scheduled(self::BACKGROUND_GEOCODE_HOOK, [$post_id]));
            $message = __('Adresse wird im Hintergrund vorbereitet. Das Kartenbild folgt automatisch.', 'feuer-einsatzberichte');
        } elseif (!empty($queue_payload)) {
            $queue_street = isset($queue_payload['street']) ? (string) $queue_payload['street'] : '';
            $queue_plz = isset($queue_payload['plz']) ? (string) $queue_payload['plz'] : '';
            $queue_city = isset($queue_payload['city']) ? (string) $queue_payload['city'] : '';

            if ($this->has_current_generated_map_signature($post_id, $queue_street, $queue_plz, $queue_city)) {
                $this->clear_generated_map_queue($post_id);
                $status = 'ready';
                $message = __('Kartenbild ist aktuell.', 'feuer-einsatzberichte');
            } else {
                $scheduled_for = $this->maybe_recover_generated_map_schedule($post_id, $queue_payload);

                if ($scheduled_for < 0) {
                    $status_payload = $this->get_generated_map_status_payload($post_id);
                    $status = 'error';
                    $message = isset($status_payload['message']) ? trim((string) $status_payload['message']) : '';
                    $scheduled_for = 0;
                } else {
                    if (!$scheduled_for) {
                        $scheduled_for = absint(wp_next_scheduled(self::GENERATED_MAP_BACKGROUND_HOOK, [$post_id]));
                    }

                    if (!$scheduled_for && !empty($queue_payload['scheduled_for'])) {
                        $scheduled_for = absint($queue_payload['scheduled_for']);
                    }

                    $status = 'queued';
                    $stage = !empty($status_payload['stage']) ? sanitize_key((string) $status_payload['stage']) : 'map';
                    $message = 'geocode' === $stage
                        ? __('Adresse wird im Hintergrund vorbereitet. Das Kartenbild folgt automatisch.', 'feuer-einsatzberichte')
                        : __('Kartenbild wird im Hintergrund erstellt.', 'feuer-einsatzberichte');
                }
            }
        } elseif ($this->maybe_recover_missing_generated_map_queue($post_id, $status_payload)) {
            $queue_payload = get_post_meta($post_id, self::GENERATED_MAP_QUEUE_META, true);
            $scheduled_for = is_array($queue_payload) && !empty($queue_payload['scheduled_for'])
                ? absint($queue_payload['scheduled_for'])
                : absint(wp_next_scheduled(self::GENERATED_MAP_BACKGROUND_HOOK, [$post_id]));
            $status = 'queued';
            $stage = 'map';
            $message = __('Kartenbild wird im Hintergrund erstellt.', 'feuer-einsatzberichte');
        } elseif (!empty($status_payload['status'])) {
            $status = sanitize_key((string) $status_payload['status']);
            $message = isset($status_payload['message']) ? trim((string) $status_payload['message']) : '';
            $scheduled_for = !empty($status_payload['scheduled_for']) ? absint($status_payload['scheduled_for']) : 0;
            $stage = isset($status_payload['stage']) ? sanitize_key((string) $status_payload['stage']) : '';
        }

        if ('queued' === $status && $scheduled_for > 0) {
            $message .= ' ' . sprintf(
                __('Geplant für %s.', 'feuer-einsatzberichte'),
                wp_date(get_option('date_format') . ' ' . get_option('time_format'), $scheduled_for)
            );
        } elseif ('error' === $status && '' === $message) {
            $message = __('Kartenbild konnte nicht automatisch erstellt werden. Bitte erneut anstoßen.', 'feuer-einsatzberichte');
        } elseif ('ready' === $status && '' === $message) {
            $message = __('Kartenbild ist aktuell.', 'feuer-einsatzberichte');
        } elseif ('processing' === $status && 'geocode' === $stage) {
            $message = __('Adresse wird gerade im Hintergrund vorbereitet.', 'feuer-einsatzberichte');
        }

        if ('error' === $status && $has_thumbnail_fallback) {
            $message = __('Ein vorhandenes Kartenbild bleibt sichtbar. Die letzte Aktualisierung konnte jedoch nicht abgeschlossen werden. Bitte erneut generieren.', 'feuer-einsatzberichte');
        }

        if ('ready' === $status && !$has_generated_asset) {
            $status = FEU_Einsatz_Template_Helpers::has_saved_generated_map_file($post_id) ? 'stale' : 'missing';
            $message = 'stale' === $status
                ? __('Kartenbild vorhanden, aber nicht aktuell. Bitte gezielt erneut generieren.', 'feuer-einsatzberichte')
                : __('Kartenbild-Datei fehlt. Bitte erneut generieren.', 'feuer-einsatzberichte');
        }

        $publish_hold = get_post_meta($post_id, self::GENERATED_MAP_PUBLISH_HOLD_META, true);

        if (
            is_array($publish_hold)
            && !empty($publish_hold['target_status'])
            && in_array($status, ['queued', 'processing', 'error'], true)
        ) {
            $message = trim($message . ' ' . __('Der Bericht wird erst nach erfolgreicher Kartenbild-Generierung veröffentlicht.', 'feuer-einsatzberichte'));
        }

        $visual_status = ('error' === $status && $has_thumbnail_fallback) || 'stale' === $status ? 'warning' : $status;

        return [
            'status' => $status,
            'stage' => $stage,
            'class_name' => 'feu-einsatz-map-generation-status feu-einsatz-map-generation-status--' . $visual_status,
            'message' => trim($message),
            'has_thumbnail_fallback' => $has_thumbnail_fallback,
            'scheduled_for' => $scheduled_for,
            'scheduled_for_display' => $scheduled_for > 0
                ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $scheduled_for)
                : '',
        ];
    }

    private function schedule_generated_map_rebuild_for_post($post_id, $delay_seconds = 5, $reason = 'bulk_privacy_rebuild') {
        $post_id = absint($post_id);

        if (!$post_id) {
            return false;
        }

        $strasse = trim((string) get_post_meta($post_id, '_feu_einsatz_strasse', true));
        $plz = trim((string) get_post_meta($post_id, '_feu_einsatz_plz', true));
        $stadt = trim((string) get_post_meta($post_id, '_feu_einsatz_stadt', true));

        if ('' === $strasse) {
            return false;
        }

        if ('' === $stadt) {
            $stadt = 'Hamburg';
        }

        return $this->queue_map_preview_generation(
            $post_id,
            $strasse,
            $plz,
            $stadt,
            true,
            max(5, absint($delay_seconds)),
            $reason
        );
    }

    public function queue_bulk_generated_map_rebuild($filters = []) {
        if (!self::current_user_can_access_plugin_section('settings')) {
            return [
                'candidates' => 0,
                'scheduled' => 0,
                'skipped' => 0,
                'filters' => [
                    'date_from' => '',
                    'date_to' => '',
                ],
            ];
        }

        $filters = $this->normalize_generated_map_rebuild_filters($filters);
        $candidate_ids = $this->get_generated_map_rebuild_candidate_post_ids($filters);
        $scheduled = 0;
        $skipped = 0;
        $reason = ('' !== $filters['date_from'] || '' !== $filters['date_to'])
            ? 'bulk_privacy_rebuild_period'
            : 'bulk_privacy_rebuild';

        foreach ($candidate_ids as $post_id) {
            $delay_seconds = 5 + ($scheduled * 5);

            if ($this->schedule_generated_map_rebuild_for_post($post_id, $delay_seconds, $reason)) {
                $scheduled++;
            } else {
                $skipped++;
            }
        }

        if ($scheduled > 0 && function_exists('spawn_cron')) {
            spawn_cron(time());
        }

        return [
            'candidates' => count($candidate_ids),
            'scheduled' => $scheduled,
            'skipped' => $skipped,
            'filters' => $filters,
        ];
    }

    private function save_teilnehmer($post_id) {
        $existing_teilnehmer = get_post_meta($post_id, '_feu_einsatz_teilnehmer', true);
        if (!is_array($existing_teilnehmer)) {
            $existing_teilnehmer = [];
        }
        $all_functions = get_option('feu_einsatz_functions', FEU_Einsatz_Installer::get_default_functions());
        $existing_ids = array_map('intval', array_column($existing_teilnehmer, 'id'));

        if (!isset($_POST['feu_einsatz_teilnehmer']) || !is_array($_POST['feu_einsatz_teilnehmer'])) {
            delete_post_meta($post_id, '_feu_einsatz_teilnehmer');
            $this->db->save_participant_stats($post_id, []);
            return;
        }

        $raw_teilnehmer = wp_unslash($_POST['feu_einsatz_teilnehmer']);
        $unique_teilnehmer = [];

        foreach ($raw_teilnehmer as $item) {
            $id = isset($item['id']) ? absint($item['id']) : 0;
            if (!$id) {
                continue;
            }

            $participant = $this->db->get_participant($id);
            if (!$participant) {
                continue;
            }

            $is_locked_for_new_assignment = (!empty($participant->is_archived) || !empty($participant->is_deleted))
                && !in_array($id, $existing_ids, true);

            if ($is_locked_for_new_assignment) {
                continue;
            }

            $funktion = isset($item['funktion']) ? sanitize_text_field($item['funktion']) : '';
            $participant_defaults = !empty($participant->default_functions) && is_array($participant->default_functions)
                ? $participant->default_functions
                : [];
            $funktion = FEU_Einsatz_Installer::resolve_assignment_function($funktion, $participant_defaults, $all_functions);

            $unique_teilnehmer[$id] = [
                'id' => $id,
                'funktion' => $funktion,
            ];
        }

        $teilnehmer = array_values($unique_teilnehmer);

        update_post_meta($post_id, '_feu_einsatz_teilnehmer', $teilnehmer);
        $this->db->save_participant_stats($post_id, $teilnehmer);
    }

    private function save_organisationen($post_id) {
        $existing_organisationen = get_post_meta($post_id, '_feu_einsatz_organisationen', true);
        if (!is_array($existing_organisationen)) {
            $existing_organisationen = [];
        }
        $existing_ids = array_map('intval', $existing_organisationen);

        if (!isset($_POST['feu_einsatz_organisationen']) || !is_array($_POST['feu_einsatz_organisationen'])) {
            delete_post_meta($post_id, '_feu_einsatz_organisationen');
            return;
        }

        $raw_organisationen = array_values(array_filter(array_map('absint', wp_unslash($_POST['feu_einsatz_organisationen']))));
        $unique_organisationen = [];

        foreach ($raw_organisationen as $organization_id) {
            $organization = $this->db->get_organization($organization_id);

            if (!$organization) {
                continue;
            }

            $is_locked_for_new_assignment = !empty($organization->is_archived)
                && !in_array($organization_id, $existing_ids, true);

            if ($is_locked_for_new_assignment) {
                continue;
            }

            $unique_organisationen[$organization_id] = $organization_id;
        }

        $organisationen = array_values($unique_organisationen);
        $this->db->save_einsatz_organizations($post_id, $organisationen);
    }

    private function is_valid_gallery_attachment(int $attachment_id): bool {
        return 'attachment' === get_post_type($attachment_id)
            && 'trash' !== get_post_status($attachment_id)
            && 0 === strpos((string) get_post_mime_type($attachment_id), 'image/')
            && current_user_can('edit_post', $attachment_id);
    }

    private function save_gallery($post_id) {
        $old_gallery_ids = (array) get_post_meta($post_id, '_feu_einsatz_gallery', true);

        if (!isset($_POST['feu_einsatz_gallery_ids'])) {
            delete_post_meta($post_id, '_feu_einsatz_gallery');
            $this->maybe_remove_gallery_thumbnail($post_id, $old_gallery_ids);
            return [];
        }

        $gallery_ids = explode(',', sanitize_text_field(wp_unslash($_POST['feu_einsatz_gallery_ids'])));
        $gallery_ids = array_values(array_unique(array_filter(array_map('absint', $gallery_ids))));
        $gallery_ids = array_values(array_filter($gallery_ids, [$this, 'is_valid_gallery_attachment']));

        if (empty($gallery_ids)) {
            delete_post_meta($post_id, '_feu_einsatz_gallery');
            $this->maybe_remove_gallery_thumbnail($post_id, $old_gallery_ids);
            return [];
        }

        update_post_meta($post_id, '_feu_einsatz_gallery', $gallery_ids);
        $this->maybe_remove_gallery_thumbnail($post_id, $gallery_ids);

        if (class_exists('FEU_Einsatz_Image_Protection')) {
            FEU_Einsatz_Image_Protection::prime_attachment_cache($gallery_ids);
        }

        return $gallery_ids;
    }

    private function maybe_remove_gallery_thumbnail($post_id, array $gallery_ids) {
        if (empty($gallery_ids)) {
            return;
        }

        $current_thumbnail_id = (int) get_post_thumbnail_id($post_id);

        if ($current_thumbnail_id > 0 && in_array($current_thumbnail_id, $gallery_ids, true)) {
            delete_post_thumbnail($post_id);
        }
    }

    private function maybe_prime_street_geometry_cache($post_id, $strasse = '') {
        $strasse = trim((string) $strasse);

        if ('' === $strasse) {
            $strasse = trim((string) get_post_meta($post_id, '_feu_einsatz_strasse', true));
        }

        if ('' === $strasse) {
            return false;
        }

        return (bool) $this->get_map_preview_geometry($post_id);
    }

    private function is_pedestrian_map_preview_highway($highway) {
        return in_array(
            sanitize_key((string) $highway),
            ['pedestrian', 'footway', 'path', 'steps', 'corridor', 'cycleway', 'track'],
            true
        );
    }

    private function get_map_preview_segment_points($segment) {
        if (is_array($segment) && isset($segment['points']) && is_array($segment['points'])) {
            $segment = $segment['points'];
        }

        $points = [];

        foreach ((array) $segment as $point) {
            if (!is_array($point)) {
                continue;
            }
            $latitude = $point['lat'] ?? $point['latitude'] ?? $point[0] ?? null;
            $longitude = $point['lng'] ?? $point['lon'] ?? $point['longitude'] ?? $point[1] ?? null;
            if (!is_numeric($latitude) || !is_numeric($longitude) || abs((float) $latitude) > 90 || abs((float) $longitude) > 180) {
                continue;
            }
            $candidate = [round((float) $latitude, 6), round((float) $longitude, 6)];
            $last_point = !empty($points) ? $points[count($points) - 1] : null;

            if ($last_point && $last_point[0] === $candidate[0] && $last_point[1] === $candidate[1]) {
                continue;
            }

            $points[] = $candidate;
        }

        return count($points) > 1 ? $points : [];
    }

    private function get_map_preview_segment_kind($segment) {
        if (is_array($segment) && isset($segment['kind'])) {
            $kind = sanitize_key((string) $segment['kind']);

            if (in_array($kind, ['road', 'pedestrian'], true)) {
                return $kind;
            }
        }

        if (is_array($segment) && isset($segment['highway'])) {
            return $this->is_pedestrian_map_preview_highway($segment['highway']) ? 'pedestrian' : 'road';
        }

        return 'road';
    }

    private function normalize_map_preview_geometry($geometry) {
        $normalized_geometry = [];

        foreach ((array) $geometry as $segment) {
            $points = $this->get_map_preview_segment_points($segment);

            if (count($points) < 2) {
                continue;
            }

            $normalized_geometry[] = [
                'points' => $points,
                'kind' => $this->get_map_preview_segment_kind($segment),
            ];
        }

        return $normalized_geometry;
    }

    private function get_generated_map_thumbnail_id($post_id) {
        $generated_thumbnail_id = absint(get_post_meta($post_id, self::GENERATED_MAP_THUMBNAIL_META, true));

        if ($generated_thumbnail_id > 0) {
            if ('1' === get_post_meta($generated_thumbnail_id, self::GENERATED_MAP_ATTACHMENT_META, true)) {
                return $generated_thumbnail_id;
            }

            delete_post_meta($post_id, self::GENERATED_MAP_THUMBNAIL_META);
        }

        $current_thumbnail_id = (int) get_post_thumbnail_id($post_id);
        if (!$current_thumbnail_id) {
            return 0;
        }

        if ('1' === get_post_meta($current_thumbnail_id, self::GENERATED_MAP_ATTACHMENT_META, true)) {
            update_post_meta($post_id, self::GENERATED_MAP_THUMBNAIL_META, $current_thumbnail_id);
            return $current_thumbnail_id;
        }

        $attached_file = get_attached_file($current_thumbnail_id);
        if (
            $attached_file
            && (
                0 === strpos(wp_basename($attached_file), 'einsatzort-' . $post_id . '-')
                || 0 === strpos(wp_basename($attached_file), 'feuer-einsatzberichte-map-' . $post_id . '-')
            )
        ) {
            update_post_meta($post_id, self::GENERATED_MAP_THUMBNAIL_META, $current_thumbnail_id);
            update_post_meta($current_thumbnail_id, self::GENERATED_MAP_ATTACHMENT_META, '1');
            return $current_thumbnail_id;
        }

        return 0;
    }

    private function is_generated_map_thumbnail_current($post_id) {
        $generated_thumbnail_id = $this->get_generated_map_thumbnail_id($post_id);
        $current_thumbnail_id = (int) get_post_thumbnail_id($post_id);

        return $generated_thumbnail_id > 0 && $generated_thumbnail_id === $current_thumbnail_id;
    }

    private function cleanup_previous_generated_map_thumbnail($post_id, $new_attachment_id = 0) {
        $previous_attachment_id = $this->get_generated_map_thumbnail_id($post_id);

        if (!$previous_attachment_id || $previous_attachment_id === $new_attachment_id) {
            if ($new_attachment_id > 0) {
                update_post_meta($post_id, self::GENERATED_MAP_THUMBNAIL_META, $new_attachment_id);
            }

            return;
        }

        if ((int) get_post_thumbnail_id($post_id) === $previous_attachment_id) {
            delete_post_thumbnail($post_id);
        }

        if ('1' === get_post_meta($previous_attachment_id, self::GENERATED_MAP_ATTACHMENT_META, true)) {
            wp_delete_attachment($previous_attachment_id, true);
        }

        if ($new_attachment_id > 0) {
            update_post_meta($post_id, self::GENERATED_MAP_THUMBNAIL_META, $new_attachment_id);
            return;
        }

        delete_post_meta($post_id, self::GENERATED_MAP_THUMBNAIL_META);
    }

    private function cleanup_generated_map_preview_file($post_id) {
        $preview_file = get_post_meta($post_id, self::GENERATED_MAP_PREVIEW_FILE_META, true);

        if ($preview_file && file_exists($preview_file)) {
            @unlink($preview_file);
        }

        delete_post_meta($post_id, self::GENERATED_MAP_PREVIEW_FILE_META);
        delete_post_meta($post_id, self::GENERATED_MAP_PREVIEW_URL_META);
        delete_post_meta($post_id, self::GENERATED_MAP_PREVIEW_REVISION_META);
        $this->report_share->invalidate_share_card_cache((int) $post_id);
    }

    private function delete_generated_map_assets($post_id, $clear_status = true) {
        $post_id = absint($post_id);

        if (!$post_id) {
            return;
        }

        $this->clear_generated_map_queue($post_id, $clear_status);
        $this->clear_background_geocode_schedule($post_id);
        $this->clear_generated_map_publish_hold($post_id);
        $this->report_share->clear_share_card_generation($post_id);
        $this->cleanup_previous_generated_map_thumbnail($post_id);
        $this->cleanup_generated_map_preview_file($post_id);
        delete_post_meta($post_id, self::GENERATED_MAP_SIGNATURE_META);
    }

    private function should_assign_generated_map_as_featured_image($post_id) {
        $post_id = absint($post_id);
        $thumbnail_id = (int) get_post_thumbnail_id($post_id);

        return $post_id > 0 && (!$thumbnail_id || FEU_Einsatz_Template_Helpers::is_generated_map_attachment($thumbnail_id, $post_id));
    }

    private function maybe_generate_map_preview_image($post_id, $strasse, $plz = '', $stadt = 'Hamburg', $force = false, $context = []) {
        $post_id = absint($post_id);
        $strasse = trim((string) $strasse);

        if ('hidden' === FEU_Einsatz_Template_Helpers::get_report_map_public_precision($post_id)) {
            return new WP_Error(
                'feu_einsatz_map_hidden',
                __('Für diesen Bericht ist keine öffentliche Karte freigegeben.', 'feuer-einsatzberichte')
            );
        }

        $uses_manual_coordinates = 'coordinates' === FEU_Einsatz_Template_Helpers::get_report_map_location_mode($post_id)
            && '' !== $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_latitude', true), 'lat')
            && '' !== $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_longitude', true), 'lng');

        if ($post_id < 1 || ('' === $strasse && !$uses_manual_coordinates)) {
            return false;
        }

        $hausnummer = (string) get_post_meta($post_id, '_feu_einsatz_hausnummer', true);
        $address = __('Ungefährer Einsatzbereich', 'feuer-einsatzberichte');
        $context = wp_parse_args((array) $context, [
            'street' => $strasse,
            'house_number' => $hausnummer,
            'plz' => $plz,
            'city' => $stadt,
        ]);

        return $this->generate_map_image($post_id, $address, $context);
    }

    private function get_generated_map_process_lock_key($post_id) {
        return self::GENERATED_MAP_PROCESS_LOCK_PREFIX . absint($post_id);
    }

    private function is_generated_map_process_locked($post_id) {
        $expires_at = (int) get_option($this->get_generated_map_process_lock_key($post_id), 0);

        if ($expires_at > time()) {
            return true;
        }

        if ($expires_at > 0) {
            delete_option($this->get_generated_map_process_lock_key($post_id));
        }

        return false;
    }

    private function acquire_generated_map_process_lock($post_id) {
        $lock_key = $this->get_generated_map_process_lock_key($post_id);
        $expires_at = time() + (defined('MINUTE_IN_SECONDS') ? MINUTE_IN_SECONDS * 10 : 600);

        if (add_option($lock_key, $expires_at, '', false)) {
            return true;
        }

        if (!$this->is_generated_map_process_locked($post_id)) {
            return add_option($lock_key, $expires_at, '', false);
        }

        return false;
    }

    private function release_generated_map_process_lock($post_id) {
        $lock_key = $this->get_generated_map_process_lock_key($post_id);
        delete_option($lock_key);
        delete_transient($lock_key);
    }

    private function register_shutdown_map_preview_generation($post_id) {
        static $registered_post_ids = [];

        $post_id = absint($post_id);

        if (!$post_id || isset($registered_post_ids[$post_id])) {
            return;
        }

        $registered_post_ids[$post_id] = true;

        register_shutdown_function(function () use ($post_id) {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            $this->handle_background_map_preview_generation($post_id);
        });
    }

    private function queue_map_preview_generation($post_id, $strasse, $plz = '', $stadt = 'Hamburg', $force = false, $delay_seconds = null, $reason = 'save') {
        $post_id = absint($post_id);
        $strasse = trim((string) $strasse);
        $plz = trim((string) $plz);
        $stadt = trim((string) $stadt);
        $delay_seconds = null === $delay_seconds ? $this->get_generated_map_generation_delay_seconds() : absint($delay_seconds);

        $uses_manual_coordinates = 'coordinates' === FEU_Einsatz_Template_Helpers::get_report_map_location_mode($post_id)
            && '' !== $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_latitude', true), 'lat')
            && '' !== $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_longitude', true), 'lng');

        if (!$post_id || ('' === $strasse && !$uses_manual_coordinates)) {
            return false;
        }

        if ('' === $stadt) {
            $stadt = 'Hamburg';
        }

        $signature = $this->build_generated_map_signature($strasse, $plz, $stadt, $post_id);
        $scheduled_for = time() + max(0, $delay_seconds);

        update_post_meta($post_id, self::GENERATED_MAP_QUEUE_META, [
            'street' => $strasse,
            'plz' => $plz,
            'city' => $stadt,
            'signature' => $signature,
            'force' => !empty($force) ? 1 : 0,
            'queued_at' => time(),
            'scheduled_for' => $scheduled_for,
            'reason' => sanitize_key((string) $reason),
        ]);

        wp_clear_scheduled_hook(self::GENERATED_MAP_BACKGROUND_HOOK, [$post_id]);
        if (!wp_schedule_single_event($scheduled_for, self::GENERATED_MAP_BACKGROUND_HOOK, [$post_id])) {
            $existing_event = wp_next_scheduled(self::GENERATED_MAP_BACKGROUND_HOOK, [$post_id]);
            if (!$existing_event) {
                delete_post_meta($post_id, self::GENERATED_MAP_QUEUE_META);
                $this->update_generated_map_status($post_id, 'error', [
                    'stage' => 'map',
                    'message' => __('Das Kartenbild konnte nicht im Hintergrund eingeplant werden. Bitte erneut generieren oder WP-Cron prüfen.', 'feuer-einsatzberichte'),
                    'scheduled_for' => 0,
                    'reason' => 'cron_schedule_failed',
                ]);
                return false;
            }
            $scheduled_for = (int) $existing_event;
        }
        $this->update_generated_map_status(
            $post_id,
            'queued',
            [
                'stage' => 'map',
                'message' => __('Kartenbild wird im Hintergrund erstellt.', 'feuer-einsatzberichte'),
                'scheduled_for' => $scheduled_for,
                'reason' => sanitize_key((string) $reason),
            ]
        );

        if ($delay_seconds <= 60 && function_exists('spawn_cron')) {
            spawn_cron(time());
        }

        return true;
    }

    public function handle_background_map_preview_generation($post_id) {
        $post_id = absint($post_id);

        if (!$post_id || !$this->acquire_generated_map_process_lock($post_id)) {
            return;
        }

        try {
            $post = get_post($post_id);

            if (!($post instanceof WP_Post) || 'trash' === $post->post_status) {
                $this->clear_generated_map_queue($post_id, true);
                return;
            }

        $queue_payload = get_post_meta($post_id, self::GENERATED_MAP_QUEUE_META, true);
        $strasse = is_array($queue_payload) && isset($queue_payload['street'])
            ? trim((string) $queue_payload['street'])
            : trim((string) get_post_meta($post_id, '_feu_einsatz_strasse', true));
        $plz = is_array($queue_payload) && isset($queue_payload['plz'])
            ? trim((string) $queue_payload['plz'])
            : trim((string) get_post_meta($post_id, '_feu_einsatz_plz', true));
        $stadt = is_array($queue_payload) && isset($queue_payload['city'])
            ? trim((string) $queue_payload['city'])
            : trim((string) get_post_meta($post_id, '_feu_einsatz_stadt', true));
        $force = is_array($queue_payload) && !empty($queue_payload['force']);

        if (empty($queue_payload)
            && FEU_Einsatz_Template_Helpers::has_saved_generated_map_file($post_id)
            && !$this->has_current_generated_map_signature($post_id, $strasse, $plz, $stadt)) {
            $this->update_generated_map_status($post_id, 'stale', [
                'stage' => 'map',
                'message' => __('Ein vorhandenes Kartenbild benötigt eine gezielte Aktualisierung. Keine automatische Neuerstellung beim Seitenaufruf.', 'feuer-einsatzberichte'),
            ]);
            return;
        }

        $uses_manual_coordinates = 'coordinates' === FEU_Einsatz_Template_Helpers::get_report_map_location_mode($post_id)
            && '' !== $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_latitude', true), 'lat')
            && '' !== $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_longitude', true), 'lng');

        if ('' === $strasse && !$uses_manual_coordinates) {
            $this->clear_generated_map_queue($post_id, true);
            return;
        }

        if (!$force && $this->has_current_generated_map_signature($post_id, $strasse, $plz, $stadt)) {
            $this->clear_generated_map_queue($post_id);
            $this->maybe_release_deferred_publication($post_id);
            $this->update_generated_map_status(
                $post_id,
                'ready',
                [
                    'stage' => 'map',
                    'message' => __('Kartenbild ist bereits aktuell.', 'feuer-einsatzberichte'),
                    'completed_at' => time(),
                ]
            );
            return;
        }

        if ('' === $stadt) {
            $stadt = 'Hamburg';
        }

        $this->update_generated_map_status(
            $post_id,
            'processing',
            [
                'stage' => 'map',
                'message' => __('Kartenbild wird gerade im Hintergrund erstellt.', 'feuer-einsatzberichte'),
            ]
        );

        $result = $this->maybe_generate_map_preview_image(
            $post_id,
            $strasse,
            $plz,
            $stadt,
            $force,
            $this->build_map_preview_generation_context($post_id, $strasse, $plz, $stadt, null, [
                'allow_focused_geometry_refresh' => false,
                'allow_remote_geometry_prime' => true,
                'prefer_local_canvas' => false,
                'fast_tile_mode' => true,
            ])
        );

        if (is_wp_error($result)) {
            FEU_Einsatz_Logger::log_runtime_error(
                'report_map_background_generation_failed',
                __('Kartenbild konnte nicht im Hintergrund generiert werden.', 'feuer-einsatzberichte'),
                [
                    'post_id' => $post_id,
                    'street' => $strasse,
                    'message' => $result->get_error_message(),
                ]
            );
            $this->clear_generated_map_queue($post_id);
            $this->update_generated_map_status(
                $post_id,
                'error',
                [
                    'stage' => 'map',
                    'message' => __('Kartenbild konnte nicht automatisch erstellt werden. Bitte erneut anstoßen.', 'feuer-einsatzberichte'),
                    'last_error' => $result->get_error_message(),
                ]
            );
            return;
        }

        $this->clear_generated_map_queue($post_id);
        $publication_released = $this->maybe_release_deferred_publication($post_id);
        $this->update_generated_map_status(
            $post_id,
            'ready',
            [
                'stage' => 'map',
                'message' => $publication_released
                    ? __('Kartenbild wurde erstellt und der Bericht freigegeben.', 'feuer-einsatzberichte')
                    : __('Kartenbild wurde im Hintergrund erfolgreich aktualisiert.', 'feuer-einsatzberichte'),
                'completed_at' => time(),
            ]
        );
        } catch (Throwable $error) {
            $this->clear_generated_map_queue($post_id);
            $this->update_generated_map_status(
                $post_id,
                'error',
                [
                    'stage' => 'map',
                    'message' => __('Kartenbild konnte wegen eines internen Fehlers nicht erstellt werden.', 'feuer-einsatzberichte'),
                    'last_error' => $error->getMessage(),
                ]
            );
            FEU_Einsatz_Logger::log_runtime_error(
                'report_map_background_generation_exception',
                __('Interner Fehler bei der Kartenbild-Generierung.', 'feuer-einsatzberichte'),
                [
                    'post_id' => $post_id,
                    'message' => $error->getMessage(),
                ]
            );
        } finally {
            $this->release_generated_map_process_lock($post_id);
        }
    }

    private function get_map_image_coordinates($post_id, $address = '', $context = []) {
        $preview_context = $this->get_map_preview_context($post_id, $context);
        $coordinates = !empty($preview_context['coordinates']) ? $preview_context['coordinates'] : false;

        if ($coordinates) {
            return $coordinates;
        }

        return new WP_Error(
            'feu_einsatz_missing_coordinates',
            __('Die Kartenvorschau konnte nicht erzeugt werden. Bitte prüfen Sie Adresse oder Koordinaten in den Einsatzdetails.', 'feuer-einsatzberichte')
        );
    }

    private function get_map_preview_context($post_id, $context = []) {
        $context = wp_parse_args($context, [
            'street' => '',
            'house_number' => '',
            'plz' => '',
            'city' => '',
            'latitude' => '',
            'longitude' => '',
            'geometry_payload' => false,
            'skip_remote_geometry' => false,
            'allow_remote_geocode' => true,
        ]);

        $stored_street = trim((string) get_post_meta($post_id, '_feu_einsatz_strasse', true));
        $stored_house_number = trim((string) get_post_meta($post_id, '_feu_einsatz_hausnummer', true));
        $stored_plz = trim((string) get_post_meta($post_id, '_feu_einsatz_plz', true));
        $stored_city = trim((string) get_post_meta($post_id, '_feu_einsatz_stadt', true));

        if ('' === $stored_city) {
            $stored_city = 'Hamburg';
        }

        $street = trim((string) $context['street']);
        $house_number = trim((string) $context['house_number']);
        $plz = trim((string) $context['plz']);
        $city = trim((string) $context['city']);

        if ('' === $street) {
            $street = $stored_street;
        }

        if ('' === $plz) {
            $plz = $stored_plz;
        }

        if ('' === $house_number) {
            $house_number = $stored_house_number;
        }

        if ('' === $city) {
            $city = $stored_city;
        }

        if ('' === $city) {
            $city = 'Hamburg';
        }

        $uses_saved_address = $street === $stored_street
            && $house_number === $stored_house_number
            && $plz === $stored_plz
            && $city === $stored_city;
        $coordinates = false;
        $primed_map_data = false;
        $location_mode = FEU_Einsatz_Template_Helpers::get_report_map_location_mode($post_id);
        $highlight_settings = FEU_Einsatz_Template_Helpers::get_report_street_highlight_settings($post_id);

        // Length and radius must use the exact house-number coordinate. This
        // intentionally runs before cached coordinates are read, because old
        // reports may still hold a historic street-centre coordinate.
        if (
            $uses_saved_address
            && 'address' === $location_mode
            && '' !== $house_number
            && class_exists('FEU_Einsatz_Template_Helpers')
            && in_array($highlight_settings['mode'], ['length', 'radius'], true)
        ) {
            $primed_map_data = FEU_Einsatz_Template_Helpers::prime_public_map_data($post_id, $street, $plz, $city);

            if (
                is_array($primed_map_data)
                && !empty($primed_map_data['coordinates']['lat'])
                && !empty($primed_map_data['coordinates']['lng'])
            ) {
                $coordinates = [
                    'lat' => (float) $primed_map_data['coordinates']['lat'],
                    'lng' => (float) $primed_map_data['coordinates']['lng'],
                ];
            }
        }

        if (is_numeric($context['latitude']) && is_numeric($context['longitude'])) {
            $coordinates = [
                'lat' => (float) $context['latitude'],
                'lng' => (float) $context['longitude'],
            ];
        } elseif (!$coordinates && $uses_saved_address) {
            $coordinates = $this->get_cached_coordinates($post_id);
        } elseif (!$coordinates && 'address' === $location_mode && '' !== $street && !empty($context['allow_remote_geocode'])) {
            $geocoded_data = $this->request_geocoded_address_data($street, $plz, $city, $house_number);

            if ($geocoded_data) {
                $coordinates = [
                    'lat' => (float) $geocoded_data['lat'],
                    'lng' => (float) $geocoded_data['lng'],
                ];
            }
        }

        $geometry_payload = is_array($context['geometry_payload']) ? $context['geometry_payload'] : false;

        if (!$geometry_payload && is_array($primed_map_data) && !empty($primed_map_data['geometry'])) {
            $geometry_payload = [
                'geometry' => $primed_map_data['geometry'],
                'center' => !empty($primed_map_data['center']) ? $primed_map_data['center'] : [],
            ];
        }

        if ($geometry_payload) {
            return [
                'street' => $street,
                'house_number' => $house_number,
                'plz' => $plz,
                'city' => $city,
                'coordinates' => $coordinates,
                'geometry' => $geometry_payload,
            ];
        }

        if ($uses_saved_address) {
            if (!empty($context['skip_remote_geometry'])) {
                $geometry_payload = FEU_Einsatz_Street_Cache::get_post_cache($post_id);

                if (!$geometry_payload && '' !== $street) {
                    $geometry_payload = FEU_Einsatz_Street_Cache::get($street, $plz, $city);

                    if ($geometry_payload) {
                        FEU_Einsatz_Street_Cache::set_post_cache($post_id, $geometry_payload);
                    }
                }
            } else {
                $geometry_payload = $this->get_map_preview_geometry($post_id);
            }
        } elseif ('' !== $street && empty($context['skip_remote_geometry'])) {
            $geometry_payload = FEU_Einsatz_Street_Cache::get($street, $plz, $city);

            if (!$geometry_payload && $coordinates) {
                $geometry_payload = $this->request_street_geometry_data($street, $coordinates, $plz, $city);

                if ($geometry_payload) {
                    FEU_Einsatz_Street_Cache::set($street, $plz, $city, $geometry_payload);
                }
            }
        }

        $highlight_mode = $highlight_settings['mode'];
        if (
            is_array($coordinates)
            && isset($coordinates['lat'], $coordinates['lng'])
            && (
                (is_array($geometry_payload) && !empty($geometry_payload['geometry']))
                || 'radius' === $highlight_mode
            )
        ) {
            if (!is_array($geometry_payload)) {
                $geometry_payload = [
                    'geometry' => [],
                    'center' => [(float) $coordinates['lat'], (float) $coordinates['lng']],
                ];
            }
            $highlight = FEU_Einsatz_Template_Helpers::apply_street_highlight_mode(
                $geometry_payload['geometry'] ?? [],
                $coordinates['lat'],
                $coordinates['lng'],
                $highlight_settings
            );
            $geometry_payload['geometry'] = $highlight['geometry'];
            $geometry_payload['highlight_mode'] = $highlight['mode'];
            $geometry_payload['highlight_radius_meters'] = $highlight['radius_meters'];
            $geometry_payload['highlight_latitude'] = (float) $coordinates['lat'];
            $geometry_payload['highlight_longitude'] = (float) $coordinates['lng'];
        }

        return [
            'street' => $street,
            'house_number' => $house_number,
            'plz' => $plz,
            'city' => $city,
            'coordinates' => $coordinates,
            'geometry' => $geometry_payload,
        ];
    }

    private function get_map_preview_geometry($post_id) {
        $cached_geometry = FEU_Einsatz_Street_Cache::get_post_cache($post_id);

        $strasse = get_post_meta($post_id, '_feu_einsatz_strasse', true);
        if ('' === trim((string) $strasse)) {
            return false;
        }

        $plz = get_post_meta($post_id, '_feu_einsatz_plz', true);
        $stadt = get_post_meta($post_id, '_feu_einsatz_stadt', true);

        // Let the central resolver invalidate geometry from an older release
        // before a PNG is rendered. Without this step an old, short post cache
        // could be returned here indefinitely, even after the frontend learned
        // the full street geometry.
        if (class_exists('FEU_Einsatz_Template_Helpers')) {
            $primed_map_data = FEU_Einsatz_Template_Helpers::prime_public_map_data($post_id, $strasse, $plz, $stadt);

            if (
                is_array($primed_map_data)
                && !empty($primed_map_data['geometry'])
                && !empty($primed_map_data['center'])
            ) {
                return [
                    'geometry' => $primed_map_data['geometry'],
                    'center' => $primed_map_data['center'],
                ];
            }
        }

        if ($cached_geometry) {
            return $cached_geometry;
        }

        $cached_geometry = FEU_Einsatz_Street_Cache::get($strasse, $plz, $stadt);

        if ($cached_geometry) {
            FEU_Einsatz_Street_Cache::set_post_cache($post_id, $cached_geometry);
            return $cached_geometry;
        }

        if (class_exists('FEU_Einsatz_Template_Helpers')) {
            $cached_geometry = FEU_Einsatz_Street_Cache::get_post_cache($post_id);

            if ($cached_geometry) {
                return $cached_geometry;
            }
        }

        $latitude = get_post_meta($post_id, '_feu_einsatz_latitude', true);
        $longitude = get_post_meta($post_id, '_feu_einsatz_longitude', true);
        $coordinates = false;

        if (is_numeric($latitude) && is_numeric($longitude)) {
            $coordinates = [
                'lat' => (float) $latitude,
                'lng' => (float) $longitude,
            ];
        } else {
            $coordinates = $this->get_and_save_coordinates($post_id, $strasse, $plz, $stadt);
        }

        if (!$coordinates) {
            return false;
        }

        $remote_geometry = $this->request_street_geometry_data($strasse, $coordinates, $plz, $stadt);

        if (!$remote_geometry) {
            return FEU_Einsatz_Street_Cache::get_post_cache($post_id);
        }

        FEU_Einsatz_Street_Cache::set($strasse, $plz, $stadt, $remote_geometry);
        FEU_Einsatz_Street_Cache::set_post_cache($post_id, $remote_geometry);

        return $remote_geometry;
    }

    private function get_map_preview_heading() {
        $custom_heading = $this->prepare_map_preview_text((string) get_option('feu_einsatz_map_preview_heading_text', ''));

        if ('' !== $custom_heading) {
            return $custom_heading;
        }

        $watermark_text = trim((string) get_option('feu_einsatz_photo_watermark_text', get_bloginfo('name')));

        if ('' !== $watermark_text) {
            return 'Einsatzort ' . $watermark_text;
        }

        return 'Einsatzort';
    }

    private function is_map_preview_info_panel_enabled() {
        return 1 === (int) get_option('feu_einsatz_map_preview_show_panel', 1);
    }

    private function is_map_preview_panel_heading_enabled() {
        return 1 === (int) get_option('feu_einsatz_map_preview_show_panel_heading', 1);
    }

    private function is_map_preview_panel_address_enabled() {
        return 1 === (int) get_option('feu_einsatz_map_preview_show_panel_address', 1);
    }

    private function get_map_preview_panel_position() {
        return $this->normalize_map_preview_position(
            get_option('feu_einsatz_map_preview_panel_position', 'bottom-left'),
            'bottom-left'
        );
    }

    private function get_map_preview_attribution_text() {
        $fallback = 'Leaflet | © OpenStreetMap contributors';
        $custom = $this->prepare_map_preview_text((string) get_option('feu_einsatz_map_preview_attribution_text', $fallback));

        return '' !== $custom ? $custom : $fallback;
    }

    private function is_map_preview_attribution_enabled() {
        return 1 === (int) get_option('feu_einsatz_map_preview_show_attribution', 1);
    }

    private function get_map_preview_attribution_position() {
        return $this->normalize_map_preview_position(
            get_option('feu_einsatz_map_preview_attribution_position', 'bottom-right'),
            'bottom-right'
        );
    }

    private function get_map_preview_street_label_position() {
        return $this->normalize_map_preview_position(
            get_option('feu_einsatz_map_preview_street_label_position', 'auto'),
            'auto',
            true
        );
    }

    private function get_map_preview_station_feature() {
        return false;
    }

    private function is_map_preview_street_label_enabled() {
        return 1 === (int) get_option('feu_einsatz_map_preview_show_street_label', 1);
    }

    private function get_map_preview_street_label_prefix() {
        $prefix = $this->prepare_map_preview_text((string) get_option('feu_einsatz_map_preview_street_label_prefix', 'Einsatzort'));

        if (in_array($prefix, ['Einsatz Straße', 'Einsatz Strasse'], true)) {
            return 'Einsatzort';
        }

        return '' !== $prefix ? $prefix : 'Einsatzort';
    }

    private function get_map_preview_highlight_hex_color() {
        $highlight_color = sanitize_hex_color((string) get_option('feu_einsatz_map_preview_highlight_color', '#d92d20'));

        return $highlight_color ? strtolower($highlight_color) : '#d92d20';
    }

    public function get_map_preview_font_option_definitions() {
        return [
            'auto' => [
                'label' => __('Automatisch (Server-Standard)', 'feuer-einsatzberichte'),
                'css_stack' => '"Segoe UI", Arial, "DejaVu Sans", "Liberation Sans", sans-serif',
                'paths' => [],
            ],
            'segoe-ui' => [
                'label' => 'Segoe UI',
                'css_stack' => '"Segoe UI", Arial, sans-serif',
                'paths' => [
                    'C:\\Windows\\Fonts\\segoeui.ttf',
                ],
            ],
            'arial' => [
                'label' => 'Arial',
                'css_stack' => 'Arial, sans-serif',
                'paths' => [
                    'C:\\Windows\\Fonts\\arial.ttf',
                ],
            ],
            'dejavu-sans' => [
                'label' => 'DejaVu Sans',
                'css_stack' => '"DejaVu Sans", Arial, sans-serif',
                'paths' => [
                    '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
                    '/usr/share/fonts/truetype/dejavu/DejaVuSansCondensed.ttf',
                    '/usr/share/fonts/dejavu/DejaVuSans.ttf',
                    '/usr/local/share/fonts/DejaVuSans.ttf',
                    'C:\\Windows\\Fonts\\arial.ttf',
                ],
            ],
            'liberation-sans' => [
                'label' => 'Liberation Sans',
                'css_stack' => '"Liberation Sans", Arial, sans-serif',
                'paths' => [
                    '/usr/share/fonts/truetype/liberation2/LiberationSans-Regular.ttf',
                    '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
                    '/usr/local/share/fonts/LiberationSans-Regular.ttf',
                ],
            ],
            'free-sans' => [
                'label' => 'FreeSans',
                'css_stack' => '"FreeSans", Arial, sans-serif',
                'paths' => [
                    '/usr/share/fonts/truetype/freefont/FreeSans.ttf',
                    '/usr/local/share/fonts/FreeSans.ttf',
                ],
            ],
        ];
    }

    public function add_custom_columns($columns) {
        $new_columns = [];
        $is_report_list_screen = isset($_GET['feu_einsatz_filter']) && '1' === sanitize_text_field(wp_unslash($_GET['feu_einsatz_filter']));

        foreach ($columns as $key => $value) {
            $new_columns[$key] = $value;
            if ('title' === $key) {
                if ($is_report_list_screen) {
                    $new_columns['einsatz_preview'] = __('Kartenbild', 'feuer-einsatzberichte');
                }
                $new_columns['einsatz_datum'] = __('Einsatzdatum', 'feuer-einsatzberichte');
                $new_columns['einsatz_strasse'] = __('Straße', 'feuer-einsatzberichte');
            }
        }

        return $new_columns;
    }

    private function get_admin_preview_image_url($post_id) {
        $post_id = absint($post_id);
        if (!$post_id) {
            return '';
        }
        return FEU_Einsatz_Template_Helpers::get_generated_map_preview_public_url($post_id);
    }

    public function render_custom_columns($column, $post_id) {
        if ('1' !== get_post_meta($post_id, '_feu_einsatz_einsatzbericht', true)) {
            return;
        }

        switch ($column) {
            case 'einsatz_preview':
                $preview_image_url = $this->get_admin_preview_image_url($post_id);

                if ($preview_image_url) {
                    echo '<div class="feu-einsatz-admin-list-preview">';
                    echo '<img src="' . esc_url($preview_image_url) . '" alt="" class="feu-einsatz-admin-list-preview-image" />';
                    echo '</div>';
                } else {
                    echo '<span class="feu-einsatz-admin-list-preview-empty">' . esc_html__('Kein Kartenbild', 'feuer-einsatzberichte') . '</span>';
                }
                break;

            case 'einsatz_datum':
                $datum = get_post_meta($post_id, '_feu_einsatz_datum', true);
                echo $datum ? esc_html(date_i18n('d.m.Y', strtotime($datum))) : '-';
                break;

            case 'einsatz_strasse':
                $strasse = get_post_meta($post_id, '_feu_einsatz_strasse', true);
                $strasse = FEU_Einsatz_Template_Helpers::strip_house_number_from_street($strasse);
                echo $strasse ? esc_html($strasse) : '-';
                break;
        }
    }

    private function get_available_report_categories($post_id = 0) {
        $taxonomy = FEU_Einsatz_Report_Taxonomy::enabled() ? FEU_Einsatz_Report_Taxonomy::TAXONOMY : 'category';
        if (FEU_Einsatz_Report_Taxonomy::enabled()) {
            $configured_category_ids = FEU_Einsatz_Report_Taxonomy::get_selected_ids();
            foreach ($configured_category_ids as $category_id) {
                $children = get_term_children($category_id, $taxonomy);
                if (!is_wp_error($children)) {
                    $configured_category_ids = array_merge($configured_category_ids, array_map('absint', $children));
                }
            }
            if ($post_id) {
                $current_terms = wp_get_object_terms(absint($post_id), $taxonomy, ['fields' => 'ids']);
                if (!is_wp_error($current_terms)) {
                    $configured_category_ids = array_merge($configured_category_ids, array_map('absint', $current_terms));
                }
            }
            $configured_category_ids = array_values(array_unique(array_filter(array_map('absint', $configured_category_ids))));
            if (!$configured_category_ids) {
                return [];
            }
            $categories = get_terms([
                'taxonomy' => $taxonomy,
                'hide_empty' => false,
                'include' => $configured_category_ids,
            ]);
            if (is_wp_error($categories)) {
                return [];
            }
            usort($categories, static function ($left, $right) {
                return strnatcasecmp((string) $left->name, (string) $right->name);
            });
            return $categories;
        }
        $configured_category_ids = array_values(array_unique(array_filter(array_map('absint', (array) get_option('feu_einsatz_categories', [])))));

        if (empty($configured_category_ids)) {
            $categories = get_categories([
                'taxonomy' => 'category',
                'hide_empty' => false,
            ]);
        } else {
            $allowed_category_ids = $configured_category_ids;

            foreach ($configured_category_ids as $category_id) {
                $allowed_category_ids = array_merge(
                    $allowed_category_ids,
                    array_map('absint', (array) get_term_children($category_id, 'category'))
                );
            }

            // An existing report may use a category removed from the plugin
            // configuration. Keep it editable without offering it to new reports.
            if (absint($post_id)) {
                $allowed_category_ids = array_merge($allowed_category_ids, FEU_Einsatz_Report_Taxonomy::get_report_term_ids(absint($post_id)));
            }
            $allowed_category_ids = array_values(array_unique(array_filter(array_map('absint', $allowed_category_ids))));

            $categories = get_categories([
                'taxonomy' => 'category',
                'hide_empty' => false,
                'include' => $allowed_category_ids,
            ]);
        }

        usort($categories, static function ($left, $right) {
            $left_path = count(get_ancestors($left->term_id, 'category')) . ':' . $left->name;
            $right_path = count(get_ancestors($right->term_id, 'category')) . ':' . $right->name;

            return strnatcasecmp($left_path, $right_path);
        });

        return $categories;
    }

    private function is_einsatzbericht_post($post) {
        if (!($post instanceof WP_Post) || !in_array($post->post_type, FEU_Einsatz_Report_Post_Type::readable_post_types(), true)) {
            return false;
        }

        if ('1' === get_post_meta($post->ID, '_feu_einsatz_einsatzbericht', true)) {
            return true;
        }

        $report_meta_keys = [
            '_feu_einsatz_strasse',
            '_feu_einsatz_plz',
            '_feu_einsatz_stadt',
            '_feu_einsatz_datum',
            '_feu_einsatz_uhrzeit',
            '_feu_einsatz_teilnehmer',
            '_feu_einsatz_organisationen',
        ];

        foreach ($report_meta_keys as $meta_key) {
            $value = get_post_meta($post->ID, $meta_key, true);

            if (is_array($value) && !empty($value)) {
                return true;
            }

            if (!is_array($value) && '' !== trim((string) $value)) {
                return true;
            }
        }

        $categories = get_the_category($post->ID);

        if (empty($categories) || is_wp_error($categories)) {
            return false;
        }

        $candidate_terms = [];

        foreach ($categories as $category) {
            $candidate_terms[] = $category;

            foreach (get_ancestors($category->term_id, 'category') as $ancestor_id) {
                $ancestor = get_category($ancestor_id);

                if ($ancestor && !is_wp_error($ancestor)) {
                    $candidate_terms[] = $ancestor;
                }
            }
        }

        foreach ($candidate_terms as $term) {
            $normalized_slug = sanitize_title(remove_accents($term->slug));
            $normalized_name = sanitize_title(remove_accents($term->name));

            if (in_array($normalized_slug, ['einsaetze', 'einsatze'], true) || in_array($normalized_name, ['einsaetze', 'einsatze'], true)) {
                return true;
            }
        }

        return false;
    }

    private function get_internal_report_edit_url($post_id) {
        $post_id = absint($post_id);

        if (!$post_id) {
            return '';
        }

        return add_query_arg(
            [
                'page' => 'feu-einsatz-bericht-bearbeiten',
                'post' => $post_id,
            ],
            admin_url('admin.php')
        );
    }

    private function get_standard_report_edit_url($post_id) {
        $post_id = absint($post_id);

        if (!$post_id) {
            return '';
        }

        return admin_url('post.php?post=' . $post_id . '&action=edit&feu_einsatz_einsatzbericht=1');
    }

    /** Copy only editor-owned report data; generated media and publication state belong to the original. */
    private function duplicate_report_to_draft(int $source_id): int|WP_Error {
        $source = $this->get_editable_report($source_id);
        if (!($source instanceof WP_Post) || !current_user_can('edit_posts')) {
            return new WP_Error('report_duplicate_denied', __('Einsatzbericht nicht gefunden oder keine Berechtigung.', 'feuer-einsatzberichte'));
        }
        $terms = FEU_Einsatz_Report_Taxonomy::get_report_terms($source_id);
        $term_ids = array_values(array_unique(array_map(static fn($term) => (int) $term->term_id, $terms)));
        $primary = FEU_Einsatz_Report_Taxonomy::get_primary_term($source_id);
        $primary = $primary instanceof WP_Term ? FEU_Einsatz_Report_Post_Type::resolve_primary_category([(int) $primary->term_id]) : null;
        if (!($primary instanceof WP_Term) || !$term_ids) {
            return new WP_Error('report_duplicate_keywords', __('Für eine Kopie wird mindestens ein gültiges Einsatzstichwort benötigt.', 'feuer-einsatzberichte'));
        }

        remove_action('save_post', [$this, 'save_post_data'], 10);
        try {
            $duplicate_id = wp_insert_post([
                'post_type' => FEU_Einsatz_Report_Post_Type::POST_TYPE,
                'post_status' => 'draft',
                'post_title' => sprintf(__('Kopie: %s', 'feuer-einsatzberichte'), $source->post_title),
                'post_content' => $source->post_content,
                'post_excerpt' => $source->post_excerpt,
                'post_author' => get_current_user_id(),
            ], true);
        } finally {
            add_action('save_post', [$this, 'save_post_data'], 10, 3);
        }
        if (is_wp_error($duplicate_id)) {
            return $duplicate_id;
        }
        $duplicate_id = (int) $duplicate_id;
        update_post_meta($duplicate_id, FEU_Einsatz_Report_Post_Type::MARKER_META, '1');
        if (FEU_Einsatz_Report_Taxonomy::enabled()) {
            $assigned = FEU_Einsatz_Report_Taxonomy::set_report_terms($duplicate_id, $term_ids);
        } else {
            $assigned = wp_set_post_categories($duplicate_id, $term_ids, false);
        }
        if (is_wp_error($assigned)) {
            wp_delete_post($duplicate_id, true);
            return $assigned;
        }
        FEU_Einsatz_Report_Post_Type::set_category_permalink_meta($duplicate_id, $primary);

        $meta_keys = [
            '_feu_einsatz_strasse', '_feu_einsatz_hausnummer', '_feu_einsatz_plz', '_feu_einsatz_stadt',
            '_feu_einsatz_stadtteil', '_feu_einsatz_datum', '_feu_einsatz_uhrzeit',
            '_feu_einsatz_latitude', '_feu_einsatz_longitude', '_feu_einsatz_display_address',
            '_feu_einsatz_comments_enabled', '_feu_einsatz_gallery',
            FEU_Einsatz_Template_Helpers::MAP_LOCATION_MODE_META,
            FEU_Einsatz_Template_Helpers::MAP_HIGHLIGHT_OVERRIDE_META,
            FEU_Einsatz_Template_Helpers::MAP_HIGHLIGHT_LENGTH_META,
            FEU_Einsatz_Template_Helpers::MAP_HIGHLIGHT_RADIUS_META,
            FEU_Einsatz_Template_Helpers::MAP_EXTRA_STREETS_META,
            FEU_Einsatz_Template_Helpers::MAP_AREA_GEOJSON_META,
            FEU_Einsatz_Template_Helpers::MAP_PUBLIC_PRECISION_META,
            FEU_Einsatz_Template_Helpers::ADDRESS_COORDINATES_META,
        ];
        foreach ($meta_keys as $meta_key) {
            if (metadata_exists('post', $source_id, $meta_key)) {
                update_post_meta($duplicate_id, $meta_key, get_post_meta($source_id, $meta_key, true));
            }
        }
        $participants = get_post_meta($source_id, '_feu_einsatz_teilnehmer', true);
        if (is_array($participants)) {
            update_post_meta($duplicate_id, '_feu_einsatz_teilnehmer', $participants);
            $this->db->save_participant_stats($duplicate_id, $participants);
        }
        $organizations = get_post_meta($source_id, '_feu_einsatz_organisationen', true);
        if (is_array($organizations)) {
            $this->db->save_einsatz_organizations($duplicate_id, $organizations);
        }
        update_post_meta($duplicate_id, '_feu_einsatz_availability_mode', 'sofort');
        $this->db->invalidate_statistics_dashboard_cache();
        FEU_Einsatz_Logger::log('report_duplicated', 'report', $duplicate_id, __('Einsatzbericht als Entwurf kopiert', 'feuer-einsatzberichte'), ['source_id' => $source_id]);
        return $duplicate_id;
    }

    public function handle_duplicate_report(): void {
        $source_id = isset($_POST['source_id']) ? absint(wp_unslash($_POST['source_id'])) : 0;
        check_admin_referer('feu_einsatz_duplicate_report_' . $source_id, 'feu_einsatz_duplicate_report_nonce');
        $result = $this->duplicate_report_to_draft($source_id);
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()));
        }
        wp_safe_redirect(add_query_arg('duplicated_from', $source_id, $this->get_internal_report_edit_url($result)));
        exit;
    }

    public function render_report_permalink_notice() {
        $screen = get_current_screen();
        if (!$screen || 'post' !== $screen->base) {
            return;
        }
        $post_id = isset($_GET['post']) ? absint(wp_unslash($_GET['post'])) : 0;
        if (!$post_id || !FEU_Einsatz_Report_Post_Type::is_marked_report($post_id)) {
            return;
        }
        echo '<div class="notice notice-info"><p>';
        esc_html_e('Die URL dieses Einsatzberichts ist fest und bleibt auch bei einer Titeländerung erhalten. Für Einsatzdetails den Plugin-Editor verwenden.', 'feuer-einsatzberichte');
        echo ' <a href="' . esc_url($this->get_internal_report_edit_url($post_id)) . '">';
        esc_html_e('Im Plugin bearbeiten', 'feuer-einsatzberichte');
        echo '</a></p></div>';
    }

    public function render_migration_notice(): void {
        if (!current_user_can('manage_options') || !$this->is_plugin_setup_status_screen()) {
            return;
        }
        $state = FEU_Einsatz_Migration_Overview::status();
        if (empty($state['needs_attention'])) {
            return;
        }
        echo '<div class="notice notice-warning feu-migration-notice"><p><strong>';
        if (!empty($state['ready_for_acceptance'])) {
            esc_html_e('Die Datenübertragung ist bereit für die abschließende Prüfung.', 'feuer-einsatzberichte');
        } elseif ($state['old_reports'] > 0 && !empty($state['keywords_enabled'])) {
            esc_html_e('Die Einsatzstichworte sind übertragen. Einsatzberichte warten noch auf den Umzug.', 'feuer-einsatzberichte');
        } else {
            esc_html_e('Einsatzberichte oder Einsatzstichworte benötigen noch eine Datenprüfung.', 'feuer-einsatzberichte');
        }
        echo '</strong> ';
        echo '<a href="' . esc_url(admin_url('admin.php?page=feu-einsatz-datenmigration')) . '">';
        echo esc_html($state['old_reports'] > 0 && !empty($state['keywords_enabled'])
            ? __('Berichtsumzug öffnen', 'feuer-einsatzberichte')
            : __('Migration prüfen', 'feuer-einsatzberichte'));
        echo '</a></p></div>';
    }

    public function render_migration_overview(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Keine Berechtigung', 'feuer-einsatzberichte'));
        }
        $migration_state = FEU_Einsatz_Migration_Overview::status();
        $keyword_items = $migration_state['keyword_items'];
        $post_preflight = $migration_state['old_reports'] > 0 ? FEU_Einsatz_Post_Migration::preflight() : [];
        $keyword_preflight = !$migration_state['keywords_enabled'] && $migration_state['legacy_keywords'] > 0
            ? FEU_Einsatz_Keyword_Migration::preflight() : [];
        $post_migration_notice = get_transient('feu_einsatz_post_migration_notice_' . get_current_user_id());
        delete_transient('feu_einsatz_post_migration_notice_' . get_current_user_id());
        include FEU_EINSATZ_PLUGIN_DIR . 'templates/admin/migration-overview.php';
    }

    public function handle_post_migration_action(): void {
        $result = FEU_Einsatz_Post_Migration::handle_admin_action();
        if (is_wp_error($result)) {
            $notice = ['type' => 'error', 'message' => $result->get_error_message()];
        } else {
            $status = (string) ($result['status'] ?? '');
            $message = match ($status) {
                'rolled_back' => __('Die Rücksetzung ist abgeschlossen. Prüfen Sie die Berichte und URLs.', 'feuer-einsatzberichte'),
                'rolling_back' => __('Zehn weitere Berichte wurden zurückgesetzt. Setzen Sie die Rücksetzung fort.', 'feuer-einsatzberichte'),
                'complete' => __('Alle Berichte wurden übertragen. Prüfen Sie nun die Daten und URLs.', 'feuer-einsatzberichte'),
                'partial_error' => __('Der Durchlauf ist beendet. Einzelne Berichte benötigen einen erneuten Versuch.', 'feuer-einsatzberichte'),
                default => sprintf(__('Bearbeitet: %1$d von %2$d Berichten. Setzen Sie den Umzug mit der nächsten Gruppe fort.', 'feuer-einsatzberichte'),
                    (int) ($result['cursor'] ?? 0), (int) ($result['total'] ?? 0)),
            };
            $notice = ['type' => 'success', 'message' => $message];
        }
        set_transient('feu_einsatz_post_migration_notice_' . get_current_user_id(), $notice, 5 * MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=feu-einsatz-datenmigration'));
        exit;
    }

    public function handle_accept_migration(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Keine Berechtigung', 'feuer-einsatzberichte'), '', ['response' => 403]);
        }
        check_admin_referer('feu_einsatz_accept_migration', 'feu_einsatz_migration_nonce');
        $state = FEU_Einsatz_Migration_Overview::status();
        if (!empty($state['accepted_before'])) {
            wp_safe_redirect(admin_url('admin.php?page=feuer-einsatzberichte'));
            exit;
        }
        $confirmed = !empty($state['ready_for_acceptance']) && empty($state['accepted_before'])
            && isset($_POST['feu_einsatz_migration_confirm'])
            && is_scalar($_POST['feu_einsatz_migration_confirm'])
            && '1' === (string) wp_unslash($_POST['feu_einsatz_migration_confirm']);
        if (!$confirmed) {
            wp_die(esc_html__('Die Abschlussprüfung ist unvollständig. Bitte Daten und URLs prüfen.', 'feuer-einsatzberichte'), '', ['response' => 400]);
        }
        if (!FEU_Einsatz_Migration_Overview::verify_for_acceptance()) {
            wp_die(esc_html__('Die gespeicherten Migrationsdaten stimmen nicht mehr mit den Berichten, Stichworten oder URLs überein.', 'feuer-einsatzberichte'), '', ['response' => 409]);
        }
        if (!FEU_Einsatz_Migration_Overview::complete_verified_migration()) {
            wp_die(esc_html__('Die Bestätigung konnte nicht gespeichert werden. Bitte erneut versuchen.', 'feuer-einsatzberichte'), '', ['response' => 500]);
        }
        wp_safe_redirect(admin_url('admin.php?page=feuer-einsatzberichte'));
        exit;
    }

    public function handle_keywords_migrate() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Keine Berechtigung', 'feuer-einsatzberichte'));
        }
        check_admin_referer('feu_einsatz_keyword_migration', 'feu_einsatz_keyword_migration_nonce');
        $result = FEU_Einsatz_Keyword_Migration::migrate(true);
        set_transient('feu_einsatz_keyword_notice_' . get_current_user_id(), is_wp_error($result)
            ? ['error' => $result->get_error_message()]
            : ['success' => sprintf(__('Einsatzstichworte übertragen: %d Berichte. Eine Sicherung wurde im Archiv angelegt.', 'feuer-einsatzberichte'), (int) $result['report_count'])], 5 * MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=feu-einsatz-einstellungen&tab=kategorien'));
        exit;
    }

    public function handle_keywords_rollback() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Keine Berechtigung', 'feuer-einsatzberichte'));
        }
        check_admin_referer('feu_einsatz_keyword_migration', 'feu_einsatz_keyword_migration_nonce');
        $result = FEU_Einsatz_Keyword_Migration::rollback();
        set_transient('feu_einsatz_keyword_notice_' . get_current_user_id(), is_wp_error($result)
            ? ['error' => $result->get_error_message()]
            : ['success' => __('Die Einsatzstichwort-Zuordnung wurde zurückgesetzt. Die Sicherung bleibt im Archiv.', 'feuer-einsatzberichte')], 5 * MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=feu-einsatz-einstellungen&tab=kategorien'));
        exit;
    }

    public function filter_edit_post_link($location, $post_id, $context) {
        $post_id = absint($post_id);

        if (!$post_id) {
            return $location;
        }

        $post = get_post($post_id);

        if (!$this->is_einsatzbericht_post($post)) {
            return $location;
        }

        if (
            !self::current_user_can_access_plugin_section('create_report')
            || !current_user_can('edit_post', $post_id)
        ) {
            return $location;
        }

        return $this->get_internal_report_edit_url($post_id);
    }

    public function filter_admin_parent_file($parent_file) {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';

        if ('feu-einsatz-bericht-bearbeiten' === $page
            || ('edit.php' === ($GLOBALS['pagenow'] ?? '') && isset($_GET['feu_einsatz_filter']) && '1' === sanitize_text_field(wp_unslash($_GET['feu_einsatz_filter'])))) {
            return 'feuer-einsatzberichte';
        }

        return $parent_file;
    }

    public function filter_admin_submenu_file($submenu_file) {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';

        if ('feu-einsatz-bericht-bearbeiten' === $page) {
            return 'feu-einsatz-berichte';
        }

        return $submenu_file;
    }

    public function render_reports() {
        $this->enforce_plugin_section_access('reports');
        if (!current_user_can('edit_posts')) {
            wp_die(esc_html__('Keine Berechtigung für Einsatzberichte.', 'feuer-einsatzberichte'), '', ['response' => 403]);
        }

        $report_search = isset($_GET['report_search']) ? trim(sanitize_text_field(wp_unslash($_GET['report_search']))) : '';
        $report_status = isset($_GET['report_status']) ? sanitize_key(wp_unslash($_GET['report_status'])) : 'all';
        $allowed_statuses = ['all', 'publish', 'draft', 'pending', 'future', 'private'];
        if (!in_array($report_status, $allowed_statuses, true)) {
            $report_status = 'all';
        }
        $report_page = isset($_GET['report_page']) ? max(1, absint(wp_unslash($_GET['report_page']))) : 1;
        $report_year = isset($_GET['report_year']) ? absint(wp_unslash($_GET['report_year'])) : 0;
        if ($report_year < 1900 || $report_year > 9999) {
            $report_year = 0;
        }
        $normalize_filter_date = static function ($value): string {
            $value = trim(sanitize_text_field(wp_unslash((string) $value)));
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches)) {
                return '';
            }
            return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]) ? $value : '';
        };
        $report_date_from = isset($_GET['report_date_from']) ? $normalize_filter_date($_GET['report_date_from']) : '';
        $report_date_to = isset($_GET['report_date_to']) ? $normalize_filter_date($_GET['report_date_to']) : '';
        if ('' !== $report_date_from || '' !== $report_date_to) {
            $report_year = 0;
        }
        if ('' !== $report_date_from && '' !== $report_date_to && $report_date_from > $report_date_to) {
            [$report_date_from, $report_date_to] = [$report_date_to, $report_date_from];
        }
        $report_order = isset($_GET['report_order']) && 'asc' === sanitize_key(wp_unslash($_GET['report_order'])) ? 'asc' : 'desc';
        $query_date_from = $report_year > 0 ? sprintf('%04d-01-01', $report_year) : $report_date_from;
        $query_date_to = $report_year > 0 ? sprintf('%04d-12-31', $report_year) : $report_date_to;
        $report_years = $this->get_report_list_available_years();
        if ($report_year > 0 && !in_array($report_year, $report_years, true)) {
            $report_years[] = $report_year;
            rsort($report_years, SORT_NUMERIC);
        }
        $street_filter = isset($_GET['feu_einsatz_street']) ? trim(sanitize_text_field(wp_unslash($_GET['feu_einsatz_street']))) : '';
        $postcode_filter = isset($_GET['feu_einsatz_postcode']) ? preg_replace('/\D+/', '', (string) wp_unslash($_GET['feu_einsatz_postcode'])) : '';
        $city_filter = isset($_GET['feu_einsatz_city']) ? trim(sanitize_text_field(wp_unslash($_GET['feu_einsatz_city']))) : '';
        $meta_query = [[
            'key' => FEU_Einsatz_Report_Post_Type::MARKER_META,
            'value' => '1',
            'compare' => '=',
        ]];
        foreach (['_feu_einsatz_strasse' => $street_filter, '_feu_einsatz_plz' => $postcode_filter, '_feu_einsatz_stadt' => $city_filter] as $key => $value) {
            if ('' !== $value) {
                $meta_query[] = ['key' => $key, 'value' => $value, 'compare' => '='];
            }
        }
        $report_query = new WP_Query([
            'post_type' => FEU_Einsatz_Report_Post_Type::readable_post_types(),
            'post_status' => 'all' === $report_status ? array_slice($allowed_statuses, 1) : $report_status,
            'perm' => 'readable',
            'posts_per_page' => 20,
            'paged' => $report_page,
            's' => $report_search,
            'meta_query' => $meta_query,
            'feu_einsatz_report_list' => '1',
            'feu_einsatz_date_from' => $query_date_from,
            'feu_einsatz_date_to' => $query_date_to,
            'feu_einsatz_date_order' => $report_order,
        ]);

        global $wpdb;
        $report_query_error = '' !== (string) $wpdb->last_error;
        include FEU_EINSATZ_PLUGIN_DIR . 'templates/admin/reports.php';
        wp_reset_postdata();
    }

    private function get_report_list_available_years(): array {
        global $wpdb;

        $post_types = array_values(array_filter(array_map('sanitize_key', FEU_Einsatz_Report_Post_Type::readable_post_types())));
        if ([] === $post_types) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($post_types), '%s'));
        $event_date_sql = $this->get_report_list_event_date_sql('event_date.meta_value', 'p.post_date');
        $sql = "SELECT DISTINCT SUBSTR({$event_date_sql}, 1, 4)
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} marker
                ON marker.post_id = p.ID
                AND marker.meta_key = '_feu_einsatz_einsatzbericht'
                AND marker.meta_value = '1'
            LEFT JOIN (
                SELECT post_id, MAX(meta_value) AS meta_value
                FROM {$wpdb->postmeta}
                WHERE meta_key = '_feu_einsatz_datum'
                GROUP BY post_id
            ) event_date ON event_date.post_id = p.ID
            WHERE p.post_type IN ({$placeholders})
                AND p.post_status NOT IN ('trash', 'auto-draft')
            ORDER BY 1 DESC";
        $years = $wpdb->get_col($wpdb->prepare($sql, ...$post_types));

        return array_values(array_filter(array_map('absint', (array) $years)));
    }

    public function render_statistics() {
        $this->enforce_plugin_section_access('statistics');
        include FEU_EINSATZ_PLUGIN_DIR . 'templates/admin/statistics.php';
    }

    public function render_settings() {
        $this->enforce_plugin_section_access('settings');
        include FEU_EINSATZ_PLUGIN_DIR . 'templates/admin/settings.php';
    }

    public function render_archives() {
        $this->enforce_plugin_section_access('archives');
        include FEU_EINSATZ_PLUGIN_DIR . 'templates/admin/archives.php';
    }

    public function render_logs() {
        $this->enforce_plugin_section_access('logs');
        include FEU_EINSATZ_PLUGIN_DIR . 'templates/admin/logs.php';
    }

    public function handle_generate_map_image_now() {
        $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;
        $redirect_to = isset($_POST['redirect_to']) ? esc_url_raw(wp_unslash($_POST['redirect_to'])) : '';

        check_admin_referer('feu_einsatz_generate_map_image_now_' . $post_id);

        if (
            !$post_id
            || !$this->current_user_can_manage_generated_map($post_id)
        ) {
            wp_die(esc_html__('Keine Berechtigung', 'feuer-einsatzberichte'));
        }

        $strasse = (string) get_post_meta($post_id, '_feu_einsatz_strasse', true);
        $hausnummer = (string) get_post_meta($post_id, '_feu_einsatz_hausnummer', true);
        $plz = (string) get_post_meta($post_id, '_feu_einsatz_plz', true);
        $stadt = (string) get_post_meta($post_id, '_feu_einsatz_stadt', true);
        $display_street = FEU_Einsatz_Template_Helpers::strip_house_number_from_street($strasse);
        $address = $this->build_full_address($display_street, $plz, $stadt);

        if ('' === $display_street && '' === trim((string) get_post_meta($post_id, '_feu_einsatz_latitude', true))) {
            wp_die(esc_html__('Bitte zuerst eine gueltige Adresse oder Koordinaten speichern.', 'feuer-einsatzberichte'));
        }

        $this->clear_generated_map_queue($post_id, true);
        $this->clear_background_geocode_schedule($post_id);

        if (!$this->acquire_generated_map_process_lock($post_id)) {
            wp_die(esc_html__('Das Kartenbild wird bereits verarbeitet. Bitte versuchen Sie es später erneut.', 'feuer-einsatzberichte'));
        }

        $this->update_generated_map_status(
            $post_id,
            'processing',
            [
                'stage' => 'map',
                'message' => __('Kartenbild wird gerade manuell erstellt.', 'feuer-einsatzberichte'),
            ]
        );

        try {
            $latitude = $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_latitude', true), 'lat');
            $longitude = $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_longitude', true), 'lng');
            $geocoded_data = null;

            if ('' === $latitude || '' === $longitude) {
                $geocoded_data = $this->request_geocoded_address_data($strasse, $plz, $stadt, $hausnummer);
            }

            $map_preview_context = $this->build_map_preview_generation_context($post_id, $strasse, $plz, $stadt, $geocoded_data ?: [
                'lat' => $latitude,
                'lng' => $longitude,
            ], [
                'allow_focused_geometry_refresh' => true,
                'allow_remote_geometry_prime' => true,
                'fast_tile_mode' => true,
            ]);

            $result = $this->generate_map_image($post_id, $address, $map_preview_context);
        } catch (Throwable $error) {
            $result = new WP_Error('feu_einsatz_manual_map_exception', $error->getMessage());
        } finally {
            $this->release_generated_map_process_lock($post_id);
        }

        $redirect_to = '' !== $redirect_to ? $redirect_to : $this->get_internal_report_edit_url($post_id);

        if (is_wp_error($result)) {
            $this->update_generated_map_status(
                $post_id,
                'error',
                [
                    'stage' => 'map',
                    'message' => __('Kartenbild konnte nicht manuell erstellt werden.', 'feuer-einsatzberichte'),
                    'last_error' => $result->get_error_message(),
                ]
            );

            wp_safe_redirect(add_query_arg([
                'feu_map_generation' => 'error',
                'feu_map_message' => rawurlencode($result->get_error_message()),
            ], $redirect_to));
            exit;
        }

        $publication_released = $this->maybe_release_deferred_publication($post_id);
        $this->update_generated_map_status(
            $post_id,
            'ready',
            [
                'stage' => 'map',
                'message' => $publication_released
                    ? __('Kartenbild wurde erstellt und der Bericht freigegeben.', 'feuer-einsatzberichte')
                    : __('Kartenbild wurde erfolgreich erstellt.', 'feuer-einsatzberichte'),
                'completed_at' => time(),
            ]
        );

        wp_safe_redirect(add_query_arg([
            'feu_map_generation' => 'success',
            'feu_map_message' => rawurlencode($publication_released
                ? __('Kartenbild wurde erstellt und der Bericht wurde freigegeben.', 'feuer-einsatzberichte')
                : __('Kartenbild wurde erfolgreich erstellt.', 'feuer-einsatzberichte')),
        ], $redirect_to));
        exit;
    }

    public function handle_delete_map_image() {
        $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;
        $redirect_to = isset($_POST['redirect_to']) ? esc_url_raw(wp_unslash($_POST['redirect_to'])) : '';

        check_admin_referer('feu_einsatz_delete_map_image_' . $post_id);

        if (
            !$post_id
            || !$this->current_user_can_manage_generated_map($post_id)
        ) {
            wp_die(esc_html__('Keine Berechtigung', 'feuer-einsatzberichte'));
        }

        $this->delete_generated_map_assets($post_id, true);
        $redirect_to = '' !== $redirect_to ? $redirect_to : $this->get_internal_report_edit_url($post_id);

        wp_safe_redirect(add_query_arg([
            'feu_map_generation' => 'success',
            'feu_map_message' => rawurlencode(__('Kartenbild wurde entfernt.', 'feuer-einsatzberichte')),
        ], $redirect_to));
        exit;
    }

    /** AJAX preview for unsaved address fields in the report editor. */
    public function ajax_preview_street_highlight() {
        check_ajax_referer('feu_einsatz_ajax_nonce', 'nonce');

        if (!self::current_user_can_access_plugin_section('create_report')) {
            wp_send_json_error(['message' => __('Keine Berechtigung.', 'feuer-einsatzberichte')], 403);
        }

        $street = isset($_POST['strasse']) ? sanitize_text_field(wp_unslash($_POST['strasse'])) : '';
        $house_number = isset($_POST['hausnummer']) ? sanitize_text_field(wp_unslash($_POST['hausnummer'])) : '';
        $postcode = isset($_POST['plz']) ? preg_replace('/\D+/', '', (string) wp_unslash($_POST['plz'])) : '';
        $city = isset($_POST['stadt']) ? sanitize_text_field(wp_unslash($_POST['stadt'])) : 'Hamburg';
        $location_mode = isset($_POST['location_mode']) && 'coordinates' === sanitize_key(wp_unslash($_POST['location_mode']))
            ? 'coordinates'
            : 'address';
        $highlight_override = isset($_POST['highlight_mode']) ? sanitize_key(wp_unslash($_POST['highlight_mode'])) : 'default';
        $street = FEU_Einsatz_Template_Helpers::strip_house_number_from_street($street);
        $extra_streets = isset($_POST['extra_streets'])
            ? FEU_Einsatz_Template_Helpers::normalize_report_map_extra_streets(wp_unslash($_POST['extra_streets']))
            : [];
        $area_geojson = isset($_POST['area_geojson'])
            ? FEU_Einsatz_Template_Helpers::normalize_report_map_area_geojson(wp_unslash($_POST['area_geojson']))
            : [];
        $area_geometry = [];
        foreach ((array) ($area_geojson['coordinates'][0] ?? []) as $point) {
            if (isset($point[0], $point[1]) && is_numeric($point[0]) && is_numeric($point[1])) {
                $area_geometry[] = ['lat' => (float) $point[1], 'lng' => (float) $point[0]];
            }
        }
        $highlight_settings = FEU_Einsatz_Template_Helpers::get_street_highlight_settings();

        if (in_array($highlight_override, ['full', 'length', 'radius'], true)) {
            $highlight_settings['mode'] = $highlight_override;
            $highlight_settings['override_mode'] = $highlight_override;
        } else {
            $highlight_settings['override_mode'] = 'default';
        }

        if (isset($_POST['highlight_length_meters'])) {
            $highlight_settings['length_meters'] = max(20, min(5000, absint(wp_unslash($_POST['highlight_length_meters'])) ?: 100));
        }
        if (isset($_POST['highlight_radius_meters'])) {
            $highlight_settings['radius_meters'] = max(20, min(5000, absint(wp_unslash($_POST['highlight_radius_meters'])) ?: 100));
        }

        $preview_cache_key = 'feu_einsatz_editor_map_preview_v2_' . md5(wp_json_encode([
            $street, $house_number, $postcode, $city, $location_mode, $highlight_settings, $extra_streets, $area_geojson,
            $_POST['latitude'] ?? '', $_POST['longitude'] ?? '',
        ]));
        $cached_preview = get_transient($preview_cache_key);
        if (is_array($cached_preview)) {
            $cached_preview['cached'] = true;
            wp_send_json_success($cached_preview);
        }

        $rate_key = 'feu_einsatz_editor_map_preview_rate_' . get_current_user_id();
        $rate_count = absint(get_transient($rate_key));
        if ($rate_count >= 8) {
            wp_send_json_error([
                'message' => __('Bitte kurz warten. Die Kartenvorschau schützt die Kartenanbieter vor zu vielen Anfragen.', 'feuer-einsatzberichte'),
            ], 429);
        }
        set_transient($rate_key, $rate_count + 1, MINUTE_IN_SECONDS);

        $geocoded = false;
        $street_only_preview = false;
        if ('coordinates' === $location_mode) {
            $latitude = isset($_POST['latitude']) ? $this->sanitize_coordinate_value(wp_unslash($_POST['latitude']), 'lat') : '';
            $longitude = isset($_POST['longitude']) ? $this->sanitize_coordinate_value(wp_unslash($_POST['longitude']), 'lng') : '';
            if ('' !== $latitude && '' !== $longitude) {
                $geocoded = ['lat' => (float) $latitude, 'lng' => (float) $longitude];
            } elseif ('' !== $street && preg_match('/^\d{5}$/', $postcode)) {
                // Use the entered address as a temporary map center so a user
                // can place the first manual point without coordinates yet.
                $geocoded = $this->request_geocoded_address_data($street, $postcode, $city, $house_number);
                if ((!$geocoded || !isset($geocoded['lat'], $geocoded['lng'])) && '' !== $house_number) {
                    $geocoded = $this->request_geocoded_address_data($street, $postcode, $city);
                }
                if (!$geocoded || !isset($geocoded['lat'], $geocoded['lng'])) {
                    wp_send_json_error(['message' => __('Die Adresse konnte nicht gefunden werden. Bitte prüfen oder Koordinaten eingeben.', 'feuer-einsatzberichte')], 404);
                }
            } else {
                wp_send_json_error(['message' => __('Bitte zuerst Straße und fünfstellige PLZ eingeben oder Koordinaten angeben.', 'feuer-einsatzberichte')], 400);
            }
        } else {
            if ('' === $street || !preg_match('/^\d{5}$/', $postcode)) {
                wp_send_json_error(['message' => __('Bitte Straße und eine fünfstellige PLZ eingeben.', 'feuer-einsatzberichte')], 400);
            }

            $requested_limited_mode = in_array($highlight_settings['mode'] ?? 'full', ['length', 'radius'], true);

            $geocoded = $this->request_geocoded_address_data($street, $postcode, $city, $house_number);
            if (!$geocoded || !isset($geocoded['lat'], $geocoded['lng'])) {
                if ('' === $house_number) {
                    wp_send_json_error(['message' => __('Die Adresse konnte nicht gefunden werden. Bitte Eingabe prüfen.', 'feuer-einsatzberichte')], 404);
                }
                $geocoded = $this->request_geocoded_address_data($street, $postcode, $city);
                if (!$geocoded || !isset($geocoded['lat'], $geocoded['lng'])) {
                    wp_send_json_error(['message' => __('Weder Hausnummer noch Straße konnten gefunden werden. Bitte Adresse prüfen.', 'feuer-einsatzberichte')], 404);
                }
                $street_only_preview = true;
            }

            // Do not draw a radius or short segment around an unverified house.
            // A street-only overview still helps the editor correct the address.
            $requested_house_number = strtolower((string) preg_replace('/\s+/', '', $house_number));
            $resolved_house_number = strtolower((string) preg_replace('/\s+/', '', (string) ($geocoded['house_number'] ?? '')));
            if (!$street_only_preview && '' !== $requested_house_number && $requested_house_number !== $resolved_house_number) {
                $street_geocoded = '' === $resolved_house_number
                    ? $geocoded
                    : $this->request_geocoded_address_data($street, $postcode, $city);
                if (!$street_geocoded || !isset($street_geocoded['lat'], $street_geocoded['lng'])) {
                    wp_send_json_error([
                        'message' => __('Die Hausnummer konnte nicht bestätigt werden. Bitte Adresse prüfen oder genaue Koordinaten verwenden.', 'feuer-einsatzberichte'),
                    ], 422);
                }
                $geocoded = $street_geocoded;
                $street_only_preview = true;
            }
            if ('' === $requested_house_number && $requested_limited_mode) {
                // Never put an incident circle or a 100 m segment at an
                // arbitrary midpoint when no incident point was supplied.
                $street_only_preview = true;
            }
            if ('' !== $requested_house_number && $street_only_preview) {
                $house_number_suggestions = $this->request_street_house_number_suggestions(
                    $street,
                    $postcode,
                    $city,
                    $geocoded,
                    $house_number
                );
                wp_send_json_error([
                    'message' => !empty($house_number_suggestions)
                        ? __('Die Hausnummer konnte nicht bestätigt werden. Wählen Sie unten eine in OpenStreetMap gefundene Hausnummer oder verwenden Sie genaue Koordinaten.', 'feuer-einsatzberichte')
                        : __('Die Hausnummer konnte nicht bestätigt werden. Die Karte bleibt leer, damit kein anderer Einsatzort angezeigt wird. Bitte Hausnummer prüfen oder genaue Koordinaten wählen.', 'feuer-einsatzberichte'),
                    'house_numbers' => $house_number_suggestions,
                ], 422);
            }
            if ($street_only_preview) {
                $highlight_settings['mode'] = 'full';
                $highlight_settings['override_mode'] = 'full';
            }
        }

        $uses_limited_highlight = in_array($highlight_settings['mode'] ?? 'full', ['length', 'radius'], true);
        $geometry_payload = '' !== $street ? FEU_Einsatz_Street_Cache::get($street, $postcode, $city) : false;
        if (
            $geometry_payload
            && '' !== $house_number
            && !FEU_Einsatz_Template_Helpers::is_map_geometry_near_coordinates(
                $geometry_payload['geometry'], $geocoded['lat'], $geocoded['lng']
            )
        ) {
            // A street-only cache may describe the branch around house 15,
            // while this preview asks for house 255 on the same long street.
            $geometry_payload = false;
        }
        $had_cached_geometry = (bool) $geometry_payload;
        $has_focused_geometry = false;

        if (!$geometry_payload && '' !== $street && $uses_limited_highlight) {
            // For a limited display there is no need to fetch an entire long
            // street first. Start with the exact OSM neighbourhood instead.
            $geometry_payload = $this->request_focused_street_geometry_data($street, [
                'lat' => (float) $geocoded['lat'],
                'lng' => (float) $geocoded['lng'],
            ]);
            $has_focused_geometry = (bool) $geometry_payload;
        }

        if (!$geometry_payload && !$uses_limited_highlight && '' !== $street) {
            $geometry_payload = $this->request_street_geometry_data($street, $geocoded, $postcode, $city);
        }

        if ($geometry_payload && '' !== $street && (!$uses_limited_highlight || $had_cached_geometry)) {
            FEU_Einsatz_Street_Cache::set($street, $postcode, $city, $geometry_payload);
        }

        if ($uses_limited_highlight && '' !== $street && $geometry_payload && !$has_focused_geometry) {
            // The broad street cache may contain a different branch of a very
            // long road. Merge one exact, real OSM query around the confirmed
            // house coordinate before cropping the editor preview.
            $focused_geometry_payload = $this->request_focused_street_geometry_data($street, [
                'lat' => (float) $geocoded['lat'],
                'lng' => (float) $geocoded['lng'],
            ]);

            if ($focused_geometry_payload) {
                $geometry_payload = $geometry_payload
                    ? ($this->merge_geometry_payloads($geometry_payload, $focused_geometry_payload) ?: $focused_geometry_payload)
                    : $focused_geometry_payload;
                if ($had_cached_geometry) {
                    FEU_Einsatz_Street_Cache::set($street, $postcode, $city, $geometry_payload);
                }
            }
        }

        if (
            $geometry_payload
            && '' !== $house_number
            && !FEU_Einsatz_Template_Helpers::is_map_geometry_near_coordinates(
                $geometry_payload['geometry'], $geocoded['lat'], $geocoded['lng']
            )
        ) {
            $geometry_payload = false;
        }

        foreach ($extra_streets as $extra_street) {
            $extra_payload = FEU_Einsatz_Street_Cache::get($extra_street, $postcode, $city);
            if (is_array($extra_payload) && !empty($extra_payload['geometry'])) {
                if (!is_array($geometry_payload)) {
                    $geometry_payload = ['geometry' => [], 'center' => []];
                }
                $geometry_payload['geometry'] = array_merge(
                    (array) ($geometry_payload['geometry'] ?? []),
                    (array) $extra_payload['geometry']
                );
            }
        }

        $highlight = FEU_Einsatz_Template_Helpers::apply_street_highlight_mode(
            is_array($geometry_payload) && !empty($geometry_payload['geometry']) ? $geometry_payload['geometry'] : [],
            (float) $geocoded['lat'],
            (float) $geocoded['lng'],
            $highlight_settings
        );
        $markup = FEU_Einsatz_Template_Helpers::build_local_map_preview_markup([
            'latitude' => (float) $geocoded['lat'],
            'longitude' => (float) $geocoded['lng'],
            'center' => is_array($geometry_payload) ? ($geometry_payload['center'] ?? []) : [],
            'geometry' => $highlight['geometry'],
            'address' => '' !== $street ? trim($street . ', ' . $postcode . ' ' . $city) : __('Genauer Einsatzort', 'feuer-einsatzberichte'),
            'height' => 360,
            'highlight_mode' => $highlight['mode'],
            'highlight_radius_meters' => $highlight['radius_meters'],
            'show_marker' => !$street_only_preview,
        ]);

        if ($street_only_preview) {
            $preview_message = '' === $house_number
                ? __('Für Abschnitt oder Radius fehlt die Hausnummer. Die Karte zeigt vorläufig die ganze Straße. Alternativ genaue Koordinaten wählen.', 'feuer-einsatzberichte')
                : (empty($highlight['geometry'])
                ? __('Die Hausnummer konnte nicht bestätigt werden. Die Grundkarte zeigt nur die ungefähre Straßenlage; für Abschnitt oder Radius bitte genaue Koordinaten eingeben.', 'feuer-einsatzberichte')
                : __('Die Hausnummer konnte nicht bestätigt werden. Die Karte zeigt nur die Straße; für Abschnitt oder Radius bitte Hausnummer prüfen oder genaue Koordinaten eingeben.', 'feuer-einsatzberichte'));
        } elseif ('radius' === $highlight['mode']) {
            $preview_message = 'coordinates' === $location_mode
                ? __('Koordinaten übernommen. Der Radius wird auf der Karte angezeigt.', 'feuer-einsatzberichte')
                : __('Einsatzort gefunden. Der Radius wird auf der Karte angezeigt.', 'feuer-einsatzberichte');
        } elseif (empty($highlight['geometry'])) {
            $preview_message = __('Einsatzort gefunden. Für diese Straße liegt noch keine Liniengeometrie vor.', 'feuer-einsatzberichte');
        } else {
            $preview_message = __('Kartenvorschau aktualisiert.', 'feuer-einsatzberichte');
        }

        $response_data = [
            'markup' => $markup,
            'geometry' => $highlight['geometry'],
            'area_geometry' => $area_geometry,
            'location_mode' => $location_mode,
            'latitude' => (float) $geocoded['lat'],
            'longitude' => (float) $geocoded['lng'],
            'highlight_radius_meters' => $highlight['radius_meters'],
            'mode' => $highlight['mode'],
            'address_exact' => !$street_only_preview,
            'preview_mode_label' => $street_only_preview
                ? ('' === $house_number ? __('Straßenübersicht · Hausnummer fehlt', 'feuer-einsatzberichte') : __('Straßenübersicht · Hausnummer ungeprüft', 'feuer-einsatzberichte'))
                : '',
            'diagnostics' => [
                'segment_count' => count((array) $highlight['geometry']),
                'extra_street_count' => count($extra_streets),
                'area_point_count' => count($area_geometry),
                'source' => $had_cached_geometry ? __('Lokaler Straßencache', 'feuer-einsatzberichte') : __('Aktuelle OSM-Abfrage', 'feuer-einsatzberichte'),
            ],
            'message' => $preview_message,
        ];
        set_transient($preview_cache_key, $response_data, 2 * MINUTE_IN_SECONDS);

        wp_send_json_success($response_data);
    }

    public function ajax_generate_map_image() {
        check_ajax_referer('feu_einsatz_ajax_nonce', 'nonce');

        $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;
        if (
            !$post_id
            || !$this->current_user_can_manage_generated_map($post_id)
        ) {
            wp_send_json_error(['message' => __('Keine Berechtigung', 'feuer-einsatzberichte')], 403);
        }

        $address = isset($_POST['address']) ? sanitize_text_field(wp_unslash($_POST['address'])) : '';
        $strasse = isset($_POST['strasse']) ? sanitize_text_field(wp_unslash($_POST['strasse'])) : get_post_meta($post_id, '_feu_einsatz_strasse', true);
        $hausnummer = isset($_POST['hausnummer']) ? sanitize_text_field(wp_unslash($_POST['hausnummer'])) : get_post_meta($post_id, '_feu_einsatz_hausnummer', true);
        $plz = isset($_POST['plz']) ? sanitize_text_field(wp_unslash($_POST['plz'])) : get_post_meta($post_id, '_feu_einsatz_plz', true);
        $stadt = isset($_POST['stadt']) ? sanitize_text_field(wp_unslash($_POST['stadt'])) : get_post_meta($post_id, '_feu_einsatz_stadt', true);
        $display_street = FEU_Einsatz_Template_Helpers::strip_house_number_from_street($strasse);
        $location_mode = FEU_Einsatz_Template_Helpers::get_report_map_location_mode($post_id);

        if ('coordinates' === $location_mode) {
            $address = '' !== $address ? $address : __('Genauer Einsatzort', 'feuer-einsatzberichte');
        } elseif ('' === $address) {
            if ('' !== $display_street) {
                $address = $this->build_full_address($display_street, $plz, $stadt);
            }
        } else {
            $address = $this->build_full_address($display_street, $plz, $stadt);
        }

        if ('' === $address) {
            wp_send_json_error(['message' => __('Bitte geben Sie eine gültige Adresse ein.', 'feuer-einsatzberichte')], 400);
        }

        $this->clear_generated_map_queue($post_id, true);
        $this->clear_background_geocode_schedule($post_id);
        $this->update_generated_map_status(
            $post_id,
            'processing',
            [
                'stage' => 'map',
                'message' => __('Kartenbild wird gerade manuell erstellt.', 'feuer-einsatzberichte'),
            ]
        );

        $latitude = isset($_POST['latitude'])
            ? $this->sanitize_coordinate_value(wp_unslash($_POST['latitude']), 'lat')
            : '';
        $longitude = isset($_POST['longitude'])
            ? $this->sanitize_coordinate_value(wp_unslash($_POST['longitude']), 'lng')
            : '';

        if ('coordinates' === $location_mode && ('' === $latitude || '' === $longitude)) {
            $latitude = $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_latitude', true), 'lat');
            $longitude = $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_longitude', true), 'lng');
        }

        if ('' !== $latitude && '' !== $longitude) {
            update_post_meta($post_id, '_feu_einsatz_latitude', $latitude);
            update_post_meta($post_id, '_feu_einsatz_longitude', $longitude);
        }

        $geocoded_data = null;

        if ('address' === $location_mode && ('' === $latitude || '' === $longitude)) {
            $geocoded_data = $this->request_geocoded_address_data($strasse, $plz, $stadt, $hausnummer);
        }

        $map_preview_context = $this->build_map_preview_generation_context($post_id, $strasse, $plz, $stadt, $geocoded_data ?: [
            'lat' => $latitude,
            'lng' => $longitude,
        ], [
            'allow_focused_geometry_refresh' => true,
            'allow_remote_geometry_prime' => true,
            'fast_tile_mode' => true,
        ]);

        $result = $this->generate_map_image($post_id, $address, $map_preview_context);

        if (is_wp_error($result)) {
            FEU_Einsatz_Logger::log_runtime_error(
                'report_map_generation_failed',
                __('Kartenbild konnte nicht generiert werden.', 'feuer-einsatzberichte'),
                [
                    'post_id' => $post_id,
                    'address' => $address,
                    'message' => $result->get_error_message(),
                ]
            );
            $this->update_generated_map_status(
                $post_id,
                'error',
                [
                    'stage' => 'map',
                    'message' => __('Kartenbild konnte nicht manuell erstellt werden.', 'feuer-einsatzberichte'),
                    'last_error' => $result->get_error_message(),
                ]
            );
            wp_send_json_error(['message' => $result->get_error_message()], 500);
        }

        if (is_array($result) && !empty($result['url'])) {
            $publication_released = $this->maybe_release_deferred_publication($post_id);
            $this->update_generated_map_status(
                $post_id,
                'ready',
                [
                    'stage' => 'map',
                    'message' => $publication_released
                        ? __('Kartenbild wurde erstellt und der Bericht freigegeben.', 'feuer-einsatzberichte')
                        : __('Kartenbild wurde erfolgreich erstellt.', 'feuer-einsatzberichte'),
                    'completed_at' => time(),
                ]
            );
            $message = 'featured_image' === $result['mode']
                ? __('Kartenbild wurde als Beitragsbild gespeichert und steht als Karten-Fallback bereit.', 'feuer-einsatzberichte')
                : __('SVG-Kartenvorschau wurde gespeichert und steht als Karten-Fallback bereit.', 'feuer-einsatzberichte');

            wp_send_json_success([
                'message' => $message,
                'image_url' => $result['url'],
            ]);
        }

        $this->update_generated_map_status(
            $post_id,
            'error',
            [
                'stage' => 'map',
                'message' => __('Kartenbild konnte nicht manuell erstellt werden.', 'feuer-einsatzberichte'),
            ]
        );
        wp_send_json_error(['message' => __('Fehler beim Generieren des Kartenbildes.', 'feuer-einsatzberichte')], 500);
    }
}
