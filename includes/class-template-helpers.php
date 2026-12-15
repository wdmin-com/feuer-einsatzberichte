<?php
if (!defined('ABSPATH')) {
    exit;
}

class FEU_Einsatz_Template_Helpers {

    use FEU_Einsatz_Template_Helpers_Area_Features_Trait;
    use FEU_Einsatz_Template_Helpers_Report_Assets_Trait;
    use FEU_Einsatz_Template_Helpers_Incident_Map_Trait;
    use FEU_Einsatz_Template_Helpers_Local_Map_Markup_Trait;
    use FEU_Einsatz_Template_Helpers_Street_Geometry_Trait;
    use FEU_Einsatz_Template_Helpers_Public_Map_Cache_Trait;
    use FEU_Einsatz_Template_Helpers_Report_Context_Trait;

    private const OVERVIEW_CACHE_REVISION_OPTION = 'feu_einsatz_overview_cache_revision';

    public static function invalidate_overview_cache(): void {
        update_option(self::OVERVIEW_CACHE_REVISION_OPTION, wp_generate_uuid4(), false);
    }

    public static function invalidate_overview_cache_for_post($post_id): void {
        $post_id = absint($post_id);
        if ($post_id && FEU_Einsatz_Report_Post_Type::is_marked_report($post_id)) {
            self::invalidate_overview_cache();
        }
    }

    public static function invalidate_overview_cache_for_meta($meta_id, $post_id, $meta_key): void {
        if (FEU_Einsatz_Report_Post_Type::MARKER_META === (string) $meta_key) {
            self::invalidate_overview_cache();
        } elseif (in_array((string) $meta_key, ['_feu_einsatz_datum', '_feu_einsatz_uhrzeit'], true)) {
            self::invalidate_overview_cache_for_post($post_id);
        }
    }

    public static function invalidate_overview_cache_for_terms($post_id, $terms, $tt_ids, $taxonomy): void {
        if (in_array((string) $taxonomy, ['category', FEU_Einsatz_Report_Taxonomy::TAXONOMY], true)) {
            self::invalidate_overview_cache_for_post($post_id);
        }
    }

    public static function invalidate_overview_cache_for_term($term_id, $tt_id, $taxonomy): void {
        if (in_array((string) $taxonomy, ['category', FEU_Einsatz_Report_Taxonomy::TAXONOMY], true)) {
            self::invalidate_overview_cache();
        }
    }

    private static function get_overview_cache_revision(): string {
        return self::PUBLIC_MAP_RENDER_REVISION . '-' . (string) get_option(self::OVERVIEW_CACHE_REVISION_OPTION, 'initial');
    }

    public static function prime_public_map_in_background($post_id): void {
        $post_id = absint($post_id);
        if (!$post_id || !FEU_Einsatz_Report_Post_Type::is_marked_report($post_id)) {
            return;
        }
        $street = trim((string) get_post_meta($post_id, '_feu_einsatz_strasse', true));
        if ('' === $street) {
            return;
        }
        self::prime_public_map_data(
            $post_id,
            $street,
            (string) get_post_meta($post_id, '_feu_einsatz_plz', true),
            (string) get_post_meta($post_id, '_feu_einsatz_stadt', true)
        );
    }

    public static function prime_public_station_in_background(): void {
        self::get_station_feature_from_settings();
    }

    /**
     * Increment when the public report context gains data that must not be
     * served from an older, otherwise valid transient.
     */
    const SINGLE_CONTEXT_CACHE_VERSION = '19';

    /**
     * Marks geometry that was resolved with the exact, local Overpass query.
     * A Nominatim result is also marked explicitly once its real street ways
     * have been merged, so a temporarily unavailable Overpass mirror does not
     * make an already complete route look stale again.
     */
    const FOCUSED_GEOMETRY_SOURCE_META = '_feu_einsatz_street_geometry_source';
    const ADDRESS_COORDINATES_META = '_feu_einsatz_coordinates_address_key';
    const MAP_HIGHLIGHT_OVERRIDE_META = '_feu_einsatz_map_highlight_override';
    const MAP_HIGHLIGHT_LENGTH_META = '_feu_einsatz_map_highlight_length_meters';
    const MAP_HIGHLIGHT_RADIUS_META = '_feu_einsatz_map_highlight_radius_meters';
    const MAP_LOCATION_MODE_META = '_feu_einsatz_map_location_mode';
    const MAP_EXTRA_STREETS_META = '_feu_einsatz_map_extra_streets';
    const MAP_AREA_GEOJSON_META = '_feu_einsatz_map_area_geojson';
    const MAP_PUBLIC_PRECISION_META = '_feu_einsatz_map_public_precision';
    const PUBLIC_MAP_RENDER_REVISION = 'selected-shape-v1';
    const MAP_HISTORY_META = '_feu_einsatz_map_history';
    const FOCUSED_GEOMETRY_SOURCE = 'overpass-focused-v7';
    const NOMINATIM_GEOMETRY_SOURCE = 'nominatim-street-v7';
    const NOMINATIM_STREET_GEOMETRY_MAX_PAGES = 4;

    const NOMINATIM_SEARCH_URL = 'https://nominatim.openstreetmap.org/search';
    const OVERPASS_API_URL = 'https://overpass-api.de/api/interpreter';
    const OVERPASS_FALLBACK_API_URLS = [
        'https://overpass.kumi.systems/api/interpreter',
        'https://overpass.private.coffee/api/interpreter',
    ];

    public static function render($template, $data = []) {
        $plugin_root = realpath(FEU_EINSATZ_PLUGIN_DIR);

        if (false === $plugin_root) {
            return '';
        }

        $plugin_root = trailingslashit(wp_normalize_path($plugin_root));
        $template_path = realpath(trailingslashit(FEU_EINSATZ_PLUGIN_DIR) . ltrim((string) $template, '/\\'));

        if (false === $template_path) {
            return '';
        }

        $template_path = wp_normalize_path($template_path);

        if (0 !== strpos($template_path, $plugin_root) || !file_exists($template_path)) {
            return '';
        }

        if (!empty($data) && is_array($data)) {
            extract($data, EXTR_SKIP);
        }

        ob_start();
        try {
            include $template_path;
        } catch (Throwable $e) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }

            throw $e;
        }

        return (string) ob_get_clean();
    }

    public static function render_guarded($template, $data = [], $label = '') {
        try {
            return self::render($template, $data);
        } catch (Throwable $e) {
            if (class_exists('FEU_Einsatz_Logger')) {
                FEU_Einsatz_Logger::log(
                    'template_render_failed',
                    'plugin_error',
                    0,
                    sprintf('Template render failed: %s', (string) $template),
                    [
                        'template' => (string) $template,
                        'label' => (string) $label,
                        'error' => $e->getMessage(),
                        'file' => $e->getFile(),
                        'line' => (int) $e->getLine(),
                    ]
                );
            }

            $title = '' !== (string) $label ? (string) $label : (string) $template;

            return '<div class="notice notice-error inline feu-einsatz-template-error">'
                . '<p><strong>' . esc_html__('Dieser Bereich konnte nicht geladen werden.', 'feuer-einsatzberichte') . '</strong></p>'
                . '<p>' . esc_html($title) . '</p>'
                . '<p><code>' . esc_html($e->getMessage()) . '</code></p>'
                . '</div>';
        }
    }

    public static function sanitize_overview_year($value) {
        $value = sanitize_text_field((string) $value);

        return preg_match('/^\d{4}$/', $value) ? $value : '';
    }

    public static function normalize_report_card_variant($value) {
        $variant = sanitize_key((string) $value);

        $variant_map = [
            '' => 'modern',
            'new' => 'modern',
            'modern' => 'modern',
            'aktuell' => 'modern',
            'side' => 'modern',
            'left' => 'modern',
            'image-left' => 'modern',
            'classic' => 'classic',
            'legacy' => 'classic',
            'old' => 'classic',
            'alt' => 'classic',
            'vorher' => 'classic',
            'top' => 'top',
            'vertical' => 'top',
            'image-top' => 'top',
            'bild-oben' => 'top',
            'minimal' => 'minimal',
            'text' => 'minimal',
            'no-image' => 'minimal',
            'ohne-bild' => 'minimal',
            'banner' => 'banner',
            'hero' => 'banner',
            'cover' => 'banner',
            'poster' => 'poster',
            'visual' => 'poster',
            'outline' => 'outline',
            'border' => 'outline',
            'framed' => 'outline',
            'magazine' => 'magazine',
            'editorial' => 'magazine',
            'mag' => 'magazine',
            'magazine-left' => 'magazine-left',
            'editorial-left' => 'magazine-left',
            'mag-left' => 'magazine-left',
        ];

        return isset($variant_map[$variant]) ? $variant_map[$variant] : 'modern';
    }

    public static function normalize_related_reports_display($value) {
        $display = sanitize_key((string) $value);

        if (in_array($display, ['disabled', 'cards', 'list'], true)) {
            return $display;
        }

        return 'cards';
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::get_social_share_network_definitions() directly. */
    public static function get_social_share_network_definitions() {
        return FEU_Einsatz_Social_Share_Settings::get_social_share_network_definitions();
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::get_default_social_share_networks() directly. */
    public static function get_default_social_share_networks() {
        return FEU_Einsatz_Social_Share_Settings::get_default_social_share_networks();
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::normalize_social_share_networks() directly. */
    public static function normalize_social_share_networks($values) {
        return FEU_Einsatz_Social_Share_Settings::normalize_social_share_networks($values);
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::normalize_social_share_account_handle() directly. */
    public static function normalize_social_share_account_handle($value) {
        return FEU_Einsatz_Social_Share_Settings::normalize_social_share_account_handle($value);
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::get_public_share_image_signature() directly. */
    public static function get_public_share_image_signature($post_id, $expires_at = 0) {
        return FEU_Einsatz_Social_Share_Settings::get_public_share_image_signature($post_id, $expires_at);
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::get_social_share_field_definitions() directly. */
    public static function get_social_share_field_definitions() {
        return FEU_Einsatz_Social_Share_Settings::get_social_share_field_definitions();
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::get_default_social_share_fields() directly. */
    public static function get_default_social_share_fields() {
        return FEU_Einsatz_Social_Share_Settings::get_default_social_share_fields();
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::normalize_social_share_fields() directly. */
    public static function normalize_social_share_fields($values) {
        return FEU_Einsatz_Social_Share_Settings::normalize_social_share_fields($values);
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::normalize_social_share_image_mode() directly. */
    public static function normalize_social_share_image_mode($value) {
        return FEU_Einsatz_Social_Share_Settings::normalize_social_share_image_mode($value);
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::get_social_share_layout_definitions() directly. */
    public static function get_social_share_layout_definitions() {
        return FEU_Einsatz_Social_Share_Settings::get_social_share_layout_definitions();
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::normalize_social_share_layout() directly. */
    public static function normalize_social_share_layout($value) {
        return FEU_Einsatz_Social_Share_Settings::normalize_social_share_layout($value);
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::get_social_share_text_align_options() directly. */
    public static function get_social_share_text_align_options() {
        return FEU_Einsatz_Social_Share_Settings::get_social_share_text_align_options();
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::normalize_social_share_text_align() directly. */
    public static function normalize_social_share_text_align($value) {
        return FEU_Einsatz_Social_Share_Settings::normalize_social_share_text_align($value);
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::get_social_share_logo_position_options() directly. */
    public static function get_social_share_logo_position_options() {
        return FEU_Einsatz_Social_Share_Settings::get_social_share_logo_position_options();
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::normalize_social_share_logo_position() directly. */
    public static function normalize_social_share_logo_position($value) {
        return FEU_Einsatz_Social_Share_Settings::normalize_social_share_logo_position($value);
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::get_social_share_card_dimensions() directly. */
    public static function get_social_share_card_dimensions($layout = 'wide') {
        return FEU_Einsatz_Social_Share_Settings::get_social_share_card_dimensions($layout);
    }

    /** @deprecated Use FEU_Einsatz_Social_Share_Settings::normalize_social_share_card_text() directly. */
    public static function normalize_social_share_card_text($value, $fallback = '') {
        return FEU_Einsatz_Social_Share_Settings::normalize_social_share_card_text($value, $fallback);
    }

    public static function get_street_suggestions($limit = 250) {
        $records = self::get_street_suggestion_records($limit);
        $suggestions = [];

        foreach ($records as $record) {
            $street = isset($record['street']) ? trim((string) $record['street']) : '';

            if ('' === $street) {
                continue;
            }

            $key = function_exists('mb_strtolower')
                ? mb_strtolower($street, 'UTF-8')
                : strtolower($street);

            if (!isset($suggestions[$key])) {
                $suggestions[$key] = $street;
            }
        }

        return array_values($suggestions);
    }

    public static function get_street_suggestion_records($limit = 500) {
        $limit = max(20, min(1000, absint($limit)));
        $records = [];
        $indexed_records = [];

        if (class_exists('FEU_Einsatz_Database') && method_exists('FEU_Einsatz_Database', 'get_active_instance')) {
            $database = FEU_Einsatz_Database::get_active_instance();
        } else {
            $database = null;
        }

        if ($database instanceof FEU_Einsatz_Database) {
            $registry_rows = $database->get_street_registry_entries(['limit' => $limit]);

            foreach ((array) $registry_rows as $row) {
                $street = isset($row->street) ? sanitize_text_field((string) $row->street) : '';
                $street = trim((string) self::strip_house_number_from_street($street));
                $plz = isset($row->postcode) ? preg_replace('/\D+/', '', (string) $row->postcode) : '';
                $city = isset($row->city) ? sanitize_text_field((string) $row->city) : '';

                if ('' === $street) {
                    continue;
                }

                if ('' !== $plz && !preg_match('/^\d{5}$/', $plz)) {
                    $plz = '';
                }

                $street_key = function_exists('mb_strtolower')
                    ? mb_strtolower($street, 'UTF-8')
                    : strtolower($street);
                $record_key = $street_key . '|' . $plz . '|' . $city;

                $indexed_records[$record_key] = [
                    'street' => $street,
                    'plz' => $plz,
                    'city' => $city,
                    'usage_count' => 0,
                    'last_used' => isset($row->created_at) ? sanitize_text_field((string) $row->created_at) : '',
                    'source' => 'registry',
                ];
            }
        }

        global $wpdb;

        if (!is_object($wpdb) || empty($wpdb->postmeta) || empty($wpdb->posts)) {
            return array_values($indexed_records);
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "
                SELECT
                    street.meta_value AS street,
                    COALESCE(plz.meta_value, '') AS plz,
                    COALESCE(city.meta_value, '') AS city,
                    COUNT(DISTINCT posts.ID) AS usage_count,
                    MAX(posts.post_date) AS last_used
                FROM {$wpdb->postmeta} street
                LEFT JOIN {$wpdb->postmeta} plz
                    ON plz.post_id = street.post_id
                    AND plz.meta_key = %s
                LEFT JOIN {$wpdb->postmeta} city
                    ON city.post_id = street.post_id
                    AND city.meta_key = %s
                INNER JOIN {$wpdb->posts} posts
                    ON posts.ID = street.post_id
                WHERE street.meta_key = %s
                  AND street.meta_value <> ''
                  AND posts.post_type IN ('post', 'einsatzbericht')
                  AND posts.post_status NOT IN ('trash', 'auto-draft')
                  AND EXISTS (
                      SELECT 1 FROM {$wpdb->postmeta} marker
                      WHERE marker.post_id = posts.ID
                        AND marker.meta_key = '_feu_einsatz_einsatzbericht'
                        AND marker.meta_value = '1'
                  )
                GROUP BY street.meta_value, plz.meta_value, city.meta_value
                ORDER BY usage_count DESC, street.meta_value ASC
                LIMIT %d
                ",
                '_feu_einsatz_plz',
                '_feu_einsatz_stadt',
                '_feu_einsatz_strasse',
                $limit
            )
        );

        foreach ((array) $rows as $row) {
            $street = isset($row->street) ? sanitize_text_field((string) $row->street) : '';
            $street = trim((string) self::strip_house_number_from_street($street));
            $plz = isset($row->plz) ? preg_replace('/\D+/', '', (string) $row->plz) : '';
            $city = isset($row->city) ? sanitize_text_field((string) $row->city) : '';

            if ('' === $street) {
                continue;
            }

            if ('' !== $plz && !preg_match('/^\d{5}$/', $plz)) {
                $plz = '';
            }

            $street_key = function_exists('mb_strtolower')
                ? mb_strtolower($street, 'UTF-8')
                : strtolower($street);
            $record_key = $street_key . '|' . $plz . '|' . $city;

            if (isset($indexed_records[$record_key])) {
                $indexed_records[$record_key]['usage_count'] += max(1, absint($row->usage_count ?? 1));
                continue;
            }

            $indexed_records[$record_key] = [
                'street' => $street,
                'plz' => $plz,
                'city' => $city,
                'usage_count' => max(1, absint($row->usage_count ?? 1)),
                'last_used' => isset($row->last_used) ? sanitize_text_field((string) $row->last_used) : '',
                'source' => 'reports',
            ];
        }

        uasort($indexed_records, static function ($left, $right) {
            $source_compare = ((string) ($left['source'] ?? '')) === 'registry' && ((string) ($right['source'] ?? '')) !== 'registry'
                ? -1
                : ((((string) ($right['source'] ?? '')) === 'registry' && ((string) ($left['source'] ?? '')) !== 'registry') ? 1 : 0);

            if (0 !== $source_compare) {
                return $source_compare;
            }

            $usage_compare = ((int) ($right['usage_count'] ?? 0)) <=> ((int) ($left['usage_count'] ?? 0));

            if (0 !== $usage_compare) {
                return $usage_compare;
            }

            return strnatcasecmp((string) ($left['street'] ?? ''), (string) ($right['street'] ?? ''));
        });

        foreach ($indexed_records as $record_key => $record) {
            unset($indexed_records[$record_key]['source']);
        }

        return array_values($indexed_records);
    }

    public static function search_street_suggestion_records($query, $limit = 5) {
        $query = trim((string) $query);
        $limit = max(1, min(20, absint($limit)));

        if ('' === $query) {
            return [];
        }

        $normalized_query = function_exists('mb_strtolower')
            ? mb_strtolower($query, 'UTF-8')
            : strtolower($query);

        $records = self::get_street_suggestion_records(500);
        $matches = [];

        foreach ($records as $record) {
            $street = isset($record['street']) ? trim((string) $record['street']) : '';

            if ('' === $street) {
                continue;
            }

            $normalized_street = function_exists('mb_strtolower')
                ? mb_strtolower($street, 'UTF-8')
                : strtolower($street);

            $position = strpos($normalized_street, $normalized_query);

            if (false === $position) {
                continue;
            }

            $record['_match_position'] = (int) $position;
            $record['_starts_with'] = 0 === $position ? 1 : 0;
            $matches[] = $record;
        }

        usort($matches, static function ($left, $right) {
            $starts_with_compare = ((int) ($right['_starts_with'] ?? 0)) <=> ((int) ($left['_starts_with'] ?? 0));

            if (0 !== $starts_with_compare) {
                return $starts_with_compare;
            }

            $position_compare = ((int) ($left['_match_position'] ?? 9999)) <=> ((int) ($right['_match_position'] ?? 9999));

            if (0 !== $position_compare) {
                return $position_compare;
            }

            $usage_compare = ((int) ($right['usage_count'] ?? 0)) <=> ((int) ($left['usage_count'] ?? 0));

            if (0 !== $usage_compare) {
                return $usage_compare;
            }

            return strnatcasecmp((string) ($left['street'] ?? ''), (string) ($right['street'] ?? ''));
        });

        $matches = array_slice($matches, 0, $limit);

        foreach ($matches as &$match) {
            unset($match['_match_position'], $match['_starts_with']);
        }
        unset($match);

        return array_values($matches);
    }

    public static function get_default_single_info_fields() {
        return ['street', 'location', 'date', 'time', 'category', 'organizations'];
    }

    public static function normalize_single_info_fields($values) {
        $allowed = self::get_default_single_info_fields();
        $normalized = array_values(array_intersect(
            $allowed,
            array_map('sanitize_key', (array) $values)
        ));

        return array_values(array_unique($normalized));
    }

    public static function normalize_single_organizations_display($value) {
        $mode = sanitize_key((string) $value);
        return in_array($mode, ['chips', 'text'], true) ? $mode : 'chips';
    }

    public static function normalize_single_map_display_mode($value) {
        $mode = sanitize_key((string) $value);

        if (in_array($mode, ['live', 'image', 'disabled'], true)) {
            return $mode;
        }

        return 'live';
    }

    public static function normalize_overview_map_mode($value) {
        $mode = sanitize_key((string) $value);
        return in_array($mode, ['all', 'latest', 'none'], true) ? $mode : 'all';
    }

    public static function normalize_single_map_privacy_mode($value) {
        $mode = sanitize_key((string) $value);

        if (in_array($mode, ['always', 'consent_hide', 'consent_image'], true)) {
            return $mode;
        }

        return 'always';
    }

    public static function has_cookie_map_consent_integration() {
        return function_exists('feuer_cookie_analytics_feuer_plugin_resource')
            || function_exists('feuer_cookie_analytics_consent_allows')
            || function_exists('ff_cookie_has_consent')
            || function_exists('feuer_cookie_has_category_consent')
            || function_exists('feuer_cookie_header_macro')
            || function_exists('feuer_cookie_footer_macro');
    }

    public static function has_cookie_map_consent() {
        if (function_exists('feuer_cookie_analytics_consent_allows')) {
            return (bool) feuer_cookie_analytics_consent_allows('feuer-einsatzberichte', 'openstreetmap-tiles');
        }

        if (function_exists('ff_cookie_has_consent')) {
            return (bool) ff_cookie_has_consent('leaflet_osm');
        }

        if (function_exists('feuer_cookie_has_category_consent')) {
            return (bool) feuer_cookie_has_category_consent('maps');
        }

        return true;
    }

    public static function render_cookie_macro($position = 'header') {
        $position = 'footer' === sanitize_key((string) $position) ? 'footer' : 'header';

        ob_start();

        if ('header' === $position && function_exists('feuer_cookie_header_macro')) {
            feuer_cookie_header_macro();
        }

        if ('footer' === $position && function_exists('feuer_cookie_footer_macro')) {
            feuer_cookie_footer_macro();
        }

        return (string) ob_get_clean();
    }

    public static function get_overview_report_card_template($variant) {
        $variant = self::normalize_report_card_variant($variant);

        switch ($variant) {
            case 'classic':
                return 'templates/public/overview/partials/report-card-classic.php';
            case 'top':
                return 'templates/public/overview/partials/report-card-top.php';
            case 'minimal':
                return 'templates/public/overview/partials/report-card-minimal.php';
            case 'banner':
                return 'templates/public/overview/partials/report-card-banner.php';
            case 'poster':
                return 'templates/public/overview/partials/report-card-poster.php';
            case 'outline':
                return 'templates/public/overview/partials/report-card-outline.php';
            case 'magazine':
                return 'templates/public/overview/partials/report-card-magazine.php';
            case 'magazine-left':
                return 'templates/public/overview/partials/report-card-magazine-left.php';
            case 'modern':
            default:
                return 'templates/public/overview/partials/report-card.php';
        }
    }

    public static function get_report_card_variant_definitions() {
        return [
            'modern' => [
                'label' => __('Modern', 'feuer-einsatzberichte'),
                'description' => __('Aktuelle Standardkarte mit ausgewogener Bild- und Textflaeche.', 'feuer-einsatzberichte'),
            ],
            'classic' => [
                'label' => __('Classic', 'feuer-einsatzberichte'),
                'description' => __('Kompaktere Variante mit bewusst kuerzerem Beschreibungstext.', 'feuer-einsatzberichte'),
            ],
            'top' => [
                'label' => __('Top', 'feuer-einsatzberichte'),
                'description' => __('Vertikale Karte mit Bildbereich oberhalb des Inhalts.', 'feuer-einsatzberichte'),
            ],
            'minimal' => [
                'label' => __('Minimal', 'feuer-einsatzberichte'),
                'description' => __('Reduzierte Textkarte ohne Bild für sehr kompakte Listen.', 'feuer-einsatzberichte'),
            ],
            'banner' => [
                'label' => __('Banner', 'feuer-einsatzberichte'),
                'description' => __('Breite Hero-Karte mit starkem Bildfokus im Hintergrund.', 'feuer-einsatzberichte'),
            ],
            'poster' => [
                'label' => __('Poster', 'feuer-einsatzberichte'),
                'description' => __('Bildstarke Variante mit plakatartiger Gewichtung des Vorschaubilds.', 'feuer-einsatzberichte'),
            ],
            'outline' => [
                'label' => __('Outline', 'feuer-einsatzberichte'),
                'description' => __('Leichte, gerahmte Karte mit ruhigerer Darstellung.', 'feuer-einsatzberichte'),
            ],
            'magazine' => [
                'label' => __('Magazine', 'feuer-einsatzberichte'),
                'description' => __('Editorial-artige Karte mit magazinartiger Aufteilung.', 'feuer-einsatzberichte'),
            ],
            'magazine-left' => [
                'label' => __('Magazine Left', 'feuer-einsatzberichte'),
                'description' => __('Wie Magazine, jedoch mit Bildbereich links statt rechts.', 'feuer-einsatzberichte'),
            ],
        ];
    }

    public static function format_participant_name($vorname, $nachname, $separator = ', ') {
        $parts = array_filter([
            trim((string) $vorname),
            trim((string) $nachname),
        ], static function($value) {
            return '' !== $value;
        });

        return implode((string) $separator, $parts);
    }

    public static function participant_participation_percent($participant_calls, $total_calls) {
        $total_calls = max(0, (int) $total_calls);
        if (0 === $total_calls) {
            return 0.0;
        }

        // Truncate to one decimal so a value just below the threshold never displays as meeting it.
        return min(100.0, floor(max(0, (int) $participant_calls) * 1000 / $total_calls) / 10);
    }

    public static function participant_below_minimum($participant_calls, $total_calls, $minimum_percent) {
        $total_calls = max(0, (int) $total_calls);
        $minimum_percent = max(0, min(100, (int) $minimum_percent));

        return $total_calls > 0
            && max(0, (int) $participant_calls) * 100 < $minimum_percent * $total_calls;
    }


}




