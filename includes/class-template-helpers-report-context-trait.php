<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Report details, breadcrumbs, participant and organization data, and overview contexts.
 */
trait FEU_Einsatz_Template_Helpers_Report_Context_Trait {
    public static function get_event_datetime($post_id) {
        $event_date = trim((string) get_post_meta($post_id, '_feu_einsatz_datum', true));
        $event_time = trim((string) get_post_meta($post_id, '_feu_einsatz_uhrzeit', true));

        $formatted_date = get_the_date('d.m.Y', $post_id);

        if ('' !== $event_date) {
            $timestamp = strtotime($event_date);

            if (false !== $timestamp) {
                $formatted_date = date_i18n('d.m.Y', $timestamp);
            }
        }

        $formatted_time = '';

        if ('' !== $event_time) {
            $formatted_time = $event_time . ' Uhr';
        } else {
            $post_time = get_the_time('H:i', $post_id);

            if ($post_time) {
                $formatted_time = $post_time . ' Uhr';
            }
        }

        return [
            'date' => $formatted_date,
            'time' => $formatted_time,
        ];
    }

    private static function normalize_related_ids($values) {
        $normalized_ids = [];

        foreach ((array) $values as $value) {
            if (is_array($value) && isset($value['id'])) {
                $value = $value['id'];
            }

            $value = absint($value);

            if ($value > 0) {
                $normalized_ids[] = $value;
            }
        }

        return array_values(array_unique($normalized_ids));
    }

    private static function build_location_label($street, $plz, $city, $district = '') {
        $street = self::strip_house_number_from_street($street);
        $plz = trim((string) $plz);
        $city = trim((string) $city);
        $district = trim((string) $district);
        $location_parts = [];

        if ('' !== $street) {
            $location_parts[] = $street;
        }

        $city_line = trim(implode(' ', array_filter([$plz, $city, $district], static function($value) {
            return '' !== trim((string) $value);
        })));

        if ('' !== $city_line) {
            $location_parts[] = $city_line;
        }

        return implode(', ', $location_parts);
    }

    private static function get_participant_names($participant_ids) {
        global $wpdb;

        $participant_ids = self::normalize_related_ids($participant_ids);

        if (empty($participant_ids)) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($participant_ids), '%d'));
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, vorname, nachname FROM {$wpdb->prefix}feu_einsatz_teilnehmer WHERE id IN ({$placeholders})",
                $participant_ids
            )
        );

        if (!is_array($results)) {
            return [];
        }

        $indexed_results = [];

        foreach ($results as $result) {
            $indexed_results[(int) $result->id] = self::format_participant_name($result->vorname, $result->nachname);
        }

        $ordered_names = [];

        foreach ($participant_ids as $participant_id) {
            if (!empty($indexed_results[$participant_id])) {
                $ordered_names[] = $indexed_results[$participant_id];
            }
        }

        return $ordered_names;
    }

    private static function build_gallery_items($gallery_ids, $can_generate_runtime_assets = false) {
        $gallery_items = [];
        $gallery_ids = self::normalize_related_ids($gallery_ids);
        $image_watermark_enabled = class_exists('FEU_Einsatz_Image_Protection') && FEU_Einsatz_Image_Protection::is_image_watermark_enabled();

        foreach ($gallery_ids as $attachment_id) {
            $protected_urls = $image_watermark_enabled
                ? FEU_Einsatz_Image_Protection::get_protected_image_urls($attachment_id, $can_generate_runtime_assets)
                : false;
            // A missing generated copy must never expose the original through
            // the public gallery while image watermarking is configured.
            if ($image_watermark_enabled && !$protected_urls) {
                continue;
            }
            $thumb_data = wp_get_attachment_image_src($attachment_id, 'medium_large');
            $thumb_url = is_array($thumb_data) ? $thumb_data[0] : false;
            $full_url = wp_get_attachment_image_url($attachment_id, 'full');

            if ($protected_urls && !empty($protected_urls['thumb']) && !empty($protected_urls['full'])) {
                $thumb_url = $protected_urls['thumb'];
                $full_url = $protected_urls['full'];
            }

            if (!$thumb_url || !$full_url) {
                continue;
            }

            $alt = trim((string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true));
            if ('' === $alt) {
                $alt = trim((string) get_the_title($attachment_id));
            }
            if ('' === $alt) {
                $alt = __('Einsatzfoto', 'feuer-einsatzberichte');
            }

            $gallery_items[] = [
                'thumb' => $thumb_url,
                'full' => $full_url,
                'alt' => $alt,
                'embedded_watermark' => !empty($protected_urls['embedded']),
                'width' => is_array($thumb_data) ? (int) $thumb_data[1] : 0,
                'height' => is_array($thumb_data) ? (int) $thumb_data[2] : 0,
                'srcset' => $protected_urls ? '' : (string) wp_get_attachment_image_srcset($attachment_id, 'medium_large'),
            ];
        }

        return $gallery_items;
    }

    private static function build_overview_report_entry($post, $deepest_category = null, $post_number_data = []) {
        if (!($post instanceof WP_Post)) {
            return null;
        }

        $post_id = (int) $post->ID;
        $event_datetime = self::get_event_datetime($post_id);
        $gallery_ids = get_post_meta($post_id, '_feu_einsatz_gallery', true);
        $card_image = self::get_card_image_data($post_id, 'medium_large');
        $street = self::strip_house_number_from_street(get_post_meta($post_id, '_feu_einsatz_strasse', true));
        $city = trim((string) get_post_meta($post_id, '_feu_einsatz_stadt', true));
        $plz = trim((string) get_post_meta($post_id, '_feu_einsatz_plz', true));
        $category_data = null;

        if ($deepest_category instanceof WP_Term) {
            $category_data = [
                'id' => (int) $deepest_category->term_id,
                'name' => (string) $deepest_category->name,
                'slug' => (string) $deepest_category->slug,
            ];
        } elseif (is_array($deepest_category) && !empty($deepest_category['name'])) {
            $category_data = [
                'id' => isset($deepest_category['id']) ? (int) $deepest_category['id'] : 0,
                'name' => (string) $deepest_category['name'],
                'slug' => isset($deepest_category['slug']) ? (string) $deepest_category['slug'] : '',
            ];
        }

        return [
            'id' => $post_id,
            'title' => get_the_title($post_id),
            'permalink' => get_permalink($post_id),
            'excerpt' => wp_trim_words(get_the_excerpt($post_id), 28),
            'image_url' => $card_image['url'],
            'image_attachment_id' => isset($card_image['attachment_id']) ? (int) $card_image['attachment_id'] : 0,
            'image_is_map' => !empty($card_image['is_map']),
            'event_date' => $event_datetime['date'],
            'event_time' => $event_datetime['time'],
            'category' => $category_data,
            'number' => isset($post_number_data['number']) ? (int) $post_number_data['number'] : 0,
            'year' => isset($post_number_data['year']) ? (int) $post_number_data['year'] : (int) self::get_overview_report_year($post_id),
            'has_photos' => !empty(self::normalize_related_ids($gallery_ids)),
            'street' => $street,
            'postcode' => $plz,
            'city' => $city,
            'location' => self::build_location_label($street, $plz, $city),
        ];
    }

    private static function get_posts_page_breadcrumb_url() {
        $posts_page_id = (int) get_option('page_for_posts');

        if ($posts_page_id > 0) {
            $posts_page_url = get_permalink($posts_page_id);

            if ($posts_page_url) {
                return $posts_page_url;
            }
        }

        return home_url('/');
    }

    private static function build_single_breadcrumb_items($post, $deepest_category = null) {
        if (!($post instanceof WP_Post)) {
            return [];
        }

        $items = [
            [
                'label' => get_bloginfo('name'),
                'url' => home_url('/'),
            ],
        ];

        $root_category = self::find_root_category();

        if ($root_category instanceof WP_Term) {
            $root_category_link = get_category_link($root_category);
            $items[] = [
                'label' => (string) $root_category->name,
                'url' => !is_wp_error($root_category_link) ? $root_category_link : '',
            ];
        } else {
            $items[] = [
                'label' => __('Einsätze', 'feuer-einsatzberichte'),
                'url' => home_url('/'),
            ];
        }

        if ($deepest_category instanceof WP_Term) {
            if (!($root_category instanceof WP_Term) || (int) $root_category->term_id !== (int) $deepest_category->term_id) {
                $items[] = [
                    'label' => (string) $deepest_category->name,
                    'url' => FEU_Einsatz_Report_Taxonomy::get_report_term_url($deepest_category),
                ];
            }
        }

        $items[] = [
            'label' => get_the_title($post->ID),
            'url' => '',
        ];

        return $items;
    }

    private static function get_related_report_entries($current_post_id, $limit = 4) {
        $current_post_id = (int) $current_post_id;
        $limit = max(1, (int) $limit);
        $root_category = self::find_root_category();
        $root_category_id = $root_category instanceof WP_Term ? (int) $root_category->term_id : 0;

        $query_args = [
            'post_type' => FEU_Einsatz_Report_Post_Type::readable_post_types(),
            'post_status' => 'publish',
            'posts_per_page' => max(12, $limit * 4),
            'post__not_in' => [$current_post_id],
            'orderby' => 'date',
            'order' => 'DESC',
            'meta_query' => [
                [
                    'key' => '_feu_einsatz_einsatzbericht',
                    'value' => '1',
                    'compare' => '=',
                ],
            ],
            'no_found_rows' => true,
            'update_post_meta_cache' => true,
            'update_post_term_cache' => true,
        ];

        if ($root_category_id > 0 && !FEU_Einsatz_Report_Taxonomy::enabled()) {
            $query_args['tax_query'] = [
                [
                    'taxonomy' => 'category',
                    'field' => 'term_id',
                    'terms' => [$root_category_id],
                    'include_children' => true,
                ],
            ];
        }

        $related_posts = get_posts($query_args);

        if (empty($related_posts)) {
            return [];
        }

        $entries = [];

        foreach ((array) $related_posts as $related_post) {
            if (!($related_post instanceof WP_Post)) {
                continue;
            }

            $related_post_id = (int) $related_post->ID;
            $deepest_category = self::get_deepest_category($related_post_id);
            $post_number_data = self::get_report_number_data($related_post_id);

            $report_entry = self::build_overview_report_entry($related_post, $deepest_category, $post_number_data);

            if (is_array($report_entry)) {
                $entries[] = $report_entry;

                if (count($entries) >= $limit) {
                    break;
                }
            }
        }

        return $entries;
    }

    public static function get_single_context($post = null) {
        static $single_context_cache = [];

        $post = $post instanceof WP_Post ? $post : get_post($post ?: get_queried_object_id());

        if (!($post instanceof WP_Post)) {
            return [];
        }

        $post_id = (int) $post->ID;
        $is_public_request = !is_admin() || wp_doing_ajax() || !current_user_can('edit_post', $post_id);
        $transient_key = '';
        // A request may save a report and render its preview again before PHP
        // exits. Keying only by post ID served the former in-memory context in
        // that case, even though the post meta had already changed.
        $fingerprint = self::get_single_context_cache_fingerprint($post);
        $memory_cache_key = $post_id . '_' . $fingerprint . ($is_public_request ? '_public' : '_admin');

        if (isset($single_context_cache[$memory_cache_key])) {
            return $single_context_cache[$memory_cache_key];
        }

        if ($is_public_request) {
            $transient_key = self::get_single_context_transient_key($post, $fingerprint);

            if ('' !== $transient_key) {
                $cached_context = get_transient($transient_key);

                if (is_array($cached_context) && !empty($cached_context)) {
                    $single_context_cache[$memory_cache_key] = $cached_context;
                    return $single_context_cache[$memory_cache_key];
                }
            }
        }

        $street = trim((string) get_post_meta($post_id, '_feu_einsatz_strasse', true));
        $display_street = self::strip_house_number_from_street($street);
        $postcode = trim((string) get_post_meta($post_id, '_feu_einsatz_plz', true));
        $city = trim((string) get_post_meta($post_id, '_feu_einsatz_stadt', true));
        $district = trim((string) get_post_meta($post_id, '_feu_einsatz_stadtteil', true));
        $event_date = trim((string) get_post_meta($post_id, '_feu_einsatz_datum', true));
        $event_time = trim((string) get_post_meta($post_id, '_feu_einsatz_uhrzeit', true));
        $latitude = get_post_meta($post_id, '_feu_einsatz_latitude', true);
        $longitude = get_post_meta($post_id, '_feu_einsatz_longitude', true);
        $participant_ids = self::normalize_related_ids(get_post_meta($post_id, '_feu_einsatz_teilnehmer', true));
        $organization_ids = self::normalize_related_ids(get_post_meta($post_id, '_feu_einsatz_organisationen', true));
        $gallery_ids = self::normalize_related_ids(get_post_meta($post_id, '_feu_einsatz_gallery', true));
        if ($is_public_request) {
            $gallery_ids = array_values(array_filter($gallery_ids, static function ($attachment_id) use ($post_id) {
                return !self::is_generated_map_attachment($attachment_id, $post_id);
            }));
        }
        $post_street_cache = FEU_Einsatz_Street_Cache::get_post_cache($post_id);
        $street_geometry = $post_street_cache ? $post_street_cache['geometry'] : [];
        $street_center = $post_street_cache ? $post_street_cache['center'] : [];

        if ('' !== $street) {
            $street_data = FEU_Einsatz_Street_Cache::get($street, $postcode, $city);

            if (
                $street_data
                && (
                    empty($street_geometry)
                    || self::is_geometry_payload_richer($street_data, ['geometry' => $street_geometry, 'center' => $street_center])
                )
            ) {
                FEU_Einsatz_Street_Cache::set_post_cache($post_id, $street_data);
                $street_geometry = $street_data['geometry'];
                $street_center = $street_data['center'];
            }
        }

        // Public requests must never wait for remote geocoding. Schedule a
        // repair and render the saved preview while the cron job catches up.
        $geometry_source = (string) get_post_meta($post_id, self::FOCUSED_GEOMETRY_SOURCE_META, true);
        $has_complete_geometry_source = in_array(
            $geometry_source,
            [self::FOCUSED_GEOMETRY_SOURCE, self::NOMINATIM_GEOMETRY_SOURCE],
            true
        );
        $needs_focused_geometry = !$has_complete_geometry_source
            && (empty($street_geometry) || self::should_attempt_editor_geometry_refresh([
                'geometry' => $street_geometry,
                'center' => $street_center,
            ]));
        $needs_precise_incident_anchor = self::report_needs_precise_incident_anchor($post_id, $street, $postcode, $city);

        if (
            $is_public_request
            && '' !== $street
            && (
                empty($street_geometry)
                || !is_numeric($latitude)
                || !is_numeric($longitude)
                || $needs_focused_geometry
                || $needs_precise_incident_anchor
            )
        ) {
            $prime_lock_key = self::get_single_geometry_prime_lock_key($post_id);

            if (false === get_transient($prime_lock_key)) {
                set_transient(
                    $prime_lock_key,
                    1,
                    defined('MINUTE_IN_SECONDS') ? MINUTE_IN_SECONDS * 10 : 600
                );

                if (!wp_next_scheduled('feu_einsatz_prime_public_map', [$post_id])) {
                    $scheduled = wp_schedule_single_event(time() + 5, 'feu_einsatz_prime_public_map', [$post_id], true);
                    if (is_wp_error($scheduled) || !$scheduled) {
                        delete_transient($prime_lock_key);
                    }
                }
            }
        }

        $anchor_unverified = self::report_has_unverified_map_anchor($post_id);
        if ($anchor_unverified) {
            // A cached street midpoint is not an incident location. Clear it
            // from the response even if the address lookup failed or is still
            // behind a retry lock from an earlier public request.
            $latitude = null;
            $longitude = null;
        }

        if (
            is_admin()
            && '' !== $street
            && empty($street_geometry)
            && is_numeric($latitude)
            && is_numeric($longitude)
            && current_user_can('edit_post', $post_id)
        ) {
            $prime_lock_key = self::get_single_geometry_prime_lock_key($post_id);

            if (false === get_transient($prime_lock_key)) {
                set_transient(
                    $prime_lock_key,
                    1,
                    defined('MINUTE_IN_SECONDS') ? MINUTE_IN_SECONDS * 30 : 1800
                );

                $primed_geometry_payload = self::request_street_geometry_data($street, [
                    'lat' => (float) $latitude,
                    'lng' => (float) $longitude,
                ]);

                if ($primed_geometry_payload) {
                    FEU_Einsatz_Street_Cache::set($street, $postcode, $city, $primed_geometry_payload);
                    FEU_Einsatz_Street_Cache::set_post_cache($post_id, $primed_geometry_payload);
                    $street_geometry = $primed_geometry_payload['geometry'];
                    $street_center = $primed_geometry_payload['center'];
                }
            }
        }

        // Secondary streets are intentionally resolved by the background map
        // job and read from the shared cache here. A public page never starts
        // five additional remote lookups merely because a large incident was
        // configured with several street names.
        $extra_streets = self::get_report_map_extra_streets($post_id);
        $primary_street_key = strtolower(remove_accents(self::strip_house_number_from_street($street)));
        foreach ($extra_streets as $extra_street) {
            if (strtolower(remove_accents($extra_street)) === $primary_street_key) {
                continue;
            }

            $extra_payload = FEU_Einsatz_Street_Cache::get($extra_street, $postcode, $city);
            if (is_array($extra_payload) && !empty($extra_payload['geometry'])) {
                $street_geometry = array_merge($street_geometry, (array) $extra_payload['geometry']);
            }
        }

        if (
            is_admin()
            && '' !== $street
            && is_numeric($latitude)
            && is_numeric($longitude)
            && current_user_can('edit_post', $post_id)
        ) {
            $current_geometry_payload = [
                'geometry' => $street_geometry,
                'center' => $street_center,
            ];

            if (self::should_attempt_editor_geometry_refresh($current_geometry_payload)) {
                $refresh_lock_key = self::get_single_geometry_refresh_lock_key($post_id);

                if (false === get_transient($refresh_lock_key)) {
                    set_transient(
                        $refresh_lock_key,
                        1,
                        defined('DAY_IN_SECONDS') ? DAY_IN_SECONDS : 86400
                    );

                    $refreshed_geometry_payload = self::request_focused_street_geometry_data($street, [
                        'lat' => (float) $latitude,
                        'lng' => (float) $longitude,
                    ]);

                    if (
                        $refreshed_geometry_payload
                        && self::is_geometry_payload_richer($refreshed_geometry_payload, $current_geometry_payload)
                    ) {
                        FEU_Einsatz_Street_Cache::set($street, $postcode, $city, $refreshed_geometry_payload);
                        FEU_Einsatz_Street_Cache::set_post_cache($post_id, $refreshed_geometry_payload);
                        $street_geometry = $refreshed_geometry_payload['geometry'];
                        $street_center = $refreshed_geometry_payload['center'];
                    }
                }
            }
        }

        $participant_names = 1 === (int) get_option('feu_einsatz_public_participant_names', 1)
            ? self::get_participant_names($participant_ids)
            : [];
        $organization_details = self::get_organization_details($organization_ids);
        $deepest_category = self::get_deepest_category($post_id);
        $related_reports_display = self::normalize_related_reports_display(get_option('feu_einsatz_related_reports_display', 'cards'));
        $related_reports_limit = max(1, min(12, absint(get_option('feu_einsatz_related_reports_count', 6))));
        $related_reports = 'disabled' === $related_reports_display
            ? []
            : self::get_related_report_entries($post_id, $related_reports_limit);
        $default_card_variant = self::normalize_report_card_variant(get_option('feu_einsatz_default_card_variant', 'modern'));
        $single_info_fields = self::normalize_single_info_fields(
            get_option('feu_einsatz_single_info_fields', self::get_default_single_info_fields())
        );
        $single_organizations_display = self::normalize_single_organizations_display(get_option('feu_einsatz_single_organizations_display', 'chips'));
        $single_map_display_mode = self::normalize_single_map_display_mode(get_option('feu_einsatz_single_map_display_mode', 'live'));
        $single_map_privacy_mode = self::normalize_single_map_privacy_mode(get_option('feu_einsatz_single_map_privacy_mode', 'always'));
        $single_live_map_show_station = 1 === (int) get_option('feu_einsatz_single_live_map_show_station', 0);
        $single_desaturate_organizations = 1 === (int) get_option('feu_einsatz_single_desaturate_organizations', 0);
        $breadcrumb_items = self::build_single_breadcrumb_items($post, $deepest_category);
        $map_height = absint(get_option('feu_einsatz_map_height', 500));
        $photo_watermark_enabled = 1 === (int) get_option('feu_einsatz_photo_watermark_enabled', 1);
        $photo_watermark_text = trim((string) get_option('feu_einsatz_photo_watermark_text', get_bloginfo('name')));
        $can_generate_runtime_assets = current_user_can('edit_post', $post_id);
        $map_fallback_image_url = self::get_generated_map_preview_public_url($post_id);
        if ($anchor_unverified) {
            $map_fallback_image_url = '';
        }
        $station_feature = $single_live_map_show_station
            ? self::get_station_feature_from_settings(!$is_public_request)
            : false;
        if ($is_public_request && $single_live_map_show_station && !$station_feature) {
            $station_lock_key = 'feu_einsatz_public_station_prime_v1';
            if (false === get_transient($station_lock_key)) {
                set_transient($station_lock_key, 1, 10 * MINUTE_IN_SECONDS);
                if (!wp_next_scheduled('feu_einsatz_prime_public_station')) {
                    $scheduled = wp_schedule_single_event(time() + 5, 'feu_einsatz_prime_public_station', [], true);
                    if (is_wp_error($scheduled) || !$scheduled) {
                        delete_transient($station_lock_key);
                    }
                }
            }
        }
        $single_live_map_station_feature = $single_live_map_show_station && is_array($station_feature)
            ? $station_feature
            : false;
        $map_fallback_alt = sprintf(
            __('Kartenvorschau zu %s', 'feuer-einsatzberichte'),
            get_the_title($post_id)
        );
        $single_map_fallback_image = self::get_single_map_fallback_image_data($post_id, $gallery_ids, 'large');

        $fallback_center = [];
        if (is_array($street_center) && isset($street_center[0], $street_center[1])) {
            $fallback_center = [floatval($street_center[0]), floatval($street_center[1])];
        } elseif (is_numeric($latitude) && is_numeric($longitude)) {
            $fallback_center = [floatval($latitude), floatval($longitude)];
        }

        $report_highlight_settings = self::get_report_street_highlight_settings($post_id);
        $highlight = self::apply_street_highlight_mode($street_geometry, $latitude, $longitude, $report_highlight_settings);
        $street_geometry = $highlight['geometry'];
        $area_points = self::get_report_map_area_points($post_id);
        $map_address = trim(implode(', ', array_filter([
            $display_street,
            trim($postcode . ' ' . $city),
        ])));
        $public_precision = self::get_report_map_public_precision($post_id);
        $public_highlight = $is_public_request ? self::get_public_map_highlight($post_id, $street_geometry, $latitude, $longitude, $report_highlight_settings) : false;
        $public_map_hidden = false;

        if ($is_public_request && !$public_highlight) {
            $public_map_hidden = true;
            $street_geometry = [];
            $area_points = [];
            $fallback_center = [];
            $map_address = '';
            // The template returns before it emits its JSON config, but keep
            // the context itself safe as well for filters and custom themes.
            $latitude = null;
            $longitude = null;
        } elseif ($is_public_request) {
            $latitude = $public_highlight['latitude'];
            $longitude = $public_highlight['longitude'];
            $street_geometry = $public_highlight['geometry'];
            $area_points = [];
            $highlight = $public_highlight;
            $fallback_center = [(float) $latitude, (float) $longitude];
            $map_address = 'radius' === $highlight['mode'] ? __('Ungefährer Einsatzbereich', 'feuer-einsatzberichte') : $display_street;
        }
        $local_map_preview_markup = '';
        $radius_has_public_preview = 'radius' === ($highlight['mode'] ?? '')
            && is_numeric($latitude)
            && is_numeric($longitude);

        if (is_admin() || $radius_has_public_preview || ($is_public_request && '' === $map_fallback_image_url)) {
            // A saved image is preferred on public reports. Historic reports
            // without one receive a local SVG so their first view never waits
            // for external map tiles.
            $local_map_preview_markup = self::build_local_map_preview_markup([
                'latitude' => $latitude,
                'longitude' => $longitude,
                'center' => $fallback_center,
                'geometry' => $street_geometry,
                'area_geometry' => $area_points,
                'address' => $map_address,
                'show_marker' => !$is_public_request,
                'height' => $map_height,
                'station' => $single_live_map_station_feature,
                'show_station' => (bool) $single_live_map_station_feature,
                'highlight_mode' => $highlight['mode'],
                'highlight_radius_meters' => $highlight['radius_meters'],
            ]);
        }
        $map_canvas_id = 'feu-einsatz-einsatz-map-' . $post_id;
        $map_config = [
            'title' => get_the_title($post_id),
            'incident_label' => self::get_incident_location_label(),
            'street' => $is_public_request ? '' : $display_street,
            'plz' => $is_public_request ? '' : $postcode,
            'city' => $is_public_request ? '' : $city,
            'address' => $map_address,
            'latitude' => is_numeric($latitude) ? (float) $latitude : null,
            'longitude' => is_numeric($longitude) ? (float) $longitude : null,
            'center' => $fallback_center,
            'geometry' => is_array($street_geometry) ? $street_geometry : [],
            'area_geometry' => $area_points,
            'highlight_mode' => $highlight['mode'],
            'highlight_radius_meters' => $highlight['radius_meters'],
            'public_precision' => $public_precision,
            'show_marker' => !$is_public_request,
            'zoom' => absint(get_option('feu_einsatz_map_zoom', 16)),
            'station' => is_array($single_live_map_station_feature) ? [
                'label' => isset($single_live_map_station_feature['label']) ? (string) $single_live_map_station_feature['label'] : '',
                'address' => isset($single_live_map_station_feature['address']) ? (string) $single_live_map_station_feature['address'] : '',
                'latitude' => isset($single_live_map_station_feature['latitude']) ? (float) $single_live_map_station_feature['latitude'] : null,
                'longitude' => isset($single_live_map_station_feature['longitude']) ? (float) $single_live_map_station_feature['longitude'] : null,
                'logo_url' => isset($single_live_map_station_feature['logo_url']) ? (string) $single_live_map_station_feature['logo_url'] : '',
                'logo_size' => isset($single_live_map_station_feature['logo_size']) ? (int) $single_live_map_station_feature['logo_size'] : 40,
            ] : null,
            'stroke_width' => max(3, min(18, absint(get_option('feu_einsatz_map_preview_stroke_width', 8)))),
            'highlight_color' => sanitize_hex_color((string) get_option('feu_einsatz_map_preview_highlight_color', '#d92d20')) ?: '#d92d20',
            'label_style' => in_array(get_option('feu_einsatz_map_label_style', 'bubble'), ['bubble', 'badge', 'plain'], true)
                ? get_option('feu_einsatz_map_label_style', 'bubble')
                : 'bubble',
            'label_text_color' => sanitize_hex_color((string) get_option('feu_einsatz_map_label_text_color', '#ffffff')) ?: '#ffffff',
        ];
        $gallery_items = self::build_gallery_items($gallery_ids, $can_generate_runtime_assets);
        $pending_gallery_count = $photo_watermark_enabled && class_exists('FEU_Einsatz_Image_Protection')
            && FEU_Einsatz_Image_Protection::is_image_watermark_enabled()
            ? max(0, count($gallery_ids) - count($gallery_items))
            : 0;
        if ($is_public_request && $pending_gallery_count > 0) {
            FEU_Einsatz_Image_Protection::prime_attachment_cache($gallery_ids);
        }
        $comments_enabled = self::is_comments_enabled($post_id);
        $comment_count = $comments_enabled ? (int) get_comments_number($post_id) : 0;
        $report_comments = [];

        if ($comments_enabled && $comment_count > 0) {
            $report_comments = get_comments([
                'post_id' => $post_id,
                'status' => 'approve',
                'type' => 'comment',
                'hierarchical' => 'threaded',
                'orderby' => 'comment_date_gmt',
                'order' => 'ASC',
                'update_comment_meta_cache' => false,
                'update_comment_post_cache' => false,
            ]);
            $comment_count = count($report_comments);
        }
        $formatted_event_date = '';

        if ('' !== $event_date) {
            $event_timestamp = strtotime($event_date);

            if (false !== $event_timestamp) {
                $formatted_event_date = date_i18n('d.m.Y', $event_timestamp);
            }
        }

        $single_context_cache[$memory_cache_key] = [
            'post' => $post,
            'breadcrumbs' => $breadcrumb_items,
            'display' => [
                'single_info_fields' => $single_info_fields,
                'single_organizations_display' => $single_organizations_display,
                'single_map_display_mode' => $single_map_display_mode,
                'single_map_privacy_mode' => $single_map_privacy_mode,
                'map_public_precision' => $public_precision,
                'single_desaturate_organizations' => $single_desaturate_organizations,
                'overview_show_stats' => 1 === (int) get_option('feu_einsatz_overview_show_stats', 1),
                'overview_show_year_filter' => 1 === (int) get_option('feu_einsatz_overview_show_year_filter', 1),
                'overview_map_mode' => self::normalize_overview_map_mode(get_option('feu_einsatz_overview_map_mode', 'all')),
            ],
            'report' => [
                'id' => $post_id,
                'title' => get_the_title($post_id),
                'street' => $display_street,
                'postcode' => $postcode,
                'city' => $city,
                'district' => $district,
                'date_raw' => $event_date,
                'date_display' => $formatted_event_date,
                'time' => $event_time,
                'category' => $deepest_category instanceof WP_Term ? [
                    'id' => (int) $deepest_category->term_id,
                    'name' => (string) $deepest_category->name,
                    'url' => FEU_Einsatz_Report_Taxonomy::get_report_term_url($deepest_category),
                ] : null,
                'categories' => array_map(static function (WP_Term $term) {
                    return [
                        'id' => (int) $term->term_id,
                        'name' => (string) $term->name,
                        'url' => FEU_Einsatz_Report_Taxonomy::get_report_term_url($term),
                    ];
                }, FEU_Einsatz_Report_Taxonomy::get_report_terms($post_id)),
                'organizations' => $organization_details,
                'participant_names' => $participant_names,
                'participant_count' => count($participant_ids),
                'content' => (string) $post->post_content,
                'location' => self::build_location_label($display_street, $postcode, $city, $district),
            ],
            'map' => [
                'height' => $map_height,
                'canvas_id' => $map_canvas_id,
                'config' => $map_config,
                'has_live_data' => !empty($map_config['geometry'])
                    || !empty($map_config['area_geometry'])
                    || (is_numeric($map_config['latitude']) && is_numeric($map_config['longitude']))
                    || (is_array($map_config['center']) && isset($map_config['center'][0], $map_config['center'][1]))
                    || (!empty($map_config['station']) && is_numeric($map_config['station']['latitude'] ?? null) && is_numeric($map_config['station']['longitude'] ?? null)),
                'preview_markup' => $local_map_preview_markup,
                'fallback_image_url' => $map_fallback_image_url,
                'fallback_alt' => $map_fallback_alt,
                'post_image_url' => $single_map_fallback_image['url'],
                'post_image_attachment_id' => (int) $single_map_fallback_image['attachment_id'],
                'post_image_alt' => $single_map_fallback_image['alt'],
                'latitude' => is_numeric($latitude) ? (float) $latitude : null,
                'longitude' => is_numeric($longitude) ? (float) $longitude : null,
                'publicly_hidden' => $public_map_hidden,
                'anchor_unverified' => $anchor_unverified,
            ],
            'gallery' => [
                'items' => $gallery_items,
                'pending_count' => $pending_gallery_count,
                'watermark_enabled' => $photo_watermark_enabled,
                'watermark_text' => $photo_watermark_text,
            ],
            'related' => [
                'display' => $related_reports_display,
                'items' => $related_reports,
                'card_variant' => $default_card_variant,
            ],
            'comments' => [
                'enabled' => $comments_enabled,
                'items' => $report_comments,
                'count' => $comment_count,
                'title' => sprintf(
                    _n('%d Kommentar', '%d Kommentare', $comment_count, 'feuer-einsatzberichte'),
                    $comment_count
                ),
            ],
        ];

        if ($is_public_request && '' !== $transient_key && 0 === $pending_gallery_count) {
            set_transient(
                $transient_key,
                $single_context_cache[$memory_cache_key],
                defined('HOUR_IN_SECONDS') ? HOUR_IN_SECONDS : 3600
            );
        }

        return $single_context_cache[$memory_cache_key];
    }

    public static function get_report_number_data($post_id) {
        static $number_cache = [];

        $post_id = absint($post_id);

        if ($post_id < 1) {
            return [
                'number' => 0,
                'year' => 0,
            ];
        }

        $number_cache_key = $post_id . ':' . self::get_overview_cache_revision();
        if (isset($number_cache[$number_cache_key])) {
            return $number_cache[$number_cache_key];
        }

        $root_category = self::find_root_category();
        $root_category_id = $root_category instanceof WP_Term ? (int) $root_category->term_id : 0;
        $year = (int) self::get_overview_report_year($post_id);

        if ($root_category_id < 1 || $year < 1) {
            $number_cache[$number_cache_key] = [
                'number' => 0,
                'year' => $year,
            ];

            return $number_cache[$number_cache_key];
        }

        $all_category_ids = self::get_overview_category_ids($root_category_id);
        $index_data = self::get_cached_overview_index_data($all_category_ids, $root_category_id);
        $post_number_map = isset($index_data['post_number_map']) && is_array($index_data['post_number_map'])
            ? $index_data['post_number_map']
            : [];

        if (!empty($post_number_map[$post_id]) && is_array($post_number_map[$post_id])) {
            $number_cache[$number_cache_key] = [
                'number' => isset($post_number_map[$post_id]['number']) ? (int) $post_number_map[$post_id]['number'] : 0,
                'year' => isset($post_number_map[$post_id]['year']) ? (int) $post_number_map[$post_id]['year'] : $year,
            ];

            return $number_cache[$number_cache_key];
        }

        $number_cache[$number_cache_key] = [
            'number' => 0,
            'year' => $year,
        ];

        return $number_cache[$number_cache_key];
    }

    private static function get_overview_report_year($post_id) {
        $event_date = trim((string) get_post_meta($post_id, '_feu_einsatz_datum', true));

        if ('' !== $event_date) {
            $normalized_event_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $event_date)
                ? $event_date
                : '';

            if ('' === $normalized_event_date) {
                $event_timestamp = strtotime($event_date);

                if (false !== $event_timestamp) {
                    return date('Y', $event_timestamp);
                }
            } else {
                return substr($normalized_event_date, 0, 4);
            }
        }

        return mysql2date('Y', get_post_field('post_date', $post_id, 'raw'), false);
    }

    private static function get_overview_report_timestamp($post_id) {
        $event_date = trim((string) get_post_meta($post_id, '_feu_einsatz_datum', true));
        $event_time = trim((string) get_post_meta($post_id, '_feu_einsatz_uhrzeit', true));

        if ('' !== $event_date) {
            $timestamp = strtotime(trim($event_date . ' ' . ('' !== $event_time ? $event_time : '00:00')));

            if (false !== $timestamp) {
                return (int) $timestamp;
            }
        }

        $post_date = get_post_field('post_date', $post_id, 'raw');
        $post_timestamp = $post_date ? strtotime((string) $post_date) : false;

        return false !== $post_timestamp ? (int) $post_timestamp : 0;
    }

    public static function is_comments_enabled($post_id) {
        $post_id = absint($post_id);

        if (!$post_id) {
            return false;
        }

        $stored_value = get_post_meta($post_id, '_feu_einsatz_comments_enabled', true);

        if ('' !== $stored_value) {
            return '1' === (string) $stored_value;
        }

        return 1 === (int) get_option('feu_einsatz_default_comments_enabled', 0);
    }

    public static function get_organization_details($organization_ids) {
        global $wpdb;

        $organization_ids = array_values(array_unique(array_filter(array_map('absint', (array) $organization_ids))));

        if (empty($organization_ids)) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($organization_ids), '%d'));
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, name, color, post_link FROM {$wpdb->prefix}feu_einsatz_organisationen WHERE id IN ({$placeholders})",
                $organization_ids
            )
        );

        if (!is_array($results)) {
            return [];
        }

        $indexed = [];

        foreach ($results as $result) {
            $indexed[(int) $result->id] = [
                'id' => (int) $result->id,
                'name' => (string) $result->name,
                'color' => sanitize_hex_color($result->color) ?: '#0a4b78',
                'post_link' => esc_url_raw(isset($result->post_link) ? (string) $result->post_link : ''),
            ];
        }

        $ordered = [];

        foreach ($organization_ids as $organization_id) {
            if (isset($indexed[$organization_id])) {
                $ordered[] = $indexed[$organization_id];
            }
        }

        return $ordered;
    }

    private static function build_overview_context_base($root_category, $selected_year, $paged, $posts_per_page) {
        return [
            'root_category' => $root_category,
            'selected_year' => $selected_year,
            'paged' => $paged,
            'posts_per_page' => $posts_per_page,
            'all_years' => [],
            'year_counts' => [],
            'scoped_category_stats' => [],
            'scoped_total_posts' => 0,
            'posts' => [],
            'max_num_pages' => 1,
            'warning' => '',
            'display' => [
                'overview_show_stats' => 1 === (int) get_option('feu_einsatz_overview_show_stats', 1),
                'overview_show_year_filter' => 1 === (int) get_option('feu_einsatz_overview_show_year_filter', 1),
                'overview_map_mode' => self::normalize_overview_map_mode(get_option('feu_einsatz_overview_map_mode', 'all')),
            ],
        ];
    }

    private static function get_overview_category_ids($root_category_id) {
        $category_ids = get_term_children((int) $root_category_id, 'category');
        $category_ids = is_wp_error($category_ids) ? [] : (array) $category_ids;
        $category_ids[] = (int) $root_category_id;

        return array_values(array_unique(array_map('intval', $category_ids)));
    }

    private static function query_overview_post_ids($category_ids) {
        $normalized_category_ids = array_values(array_unique(array_map('intval', (array) $category_ids)));
        sort($normalized_category_ids, SORT_NUMERIC);

        $index_query_args = [
            'post_type' => FEU_Einsatz_Report_Post_Type::readable_post_types(),
            'post_status' => 'publish',
            'meta_query' => [
                [
                    'key' => FEU_Einsatz_Report_Post_Type::MARKER_META,
                    'value' => '1',
                    'compare' => '=',
                ],
            ],
            'orderby' => 'date',
            'order' => 'DESC',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'no_found_rows' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => true,
        ];
        if (!FEU_Einsatz_Report_Taxonomy::enabled()) {
            $index_query_args['tax_query'] = [[
                'taxonomy' => 'category',
                'field' => 'term_id',
                'terms' => $normalized_category_ids,
                'include_children' => true,
            ]];
        }
        $post_ids = array_values(array_map('intval', (array) get_posts($index_query_args)));

        if (empty($post_ids)) {
            return [];
        }

        update_meta_cache('post', $post_ids);
        update_object_term_cache($post_ids, FEU_Einsatz_Report_Post_Type::readable_post_types());

        $post_timestamps = [];

        foreach ($post_ids as $post_id) {
            $post_timestamps[$post_id] = self::get_overview_report_timestamp($post_id);
        }

        usort($post_ids, static function($left, $right) use ($post_timestamps) {
            $left_timestamp = isset($post_timestamps[$left]) ? (int) $post_timestamps[$left] : 0;
            $right_timestamp = isset($post_timestamps[$right]) ? (int) $post_timestamps[$right] : 0;

            if ($left_timestamp === $right_timestamp) {
                return (int) $right <=> (int) $left;
            }

            return $right_timestamp <=> $left_timestamp;
        });

        return $post_ids;
    }

    private static function build_overview_index_data($overview_post_ids, $root_category_id) {
        $posts_by_year = [];
        $post_number_map = [];
        $deepest_category_map = [];
        $year_counts = [];
        $scoped_category_stats = [];
        $category_stats_by_year = [];
        $scoped_total_posts = 0;

        foreach ((array) $overview_post_ids as $overview_post_id) {
            $overview_post_id = (int) $overview_post_id;
            $post_year = self::get_overview_report_year($overview_post_id);

            if (!$post_year) {
                continue;
            }

            if (!isset($year_counts[$post_year])) {
                $year_counts[$post_year] = 0;
                $posts_by_year[$post_year] = [];
            }

            $year_counts[$post_year]++;
            $posts_by_year[$post_year][] = $overview_post_id;

            $deepest_category = self::get_deepest_category($overview_post_id, $root_category_id);

            if ($deepest_category) {
                $deepest_category_map[$overview_post_id] = [
                    'id' => (int) $deepest_category->term_id,
                    'name' => (string) $deepest_category->name,
                ];

                if (!isset($scoped_category_stats[$deepest_category->term_id])) {
                    $scoped_category_stats[$deepest_category->term_id] = [
                        'name' => (string) $deepest_category->name,
                        'count' => 0,
                    ];
                }
                $scoped_category_stats[$deepest_category->term_id]['count']++;
                if (!isset($category_stats_by_year[$post_year][$deepest_category->term_id])) {
                    $category_stats_by_year[$post_year][$deepest_category->term_id] = [
                        'name' => (string) $deepest_category->name,
                        'count' => 0,
                    ];
                }
                $category_stats_by_year[$post_year][$deepest_category->term_id]['count']++;
            } else {
                $deepest_category_map[$overview_post_id] = null;
            }

            $scoped_total_posts++;
        }

        foreach ($posts_by_year as $year => $post_ids_for_year) {
            $total_posts_for_year = count($post_ids_for_year);

            foreach ($post_ids_for_year as $index => $post_id_for_year) {
                $post_number_map[$post_id_for_year] = [
                    'number' => $total_posts_for_year - $index,
                    'year' => (int) $year,
                ];
            }
        }

        $all_years = array_keys($year_counts);
        rsort($all_years, SORT_NUMERIC);

        uasort($scoped_category_stats, static function($left, $right) {
            if ((int) $left['count'] === (int) $right['count']) {
                return strcmp($left['name'], $right['name']);
            }

            return (int) $right['count'] <=> (int) $left['count'];
        });
        foreach ($category_stats_by_year as &$year_categories) {
            uasort($year_categories, static function($left, $right) {
                return (int) $left['count'] === (int) $right['count']
                    ? strcmp($left['name'], $right['name'])
                    : (int) $right['count'] <=> (int) $left['count'];
            });
        }
        unset($year_categories);

        return [
            'post_ids' => array_values(array_map('intval', $overview_post_ids)),
            'posts_by_year' => $posts_by_year,
            'post_number_map' => $post_number_map,
            'deepest_category_map' => $deepest_category_map,
            'year_counts' => $year_counts,
            'all_years' => $all_years,
            'scoped_category_stats' => $scoped_category_stats,
            'category_stats_by_year' => $category_stats_by_year,
            'scoped_total_posts' => $scoped_total_posts,
        ];
    }

    private static function get_cached_overview_index_data($category_ids, $root_category_id) {
        $normalized_category_ids = array_values(array_unique(array_map('intval', (array) $category_ids)));
        sort($normalized_category_ids, SORT_NUMERIC);
        $cache_key = 'feu_overview_data_' . md5(get_current_blog_id() . '|2|' . self::get_overview_cache_revision()
            . '|' . (FEU_Einsatz_Report_Taxonomy::enabled() ? 'keywords' : 'legacy')
            . '|' . (int) $root_category_id . '|' . wp_json_encode($normalized_category_ids));
        $cached = get_transient($cache_key);
        if (is_array($cached) && isset($cached['post_ids'], $cached['post_number_map'], $cached['year_counts'])) {
            return $cached;
        }

        $post_ids = self::query_overview_post_ids($normalized_category_ids);
        $index_data = self::build_overview_index_data($post_ids, $root_category_id);
        set_transient($cache_key, $index_data, 10 * MINUTE_IN_SECONDS);

        return $index_data;
    }

    private static function get_overview_paged_posts($scoped_post_ids, $paged, $posts_per_page) {
        $scoped_post_ids = array_values(array_map('intval', (array) $scoped_post_ids));
        // Six rows below the featured report; eight rows on subsequent pages
        // by default. Preserve explicitly smaller shortcode page sizes.
        $first_page_size = min(6, $posts_per_page) + 1;
        $max_num_pages = 1 + (int) ceil(max(0, count($scoped_post_ids) - $first_page_size) / $posts_per_page);
        $paged = min(max(1, (int) $paged), $max_num_pages);
        $page_offset = 1 === $paged ? 0 : $first_page_size + ($paged - 2) * $posts_per_page;
        $page_post_ids = array_slice($scoped_post_ids, $page_offset, 1 === $paged ? $first_page_size : $posts_per_page);
        $page_posts = [];

        if (!empty($page_post_ids)) {
            $page_posts = get_posts([
                'post_type' => FEU_Einsatz_Report_Post_Type::readable_post_types(),
                'post_status' => 'publish',
                'post__in' => $page_post_ids,
                'orderby' => 'post__in',
                'posts_per_page' => count($page_post_ids),
                'no_found_rows' => true,
            ]);

            if (!empty($page_post_ids)) {
                update_meta_cache('post', $page_post_ids);
            }
        }

        return [
            'paged' => $paged,
            'max_num_pages' => $max_num_pages,
            'page_posts' => is_array($page_posts) ? $page_posts : [],
        ];
    }

    private static function build_overview_page_entries($page_posts, $deepest_category_map, $post_number_map) {
        $entries = [];

        foreach ((array) $page_posts as $page_post) {
            if (!($page_post instanceof WP_Post)) {
                continue;
            }

            $current_post_id = (int) $page_post->ID;
            $deepest_category = isset($deepest_category_map[$current_post_id]) ? $deepest_category_map[$current_post_id] : null;
            $post_number_data = isset($post_number_map[$current_post_id]) ? $post_number_map[$current_post_id] : [
                'number' => 0,
                'year' => (int) self::get_overview_report_year($current_post_id),
            ];
            $report_entry = self::build_overview_report_entry($page_post, $deepest_category, $post_number_data);

            if (is_array($report_entry)) {
                $entries[] = $report_entry;
            }
        }

        return $entries;
    }

    public static function get_overview_context($args = []) {
        static $context_cache = [];

        $args = wp_parse_args($args, [
            'selected_year' => '',
            'paged' => 1,
            'posts_per_page' => 8,
        ]);

        $selected_year = self::sanitize_overview_year($args['selected_year']);
        $paged = max(1, (int) $args['paged']);
        $posts_per_page = max(1, (int) $args['posts_per_page']);
        $cache_key = implode(':', [self::get_overview_cache_revision(), $selected_year, $paged, $posts_per_page]);

        if (isset($context_cache[$cache_key])) {
            return $context_cache[$cache_key];
        }

        $root_category = self::find_root_category();
        $context = self::build_overview_context_base($root_category, $selected_year, $paged, $posts_per_page);

        if (!$root_category) {
            $context['warning'] = __('Kategorie „Einsätze“ wurde nicht gefunden.', 'feuer-einsatzberichte');

            $context_cache[$cache_key] = $context;

            return $context_cache[$cache_key];
        }

        $root_category_id = (int) $root_category->term_id;
        $all_category_ids = self::get_overview_category_ids($root_category_id);
        $index_data = self::get_cached_overview_index_data($all_category_ids, $root_category_id);
        $overview_post_ids = $index_data['post_ids'];
        $scoped_post_ids = $selected_year
            ? (isset($index_data['posts_by_year'][$selected_year]) ? $index_data['posts_by_year'][$selected_year] : [])
            : array_values(array_map('intval', $overview_post_ids));
        $page_data = self::get_overview_paged_posts($scoped_post_ids, $paged, $posts_per_page);

        $context['all_years'] = $index_data['all_years'];
        $context['year_counts'] = $index_data['year_counts'];
        $context['scoped_category_stats'] = $selected_year
            ? ($index_data['category_stats_by_year'][$selected_year] ?? [])
            : $index_data['scoped_category_stats'];
        $context['scoped_total_posts'] = $selected_year
            ? (int) ($index_data['year_counts'][$selected_year] ?? 0)
            : $index_data['scoped_total_posts'];
        $context['posts'] = self::build_overview_page_entries(
            $page_data['page_posts'],
            $index_data['deepest_category_map'],
            $index_data['post_number_map']
        );
        $context['paged'] = $page_data['paged'];
        $context['max_num_pages'] = $page_data['max_num_pages'];

        $context_cache[$cache_key] = $context;

        return $context_cache[$cache_key];
    }
}
