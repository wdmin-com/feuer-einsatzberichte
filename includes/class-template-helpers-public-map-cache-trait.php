<?php
if (!defined('ABSPATH')) {
    exit;
}

/** Groups public map cache trait methods for the template helper facade. */
trait FEU_Einsatz_Template_Helpers_Public_Map_Cache_Trait {
    public static function strip_house_number_from_street($street) {
        $street = trim((string) preg_replace('/\s+/', ' ', (string) $street));

        if ('' === $street) {
            return '';
        }

        $street = trim((string) preg_replace('/\s*,.*$/u', '', $street));
        $street_without_number = trim((string) preg_replace('/\s+\d+[[:alpha:]]?(?:\s*[-\/]\s*\d+[[:alpha:]]?)?.*$/u', '', $street));

        if ('' !== $street_without_number) {
            return trim((string) preg_replace('/\s+/', ' ', $street_without_number));
        }

        return $street;
    }

    /**
     * A future-ready, human-readable location line for SEO or introduction text.
     * It deliberately returns an empty district for historic reports that have none.
     */
    public static function get_report_location_seo_text($post_id) {
        $post_id = absint($post_id);
        $city = trim((string) get_post_meta($post_id, '_feu_einsatz_stadt', true));
        $district = trim((string) get_post_meta($post_id, '_feu_einsatz_stadtteil', true));
        $date = trim((string) get_post_meta($post_id, '_feu_einsatz_datum', true));

        if ('' === $city) {
            return '';
        }

        $location = $city . ('' !== $district ? ' ' . $district : '');
        if ('' === $date) {
            return $location;
        }

        $timestamp = strtotime($date);
        $formatted_date = false !== $timestamp ? date_i18n('d.m.Y', $timestamp) : $date;

        return sprintf(__('Feuerwehr-Alarmierung in %1$s am %2$s', 'feuer-einsatzberichte'), $location, $formatted_date);
    }

    private static function get_street_query_candidates($street) {
        $street = trim((string) preg_replace('/\s+/', ' ', (string) $street));

        if ('' === $street) {
            return [];
        }

        $candidates = [$street];
        $first_segment = trim((string) preg_replace('/\s*,.*$/u', '', $street));

        if ('' !== $first_segment) {
            $candidates[] = $first_segment;
        }

        foreach ($candidates as $candidate) {
            $without_number = trim((string) preg_replace('/\s+\d+[[:alpha:]]?(?:\s*[-\/]\s*\d+[[:alpha:]]?)?.*$/u', '', $candidate));

            if ('' !== $without_number) {
                $candidates[] = $without_number;
            }
        }

        $candidates = array_values(array_unique(array_filter(array_map(static function($candidate) {
            return trim((string) preg_replace('/\s+/', ' ', (string) $candidate));
        }, $candidates))));

        usort($candidates, static function($left, $right) {
            return strlen($left) <=> strlen($right);
        });

        return $candidates;
    }

    private static function build_full_address($street, $plz = '', $city = 'Hamburg', $house_number = '') {
        $street = self::strip_house_number_from_street($street);
        $house_number = trim((string) preg_replace('/\s+/', ' ', (string) $house_number));
        $plz = trim((string) $plz);
        $city = trim((string) $city);

        if ('' === $city) {
            $city = 'Hamburg';
        }

        $street_with_house_number = trim($street . ('' !== $house_number ? ' ' . $house_number : ''));
        $parts = array_filter([$street_with_house_number, $plz, $city], static function ($value) {
            return '' !== $value;
        });

        return implode(', ', $parts) . ', Deutschland';
    }

    public static function request_geocoded_address_data($street, $plz = '', $city = 'Hamburg', $house_number = '') {
        $address = self::build_full_address($street, $plz, $city, $house_number);

        if ('' === trim((string) $street)) {
            return false;
        }

        $cache_key = 'feu_einsatz_geocode_v2_' . md5(wp_json_encode([$street, $plz, $city, $house_number]));
        $cached = get_transient($cache_key);
        if (is_array($cached) && array_key_exists('value', $cached)) {
            return $cached['value'];
        }

        $query_sets = [[
            'q' => $address,
        ]];
        if ('' !== trim((string) $house_number)) {
            // Nominatim can rank a road ahead of its building for a free-text
            // query. A structured second attempt must not silently substitute
            // that road centre for the requested house.
            array_unshift($query_sets, [
                'street' => trim(self::strip_house_number_from_street($street) . ' ' . $house_number),
                'postalcode' => trim((string) $plz),
                'city' => trim((string) $city),
                'country' => 'Deutschland',
            ]);
        }

        $fallback = false;
        $had_valid_response = false;
        foreach ($query_sets as $query) {
            $request_url = add_query_arg(array_merge($query, [
                'format' => 'jsonv2',
                'limit' => 5,
                'addressdetails' => 1,
                'polygon_geojson' => 1,
                'countrycodes' => 'de',
            ]), self::NOMINATIM_SEARCH_URL);
            $response = wp_safe_remote_get($request_url, self::get_map_remote_request_args(10));
            $results = self::decode_map_json_response($response);
            $had_valid_response = $had_valid_response || is_array($results);
            $street_geojson_items = [];

            foreach ((array) $results as $road_result) {
                if (!is_array($road_result) || empty($road_result['geojson']) || !is_array($road_result['geojson'])) {
                    continue;
                }
                $osm_type = isset($road_result['osm_type']) ? sanitize_key((string) $road_result['osm_type']) : '';
                $geojson_type = isset($road_result['geojson']['type']) ? (string) $road_result['geojson']['type'] : '';
                if (in_array($osm_type, ['way', 'relation'], true) && in_array($geojson_type, ['LineString', 'MultiLineString'], true)) {
                    $street_geojson_items[] = $road_result['geojson'];
                }
            }

            foreach ((array) $results as $result) {
                if (!is_array($result) || !isset($result['lat'], $result['lon']) || !is_numeric($result['lat']) || !is_numeric($result['lon'])) {
                    continue;
                }

                $found_address = isset($result['address']) && is_array($result['address']) ? $result['address'] : [];
                $found_postcode = trim((string) ($found_address['postcode'] ?? ''));
                if ('' !== trim((string) $plz) && '' !== $found_postcode && trim((string) $plz) !== $found_postcode) {
                    continue;
                }
                $found_city = trim((string) ($found_address['city'] ?? $found_address['town'] ?? $found_address['village'] ?? $found_address['municipality'] ?? ''));
                if ('' === $found_postcode && '' !== trim((string) $city) && '' !== $found_city && strtolower(remove_accents($found_city)) !== strtolower(remove_accents(trim((string) $city)))) {
                    continue;
                }

                $found_street = trim((string) ($found_address['road'] ?? $found_address['pedestrian'] ?? $found_address['footway'] ?? $found_address['residential'] ?? ''));
                $wanted_street = self::strip_house_number_from_street($street);
                if ('' !== $found_street && strtolower(remove_accents($found_street)) !== strtolower(remove_accents($wanted_street))) {
                    continue;
                }
                if ('' === $found_street && false === stripos(remove_accents((string) ($result['display_name'] ?? '')), remove_accents($wanted_street))) {
                    continue;
                }

                $found_house = sanitize_text_field((string) ($found_address['house_number'] ?? ''));
                if ('' === trim((string) $house_number) && '' !== $found_house) {
                    continue;
                }
                $candidate = [
                    'lat' => round((float) $result['lat'], 6),
                    'lng' => round((float) $result['lon'], 6),
                    'display_name' => sanitize_text_field((string) ($result['display_name'] ?? '')),
                    'house_number' => $found_house,
                    'geojson' => isset($result['geojson']) && is_array($result['geojson']) ? $result['geojson'] : [],
                    'street_geojson_items' => $street_geojson_items,
                ];
                if ('' === trim((string) $house_number) || self::normalize_house_number_for_match($house_number) === self::normalize_house_number_for_match($found_house)) {
                    set_transient($cache_key, ['value' => $candidate], 6 * HOUR_IN_SECONDS);
                    return $candidate;
                }
                if (!$fallback && '' === $found_house) {
                    $fallback = $candidate;
                }
            }
        }

        if ($fallback || $had_valid_response) {
            set_transient($cache_key, ['value' => $fallback], $fallback ? HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS);
        }
        return $fallback;
    }

    private static function request_street_geometry_data($street, $coordinates) {
        if (
            '' === trim((string) $street)
            || !is_array($coordinates)
            || !isset($coordinates['lat'], $coordinates['lng'])
        ) {
            return false;
        }

        $latitude = (float) $coordinates['lat'];
        $longitude = (float) $coordinates['lng'];
        $street_candidates = self::get_street_query_candidates($street);

        if (empty($street_candidates)) {
            return false;
        }

        $query_specs = [];

        foreach ($street_candidates as $street_candidate) {
            $street_pattern = preg_quote($street_candidate, '/');

            if ('' === $street_pattern) {
                continue;
            }

            foreach ([900, 2200, 4200, 8000] as $radius) {
                $query_specs[] = [
                    'pattern' => '^' . $street_pattern . '$',
                    'radius' => $radius,
                ];
            }
        }

        $primary_candidate = reset($street_candidates);
        if (false !== $primary_candidate) {
            $street_pattern = preg_quote((string) $primary_candidate, '/');

            if ('' !== $street_pattern) {
                $query_specs[] = [
                    'pattern' => $street_pattern,
                    'radius' => 2200,
                ];
                $query_specs[] = [
                    'pattern' => $street_pattern,
                    'radius' => 4200,
                ];
            }
        }

        $best_geometry_payload = false;
        $best_geometry_score = -INF;

        foreach ($query_specs as $query_spec) {
            $query = self::build_street_geometry_overpass_query($query_spec['pattern'], $query_spec['radius'], false);

            if ('' === $query) {
                continue;
            }

            $query = str_replace(['{{LAT}}', '{{LNG}}'], [$latitude, $longitude], $query);
            $payload = self::request_overpass_payload($query, 16);

            if (empty($payload['elements']) || !is_array($payload['elements'])) {
                continue;
            }

            $geometry_payload = self::build_map_geometry_payload_from_overpass_elements($payload['elements'], $coordinates);

            if ($geometry_payload) {
                $geometry_score = self::get_geometry_payload_score($geometry_payload, $coordinates);

                if ($geometry_score > $best_geometry_score) {
                    $best_geometry_score = $geometry_score;
                    $best_geometry_payload = $geometry_payload;
                }
            }
        }

        if ($best_geometry_payload) {
            $exact_pattern = null;

            foreach ($query_specs as $query_spec) {
                if ('^' === substr((string) $query_spec['pattern'], 0, 1)) {
                    $exact_pattern = (string) $query_spec['pattern'];
                    break;
                }
            }

            if (null !== $exact_pattern) {
                $supplement_query = self::build_street_geometry_overpass_query($exact_pattern, 8000, true);

                if ('' !== $supplement_query) {
                    $supplement_query = str_replace(['{{LAT}}', '{{LNG}}'], [$latitude, $longitude], $supplement_query);
                    $payload = self::request_overpass_payload($supplement_query, 16);

                    if (!empty($payload['elements']) && is_array($payload['elements'])) {
                        $supplement_payload = self::build_map_geometry_payload_from_overpass_elements($payload['elements'], $coordinates);

                        if ($supplement_payload) {
                            $merged_payload = self::merge_geometry_payloads($best_geometry_payload, $supplement_payload);

                            if ($merged_payload) {
                                $best_geometry_payload = $merged_payload;
                            }
                        }
                    }
                }
            }
        }

        return $best_geometry_payload ?: false;
    }

    private static function request_focused_street_geometry_data($street, $coordinates) {
        $street = trim((string) $street);

        if (
            '' === $street
            || !is_array($coordinates)
            || !isset($coordinates['lat'], $coordinates['lng'])
            || !is_numeric($coordinates['lat'])
            || !is_numeric($coordinates['lng'])
        ) {
            return false;
        }

        $street_candidates = self::get_street_query_candidates($street);
        $primary_candidate = !empty($street_candidates)
            ? (string) reset($street_candidates)
            : $street;
        $street_pattern = preg_quote($primary_candidate, '/');

        if ('' === $street_pattern) {
            return false;
        }

        $query = self::build_street_geometry_overpass_query('^' . $street_pattern . '$', 8000, true);

        if ('' === $query) {
            return false;
        }

        $query = str_replace(
            ['{{LAT}}', '{{LNG}}'],
            [(float) $coordinates['lat'], (float) $coordinates['lng']],
            $query
        );

        $payload = self::request_overpass_payload($query, 12);

        if (empty($payload['elements']) || !is_array($payload['elements'])) {
            return false;
        }

        return self::build_map_geometry_payload_from_overpass_elements($payload['elements'], $coordinates);
    }

    public static function prime_public_map_data($post_id, $street, $plz = '', $city = 'Hamburg') {
        $post_id = absint($post_id);
        $street = trim((string) $street);
        $plz = trim((string) $plz);
        $city = trim((string) $city);

        if (!$post_id) {
            return false;
        }

        $location_mode = self::get_report_map_location_mode($post_id);
        $needs_verified_house = 'address' === $location_mode
            && in_array(self::get_report_street_highlight_settings($post_id)['mode'], ['length', 'radius'], true);

        if ('' === $street && 'coordinates' === $location_mode) {
            $coordinates = self::get_report_incident_coordinates($post_id, '', $plz, $city);

            return $coordinates ? [
                'coordinates' => $coordinates,
                'geometry' => [],
                'center' => [(float) $coordinates['lat'], (float) $coordinates['lng']],
            ] : false;
        }

        if ('' === $street) {
            return false;
        }

        $geometry_payload = FEU_Einsatz_Street_Cache::get_post_cache($post_id);

        if (!$geometry_payload) {
            $geometry_payload = FEU_Einsatz_Street_Cache::get($street, $plz, $city);

            if ($geometry_payload) {
                FEU_Einsatz_Street_Cache::set_post_cache($post_id, $geometry_payload);
            }
        }

        $requires_precise_incident_anchor = self::report_needs_precise_incident_anchor($post_id, $street, $plz, $city);
        $coordinates = self::get_report_incident_coordinates(
            $post_id,
            $street,
            $plz,
            $city,
            $requires_precise_incident_anchor
        );

        $geometry_source = (string) get_post_meta($post_id, self::FOCUSED_GEOMETRY_SOURCE_META, true);
        $has_current_geometry_source = in_array(
            $geometry_source,
            [self::FOCUSED_GEOMETRY_SOURCE, self::NOMINATIM_GEOMETRY_SOURCE],
            true
        );
        $geometry_needs_enrichment = !$geometry_payload
            || (!$has_current_geometry_source && self::should_attempt_editor_geometry_refresh($geometry_payload));
        $nominatim_enriched_geometry = false;

        if ('address' === $location_mode && (!$coordinates || $geometry_needs_enrichment)) {
            $house_number = trim((string) get_post_meta($post_id, '_feu_einsatz_hausnummer', true));
            $geocoded_data = self::request_geocoded_address_data($street, $plz, $city, $house_number);

            if ($geocoded_data) {
                $house_verified = '' !== $house_number
                    && self::normalize_house_number_for_match($house_number) === self::normalize_house_number_for_match($geocoded_data['house_number'] ?? '');
                if (!$coordinates && (!$needs_verified_house || $house_verified)) {
                    $coordinates = [
                        'lat' => (float) $geocoded_data['lat'],
                        'lng' => (float) $geocoded_data['lng'],
                    ];

                    update_post_meta($post_id, '_feu_einsatz_latitude', (string) $geocoded_data['lat']);
                    update_post_meta($post_id, '_feu_einsatz_longitude', (string) $geocoded_data['lng']);

                    if ('' === $house_number || $house_verified) {
                        self::mark_report_address_coordinates($post_id, $street, $house_number, $plz, $city);
                    }
                }

                if ((!$needs_verified_house || $house_verified) && !empty($geocoded_data['display_name'])) {
                    update_post_meta($post_id, '_feu_einsatz_display_address', $geocoded_data['display_name']);
                }
            }

            // The event PLZ finds the incident coordinate. The road itself can
            // cross several postal-code areas, so the shared resolver queries
            // the complete city-wide OSM street geometry independently.
            $nominatim_geometry_payload = self::resolve_nominatim_street_geometry($street, $plz, $city);

            if (
                $nominatim_geometry_payload
                && (!$geometry_payload || self::is_geometry_payload_richer($nominatim_geometry_payload, $geometry_payload))
            ) {
                $geometry_payload = $geometry_payload
                    ? self::merge_geometry_payloads($geometry_payload, $nominatim_geometry_payload)
                    : $nominatim_geometry_payload;
                FEU_Einsatz_Street_Cache::set($street, $plz, $city, $geometry_payload);
                FEU_Einsatz_Street_Cache::set_post_cache($post_id, $geometry_payload);
                update_post_meta($post_id, self::FOCUSED_GEOMETRY_SOURCE_META, self::NOMINATIM_GEOMETRY_SOURCE);
                $nominatim_enriched_geometry = true;
            }
        }

        $needs_focused_anchor_geometry = $coordinates
            && self::needs_incident_anchor_geometry(
                is_array($geometry_payload) ? ($geometry_payload['geometry'] ?? []) : [],
                $coordinates,
                $post_id
            );

        if (
            '' !== $street
            && $coordinates
            && (
                $needs_focused_anchor_geometry
                || (
                    !$nominatim_enriched_geometry
                    && self::NOMINATIM_GEOMETRY_SOURCE !== (string) get_post_meta($post_id, self::FOCUSED_GEOMETRY_SOURCE_META, true)
                )
            )
        ) {
            // One bounded, exact street query is appropriate for a page view.
            // The broad multi-radius resolver is reserved for maintenance and
            // image jobs; it can otherwise keep a public PHP request waiting
            // for multiple external services. Do not skip this merely because
            // Nominatim returned a short house-number segment.
            $focused_geometry_payload = self::request_focused_street_geometry_data($street, $coordinates);

            if ($focused_geometry_payload) {
                $merged_geometry_payload = $geometry_payload
                    ? self::merge_geometry_payloads($geometry_payload, $focused_geometry_payload)
                    : $focused_geometry_payload;

                if (
                    $merged_geometry_payload
                    && (
                        $needs_focused_anchor_geometry
                        || !$geometry_payload
                        || self::is_geometry_payload_richer($focused_geometry_payload, $geometry_payload)
                    )
                ) {
                    $geometry_payload = $merged_geometry_payload;
                    FEU_Einsatz_Street_Cache::set($street, $plz, $city, $geometry_payload);
                    FEU_Einsatz_Street_Cache::set_post_cache($post_id, $geometry_payload);

                    // The address-centred segment is now available to both
                    // limited modes. Keep the full-street cache intact and
                    // merge only real OSM geometry - never a straight line.
                    update_post_meta($post_id, self::FOCUSED_GEOMETRY_SOURCE_META, self::FOCUSED_GEOMETRY_SOURCE);
                }
            }
        }

        return [
            'coordinates' => $coordinates,
            'geometry' => (is_array($geometry_payload) && !empty($geometry_payload['geometry'])) ? $geometry_payload['geometry'] : [],
            'center' => (is_array($geometry_payload) && !empty($geometry_payload['center'])) ? $geometry_payload['center'] : [],
        ];
    }
}
