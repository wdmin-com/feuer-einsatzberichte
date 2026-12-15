<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Postcode and named-area lookup, feature caching, and map geometry helpers.
 */
trait FEU_Einsatz_Template_Helpers_Area_Features_Trait {
    public static function get_incident_location_label(): string {
        $name = trim(self::sanitize_station_name(get_option('feu_einsatz_area_station_name', '')));
        if ('' === $name) {
            $name = trim(sanitize_text_field(get_option('feu_einsatz_photo_watermark_text', get_bloginfo('name'))));
        }
        return trim(__('Einsatzort', 'feuer-einsatzberichte') . ' ' . $name);
    }

    /** Older PHP output could be saved inside the station-name input. */
    public static function sanitize_station_name($value) {
        $name = sanitize_text_field($value);
        $is_diagnostic = static function ($text): bool {
            return str_contains($text, 'Undefined variable $area_station_name')
                && str_contains($text, 'tab-karten.php')
                && str_contains($text, 'on line');
        };
        if (!$is_diagnostic($name)) {
            return $name;
        }
        foreach ((array) get_option('feu_einsatz_settings_history', []) as $snapshot) {
            $previous = sanitize_text_field($snapshot['settings']['feu_einsatz_area_station_name'] ?? '');
            if ('' !== $previous && !$is_diagnostic($previous)) {
                return $previous;
            }
        }
        return sanitize_text_field(get_bloginfo('name'));
    }

    public static function sanitize_postcode_list($value) {
        $parts = self::sanitize_area_entry_list($value);
        $postcodes = [];

        foreach ((array) $parts as $part) {
            $postcode = preg_replace('/\D+/', '', (string) $part);

            if (preg_match('/^\d{4,6}$/', $postcode)) {
                $postcodes[] = $postcode;
            }
        }

        return array_values(array_unique($postcodes));
    }

    public static function sanitize_area_entry_list($value) {
        $parts = is_array($value) ? $value : preg_split('/[\r\n;]+/', (string) $value);
        $entries = [];

        foreach ((array) $parts as $part) {
            $part = trim(sanitize_text_field((string) $part));

            if ('' === $part) {
                continue;
            }

            if (preg_match('/^\d{4,6}(?:[\s,]+\d{4,6})+$/', preg_replace('/\s+/', ' ', $part))) {
                foreach (preg_split('/[\s,]+/', $part) as $numeric_part) {
                    $numeric_part = preg_replace('/\D+/', '', (string) $numeric_part);

                    if (preg_match('/^\d{4,6}$/', $numeric_part)) {
                        $entries[] = $numeric_part;
                    }
                }

                continue;
            }

            $entries[] = $part;
        }

        return array_values(array_unique(array_filter($entries, static function($entry) {
            return '' !== trim((string) $entry);
        })));
    }

    private static function sanitize_location_token($value) {
        return sanitize_title(remove_accents((string) $value));
    }

    private static function build_postcode_area_storage_key($postcode, $city = '') {
        $postcode = preg_replace('/\D+/', '', (string) $postcode);
        $city_token = self::sanitize_location_token($city);

        return $postcode . '|' . ($city_token !== '' ? $city_token : '_default');
    }

    private static function get_postcode_area_cache_key($postcode, $city = '') {
        return 'feu_einsatz_postcode_area_' . md5('de|' . self::build_postcode_area_storage_key($postcode, $city) . '|v2');
    }

    private static function build_named_area_storage_key($entry, $city = '') {
        $entry_token = self::sanitize_location_token($entry);
        $city_token = self::sanitize_location_token($city);

        return 'area|' . ($entry_token !== '' ? $entry_token : '_empty') . '|' . ($city_token !== '' ? $city_token : '_default');
    }

    private static function get_named_area_cache_key($entry, $city = '') {
        return 'feu_einsatz_named_area_' . md5('de|' . self::build_named_area_storage_key($entry, $city) . '|v1');
    }

    private static function get_postcode_area_option_cache() {
        $cache = get_option('feu_einsatz_postcode_area_cache', []);

        return is_array($cache) ? $cache : [];
    }

    private static function get_area_station_cache_key($street, $plz = '', $city = '') {
        return 'feu_einsatz_area_station_v2_' . md5(implode('|', [
            sanitize_text_field((string) $street),
            preg_replace('/\D+/', '', (string) $plz),
            sanitize_text_field((string) $city),
        ]));
    }

    private static function build_postcode_area_feature_from_result($postcode, $result) {
        if (
            !is_array($result)
            || !isset($result['lat'], $result['lon'])
            || !is_numeric($result['lat'])
            || !is_numeric($result['lon'])
        ) {
            return false;
        }

        return [
            'postcode' => $postcode,
            'label' => sprintf(__('PLZ %s', 'feuer-einsatzberichte'), $postcode),
            'center' => [
                'lat' => round((float) $result['lat'], 6),
                'lng' => round((float) $result['lon'], 6),
            ],
            'bounds' => (isset($result['boundingbox']) && is_array($result['boundingbox']) && isset($result['boundingbox'][0], $result['boundingbox'][1], $result['boundingbox'][2], $result['boundingbox'][3]))
                ? [
                    'south' => round((float) $result['boundingbox'][0], 6),
                    'north' => round((float) $result['boundingbox'][1], 6),
                    'west' => round((float) $result['boundingbox'][2], 6),
                    'east' => round((float) $result['boundingbox'][3], 6),
                ]
                : null,
            'geojson' => isset($result['geojson']) && is_array($result['geojson']) ? $result['geojson'] : [],
        ];
    }

    private static function build_named_area_feature_from_result($entry, $result, $city = '') {
        if (
            !is_array($result)
            || !isset($result['lat'], $result['lon'])
            || !is_numeric($result['lat'])
            || !is_numeric($result['lon'])
        ) {
            return false;
        }

        $label = trim((string) $entry);

        if ('' === $label) {
            $label = isset($result['display_name']) ? sanitize_text_field((string) $result['display_name']) : '';
        }

        if ('' === $label && '' !== trim((string) $city)) {
            $label = sanitize_text_field(trim((string) $city));
        }

        return [
            'label' => $label,
            'center' => [
                'lat' => round((float) $result['lat'], 6),
                'lng' => round((float) $result['lon'], 6),
            ],
            'bounds' => (isset($result['boundingbox']) && is_array($result['boundingbox']) && isset($result['boundingbox'][0], $result['boundingbox'][1], $result['boundingbox'][2], $result['boundingbox'][3]))
                ? [
                    'south' => round((float) $result['boundingbox'][0], 6),
                    'north' => round((float) $result['boundingbox'][1], 6),
                    'west' => round((float) $result['boundingbox'][2], 6),
                    'east' => round((float) $result['boundingbox'][3], 6),
                ]
                : null,
            'geojson' => isset($result['geojson']) && is_array($result['geojson']) ? $result['geojson'] : [],
        ];
    }

    private static function postcode_result_matches($postcode, $city, $result) {
        if (!is_array($result)) {
            return false;
        }

        $postcode = preg_replace('/\D+/', '', (string) $postcode);

        if (!preg_match('/^\d{4,6}$/', $postcode)) {
            return false;
        }

        $display_name = isset($result['display_name']) ? (string) $result['display_name'] : '';
        $address = isset($result['address']) && is_array($result['address']) ? $result['address'] : [];
        $result_postcode = isset($address['postcode']) ? preg_replace('/\D+/', '', (string) $address['postcode']) : '';

        if ('' !== $result_postcode && $result_postcode !== $postcode) {
            return false;
        }

        if ('' === $result_postcode && false === strpos($display_name, $postcode)) {
            return false;
        }

        $city = trim((string) $city);

        if ('' === $city) {
            return true;
        }

        $city_token = self::sanitize_location_token($city);
        $display_token = self::sanitize_location_token($display_name);

        if ('' !== $display_token && false !== strpos($display_token, $city_token)) {
            return true;
        }

        $address_fields = ['city', 'town', 'village', 'municipality', 'suburb', 'county', 'state_district'];

        foreach ($address_fields as $field_name) {
            if (empty($address[$field_name])) {
                continue;
            }

            if (self::sanitize_location_token($address[$field_name]) === $city_token) {
                return true;
            }
        }

        return false;
    }

    private static function get_postcode_result_score($postcode, $city, $result) {
        if (!self::postcode_result_matches($postcode, $city, $result)) {
            return -INF;
        }

        $score = 0.0;
        $address = isset($result['address']) && is_array($result['address']) ? $result['address'] : [];
        $result_postcode = isset($address['postcode']) ? preg_replace('/\D+/', '', (string) $address['postcode']) : '';
        $addresstype = isset($result['addresstype']) ? sanitize_key((string) $result['addresstype']) : '';
        $type = isset($result['type']) ? sanitize_key((string) $result['type']) : '';
        $boundingbox = isset($result['boundingbox']) && is_array($result['boundingbox']) ? array_values($result['boundingbox']) : [];

        if ('' !== $result_postcode && $result_postcode === preg_replace('/\D+/', '', (string) $postcode)) {
            $score += 1200;
        }

        if (in_array($addresstype, ['postcode', 'postal_code'], true) || in_array($type, ['postcode', 'postal_code'], true)) {
            $score += 600;
        }

        if (isset($boundingbox[0], $boundingbox[1], $boundingbox[2], $boundingbox[3])) {
            $lat_span = abs((float) $boundingbox[1] - (float) $boundingbox[0]);
            $lng_span = abs((float) $boundingbox[3] - (float) $boundingbox[2]);
            $score -= (($lat_span * 1000) + ($lng_span * 1000));

            if ($lat_span > 0.20 || $lng_span > 0.30) {
                $score -= 2000;
            }
        }

        return $score;
    }

    private static function get_named_area_result_score($entry, $city, $result) {
        if (!is_array($result)) {
            return -INF;
        }

        $entry = trim((string) $entry);
        $city = trim((string) $city);
        $entry_base = trim((string) preg_replace('/\s*,.*$/u', '', $entry));
        $entry_token = self::sanitize_location_token($entry_base !== '' ? $entry_base : $entry);
        $display_name = isset($result['display_name']) ? (string) $result['display_name'] : '';
        $display_token = self::sanitize_location_token($display_name);

        if ('' !== $entry_token && false === strpos($display_token, $entry_token)) {
            return -INF;
        }

        $score = 800.0;
        $address = isset($result['address']) && is_array($result['address']) ? $result['address'] : [];
        $addresstype = isset($result['addresstype']) ? sanitize_key((string) $result['addresstype']) : '';
        $type = isset($result['type']) ? sanitize_key((string) $result['type']) : '';
        $boundingbox = isset($result['boundingbox']) && is_array($result['boundingbox']) ? array_values($result['boundingbox']) : [];

        if (in_array($addresstype, ['suburb', 'quarter', 'neighbourhood', 'city_district', 'borough'], true)) {
            $score += 320;
        }

        if (in_array($type, ['suburb', 'quarter', 'neighbourhood', 'city_district', 'borough', 'administrative'], true)) {
            $score += 180;
        }

        if ('' !== $city) {
            $city_token = self::sanitize_location_token($city);
            $city_matched = false;

            if ('' !== $display_token && false !== strpos($display_token, $city_token)) {
                $city_matched = true;
            }

            foreach (['city', 'town', 'village', 'municipality', 'suburb', 'county', 'state_district'] as $field_name) {
                if (!empty($address[$field_name]) && false !== strpos(self::sanitize_location_token($address[$field_name]), $city_token)) {
                    $city_matched = true;
                    break;
                }
            }

            if ($city_matched) {
                $score += 220;
            } else {
                $score -= 600;
            }
        }

        if (isset($boundingbox[0], $boundingbox[1], $boundingbox[2], $boundingbox[3])) {
            $lat_span = abs((float) $boundingbox[1] - (float) $boundingbox[0]);
            $lng_span = abs((float) $boundingbox[3] - (float) $boundingbox[2]);
            $score -= (($lat_span * 700) + ($lng_span * 700));

            if ($lat_span > 0.28 || $lng_span > 0.40) {
                $score -= 1800;
            }
        }

        return $score;
    }

    private static function build_postcode_synthetic_bounds($center) {
        if (
            !is_array($center)
            || !isset($center['lat'], $center['lng'])
            || !is_numeric($center['lat'])
            || !is_numeric($center['lng'])
        ) {
            return null;
        }

        $latitude = (float) $center['lat'];
        $longitude = (float) $center['lng'];
        $lat_delta = 0.0125;
        $cos_latitude = cos(deg2rad($latitude));
        $lng_delta = $cos_latitude > 0.001 ? max(0.018, 0.0125 / $cos_latitude) : 0.02;

        return [
            'south' => round($latitude - $lat_delta, 6),
            'north' => round($latitude + $lat_delta, 6),
            'west' => round($longitude - $lng_delta, 6),
            'east' => round($longitude + $lng_delta, 6),
        ];
    }

    private static function collect_geojson_coordinate_pairs($coordinates, &$pairs) {
        if (!is_array($coordinates)) {
            return;
        }

        if (
            isset($coordinates[0], $coordinates[1])
            && is_numeric($coordinates[0])
            && is_numeric($coordinates[1])
        ) {
            $pairs[] = [(float) $coordinates[1], (float) $coordinates[0]];
            return;
        }

        foreach ($coordinates as $nested_coordinates) {
            self::collect_geojson_coordinate_pairs($nested_coordinates, $pairs);
        }
    }

    private static function build_bounds_from_geojson($geojson) {
        if (!is_array($geojson) || empty($geojson['coordinates'])) {
            return null;
        }

        $pairs = [];
        self::collect_geojson_coordinate_pairs($geojson['coordinates'], $pairs);

        if (empty($pairs)) {
            return null;
        }

        $latitudes = array_column($pairs, 0);
        $longitudes = array_column($pairs, 1);

        return [
            'south' => round(min($latitudes), 6),
            'north' => round(max($latitudes), 6),
            'west' => round(min($longitudes), 6),
            'east' => round(max($longitudes), 6),
        ];
    }

    private static function normalize_postcode_area_feature($postcode, $feature) {
        if (!is_array($feature)) {
            return false;
        }

        $postcode = preg_replace('/\D+/', '', (string) $postcode);

        if (!preg_match('/^\d{4,6}$/', $postcode)) {
            return false;
        }

        $center = null;

        if (isset($feature['center']) && is_array($feature['center'])) {
            if (
                isset($feature['center']['lat'], $feature['center']['lng'])
                && is_numeric($feature['center']['lat'])
                && is_numeric($feature['center']['lng'])
            ) {
                $center = [
                    'lat' => round((float) $feature['center']['lat'], 6),
                    'lng' => round((float) $feature['center']['lng'], 6),
                ];
            } elseif (
                isset($feature['center']['latitude'], $feature['center']['longitude'])
                && is_numeric($feature['center']['latitude'])
                && is_numeric($feature['center']['longitude'])
            ) {
                $center = [
                    'lat' => round((float) $feature['center']['latitude'], 6),
                    'lng' => round((float) $feature['center']['longitude'], 6),
                ];
            } elseif (
                isset($feature['center'][0], $feature['center'][1])
                && is_numeric($feature['center'][0])
                && is_numeric($feature['center'][1])
            ) {
                $center = [
                    'lat' => round((float) $feature['center'][0], 6),
                    'lng' => round((float) $feature['center'][1], 6),
                ];
            }
        }

        if (
            null === $center
            && isset($feature['latitude'], $feature['longitude'])
            && is_numeric($feature['latitude'])
            && is_numeric($feature['longitude'])
        ) {
            $center = [
                'lat' => round((float) $feature['latitude'], 6),
                'lng' => round((float) $feature['longitude'], 6),
            ];
        }

        if (
            null === $center
            && isset($feature['lat'], $feature['lon'])
            && is_numeric($feature['lat'])
            && is_numeric($feature['lon'])
        ) {
            $center = [
                'lat' => round((float) $feature['lat'], 6),
                'lng' => round((float) $feature['lon'], 6),
            ];
        }

        if (
            null === $center
            && isset($feature['lat'], $feature['lng'])
            && is_numeric($feature['lat'])
            && is_numeric($feature['lng'])
        ) {
            $center = [
                'lat' => round((float) $feature['lat'], 6),
                'lng' => round((float) $feature['lng'], 6),
            ];
        }

        if (null === $center) {
            return false;
        }

        $geojson = [];

        if (isset($feature['geojson'])) {
            $geojson = $feature['geojson'];
        } elseif (isset($feature['geometry'])) {
            $geojson = $feature['geometry'];
        } elseif (isset($feature['feature'])) {
            $geojson = $feature['feature'];
        }

        if (is_string($geojson) && '' !== trim($geojson)) {
            $decoded_geojson = json_decode($geojson, true);
            $geojson = is_array($decoded_geojson) ? $decoded_geojson : [];
        }

        if (is_array($geojson) && isset($geojson['geometry']) && is_array($geojson['geometry']) && !empty($geojson['geometry']['type'])) {
            $geojson = $geojson['geometry'];
        }

        if (!is_array($geojson) || empty($geojson['type'])) {
            $geojson = [];
        } elseif (in_array((string) $geojson['type'], ['Point', 'MultiPoint'], true)) {
            $geojson = [];
        }

        $bounds = null;

        if (isset($feature['bounds']) && is_array($feature['bounds'])) {
            $candidate_bounds = $feature['bounds'];

            if (
                isset($candidate_bounds['south'], $candidate_bounds['north'], $candidate_bounds['west'], $candidate_bounds['east'])
                && is_numeric($candidate_bounds['south'])
                && is_numeric($candidate_bounds['north'])
                && is_numeric($candidate_bounds['west'])
                && is_numeric($candidate_bounds['east'])
            ) {
                $bounds = [
                    'south' => round((float) $candidate_bounds['south'], 6),
                    'north' => round((float) $candidate_bounds['north'], 6),
                    'west' => round((float) $candidate_bounds['west'], 6),
                    'east' => round((float) $candidate_bounds['east'], 6),
                ];
            }
        }

        if (null === $bounds && isset($feature['boundingbox']) && is_array($feature['boundingbox'])) {
            $candidate_bounds = array_values($feature['boundingbox']);

            if (
                isset($candidate_bounds[0], $candidate_bounds[1], $candidate_bounds[2], $candidate_bounds[3])
                && is_numeric($candidate_bounds[0])
                && is_numeric($candidate_bounds[1])
                && is_numeric($candidate_bounds[2])
                && is_numeric($candidate_bounds[3])
            ) {
                $bounds = [
                    'south' => round((float) $candidate_bounds[0], 6),
                    'north' => round((float) $candidate_bounds[1], 6),
                    'west' => round((float) $candidate_bounds[2], 6),
                    'east' => round((float) $candidate_bounds[3], 6),
                ];
            }
        }

        if (null === $bounds && !empty($geojson)) {
            $bounds = self::build_bounds_from_geojson($geojson);
        }

        if (null === $bounds) {
            $bounds = self::build_postcode_synthetic_bounds($center);
        }

        return [
            'postcode' => $postcode,
            'label' => isset($feature['label']) && '' !== trim((string) $feature['label'])
                ? sanitize_text_field((string) $feature['label'])
                : sprintf(__('PLZ %s', 'feuer-einsatzberichte'), $postcode),
            'center' => $center,
            'bounds' => $bounds,
            'geojson' => $geojson,
        ];
    }

    private static function postcode_area_feature_has_shape($feature) {
        $has_supported_geojson = !empty($feature['geojson'])
            && is_array($feature['geojson'])
            && !empty($feature['geojson']['type'])
            && in_array((string) $feature['geojson']['type'], ['Polygon', 'MultiPolygon', 'LineString', 'MultiLineString'], true);

        return is_array($feature)
            && (
                $has_supported_geojson
                || (!empty($feature['bounds']) && is_array($feature['bounds']))
            );
    }

    private static function persist_postcode_area_feature($postcode, $feature, $city = '') {
        $feature = self::normalize_postcode_area_feature($postcode, $feature);

        if (!is_array($feature) || empty($feature['center'])) {
            return;
        }

        $postcode = preg_replace('/\D+/', '', (string) $postcode);

        if (!preg_match('/^\d{4,6}$/', $postcode)) {
            return;
        }

        $cache_key = self::build_postcode_area_storage_key($postcode, $city);
        $cache = self::get_postcode_area_option_cache();
        $cache[$cache_key] = $feature;
        update_option('feu_einsatz_postcode_area_cache', $cache, false);
        set_transient(
            self::get_postcode_area_cache_key($postcode, $city),
            $feature,
            defined('YEAR_IN_SECONDS') ? YEAR_IN_SECONDS : 31536000
        );
    }

    private static function request_postcode_area_feature($postcode, $city = '') {
        $postcode = preg_replace('/\D+/', '', (string) $postcode);
        $city = trim((string) $city);

        if (!preg_match('/^\d{4,6}$/', $postcode)) {
            return false;
        }

        $request_variants = [];

        if ('' !== $city) {
            $request_variants[] = [
                'format' => 'jsonv2',
                // Nominatim stores long streets as several OSM ways. Keeping
                // the first result only produces an arbitrary short section.
                'limit' => 10,
                'countrycodes' => 'de',
                'city' => $city,
                'postalcode' => $postcode,
                'addressdetails' => 1,
                'polygon_geojson' => 1,
            ];
            $request_variants[] = [
                'format' => 'jsonv2',
                // One street commonly consists of several OSM ways. Ask for
                // enough exact address matches to collect those real ways
                // instead of retaining only the short house-number segment.
                'limit' => 10,
                'countrycodes' => 'de',
                'q' => $postcode . ', ' . $city . ', Deutschland',
                'addressdetails' => 1,
                'polygon_geojson' => 1,
            ];
        }

        $request_variants[] = [
            'format' => 'jsonv2',
            'limit' => 1,
            'countrycodes' => 'de',
            'country' => 'Deutschland',
            'postalcode' => $postcode,
            'addressdetails' => 1,
            'polygon_geojson' => 1,
        ];
        $request_variants[] = [
            'format' => 'jsonv2',
            'limit' => 1,
            'countrycodes' => 'de',
            'q' => $postcode . ', Deutschland',
            'addressdetails' => 1,
            'polygon_geojson' => 1,
        ];
        $best_feature = false;
        $best_score = -INF;

        foreach ($request_variants as $request_args) {
            $request_url = add_query_arg($request_args, self::NOMINATIM_SEARCH_URL);
            $response = wp_safe_remote_get($request_url, self::get_map_remote_request_args(20));
            $results = self::decode_map_json_response($response);

            if (empty($results) || !is_array($results)) {
                continue;
            }

            foreach ($results as $result) {
                $result_score = self::get_postcode_result_score($postcode, $city, $result);

                if (!is_finite($result_score)) {
                    continue;
                }

                $feature = self::build_postcode_area_feature_from_result($postcode, $result);

                if (!$feature) {
                    continue;
                }

                if (
                    !$best_feature
                    || $result_score > $best_score
                    || (
                        (float) $result_score === (float) $best_score
                        && empty($best_feature['bounds'])
                        && !empty($feature['bounds'])
                    )
                ) {
                    $best_feature = $feature;
                    $best_score = $result_score;
                }
            }
        }

        return $best_feature ?: false;
    }

    private static function normalize_named_area_feature($entry, $feature, $city = '') {
        if (!is_array($feature)) {
            return false;
        }

        $entry = trim((string) $entry);

        if ('' === $entry) {
            return false;
        }

        $center = null;

        if (isset($feature['center']) && is_array($feature['center'])) {
            if (
                isset($feature['center']['lat'], $feature['center']['lng'])
                && is_numeric($feature['center']['lat'])
                && is_numeric($feature['center']['lng'])
            ) {
                $center = [
                    'lat' => round((float) $feature['center']['lat'], 6),
                    'lng' => round((float) $feature['center']['lng'], 6),
                ];
            } elseif (
                isset($feature['center']['latitude'], $feature['center']['longitude'])
                && is_numeric($feature['center']['latitude'])
                && is_numeric($feature['center']['longitude'])
            ) {
                $center = [
                    'lat' => round((float) $feature['center']['latitude'], 6),
                    'lng' => round((float) $feature['center']['longitude'], 6),
                ];
            } elseif (
                isset($feature['center'][0], $feature['center'][1])
                && is_numeric($feature['center'][0])
                && is_numeric($feature['center'][1])
            ) {
                $center = [
                    'lat' => round((float) $feature['center'][0], 6),
                    'lng' => round((float) $feature['center'][1], 6),
                ];
            }
        }

        if (
            null === $center
            && isset($feature['latitude'], $feature['longitude'])
            && is_numeric($feature['latitude'])
            && is_numeric($feature['longitude'])
        ) {
            $center = [
                'lat' => round((float) $feature['latitude'], 6),
                'lng' => round((float) $feature['longitude'], 6),
            ];
        }

        if (
            null === $center
            && isset($feature['lat'], $feature['lon'])
            && is_numeric($feature['lat'])
            && is_numeric($feature['lon'])
        ) {
            $center = [
                'lat' => round((float) $feature['lat'], 6),
                'lng' => round((float) $feature['lon'], 6),
            ];
        }

        if (
            null === $center
            && isset($feature['lat'], $feature['lng'])
            && is_numeric($feature['lat'])
            && is_numeric($feature['lng'])
        ) {
            $center = [
                'lat' => round((float) $feature['lat'], 6),
                'lng' => round((float) $feature['lng'], 6),
            ];
        }

        if (null === $center) {
            return false;
        }

        $geojson = [];

        if (isset($feature['geojson'])) {
            $geojson = $feature['geojson'];
        } elseif (isset($feature['geometry'])) {
            $geojson = $feature['geometry'];
        } elseif (isset($feature['feature'])) {
            $geojson = $feature['feature'];
        }

        if (is_string($geojson) && '' !== trim($geojson)) {
            $decoded_geojson = json_decode($geojson, true);
            $geojson = is_array($decoded_geojson) ? $decoded_geojson : [];
        }

        if (is_array($geojson) && isset($geojson['geometry']) && is_array($geojson['geometry']) && !empty($geojson['geometry']['type'])) {
            $geojson = $geojson['geometry'];
        }

        if (!is_array($geojson) || empty($geojson['type'])) {
            $geojson = [];
        } elseif (in_array((string) $geojson['type'], ['Point', 'MultiPoint'], true)) {
            $geojson = [];
        }

        $bounds = null;

        if (isset($feature['bounds']) && is_array($feature['bounds'])) {
            $candidate_bounds = $feature['bounds'];

            if (
                isset($candidate_bounds['south'], $candidate_bounds['north'], $candidate_bounds['west'], $candidate_bounds['east'])
                && is_numeric($candidate_bounds['south'])
                && is_numeric($candidate_bounds['north'])
                && is_numeric($candidate_bounds['west'])
                && is_numeric($candidate_bounds['east'])
            ) {
                $bounds = [
                    'south' => round((float) $candidate_bounds['south'], 6),
                    'north' => round((float) $candidate_bounds['north'], 6),
                    'west' => round((float) $candidate_bounds['west'], 6),
                    'east' => round((float) $candidate_bounds['east'], 6),
                ];
            }
        }

        if (null === $bounds && isset($feature['boundingbox']) && is_array($feature['boundingbox'])) {
            $candidate_bounds = array_values($feature['boundingbox']);

            if (
                isset($candidate_bounds[0], $candidate_bounds[1], $candidate_bounds[2], $candidate_bounds[3])
                && is_numeric($candidate_bounds[0])
                && is_numeric($candidate_bounds[1])
                && is_numeric($candidate_bounds[2])
                && is_numeric($candidate_bounds[3])
            ) {
                $bounds = [
                    'south' => round((float) $candidate_bounds[0], 6),
                    'north' => round((float) $candidate_bounds[1], 6),
                    'west' => round((float) $candidate_bounds[2], 6),
                    'east' => round((float) $candidate_bounds[3], 6),
                ];
            }
        }

        if (null === $bounds && !empty($geojson)) {
            $bounds = self::build_bounds_from_geojson($geojson);
        }

        if (null === $bounds) {
            $bounds = self::build_postcode_synthetic_bounds($center);
        }

        $label = isset($feature['label']) && '' !== trim((string) $feature['label'])
            ? sanitize_text_field((string) $feature['label'])
            : sanitize_text_field($entry);

        if ('' === $label && '' !== trim((string) $city)) {
            $label = sanitize_text_field(trim((string) $city));
        }

        return [
            'label' => $label,
            'center' => $center,
            'bounds' => $bounds,
            'geojson' => $geojson,
        ];
    }

    private static function persist_named_area_feature($entry, $feature, $city = '') {
        $feature = self::normalize_named_area_feature($entry, $feature, $city);

        if (!is_array($feature) || empty($feature['center'])) {
            return;
        }

        $storage_key = self::build_named_area_storage_key($entry, $city);
        $cache = self::get_postcode_area_option_cache();
        $cache[$storage_key] = $feature;
        update_option('feu_einsatz_postcode_area_cache', $cache, false);
        set_transient(
            self::get_named_area_cache_key($entry, $city),
            $feature,
            defined('YEAR_IN_SECONDS') ? YEAR_IN_SECONDS : 31536000
        );
    }

    private static function request_named_area_feature($entry, $city = '') {
        $entry = trim((string) $entry);
        $city = trim((string) $city);

        if ('' === $entry) {
            return false;
        }

        $query_variants = [];
        $base_query = false !== strpos($entry, ',') ? $entry : ($city !== '' ? $entry . ', ' . $city : $entry);

        foreach ([$base_query . ', Deutschland', $base_query] as $candidate_query) {
            $candidate_query = trim((string) $candidate_query, ", \t\n\r\0\x0B");

            if ('' !== $candidate_query && !in_array($candidate_query, $query_variants, true)) {
                $query_variants[] = $candidate_query;
            }
        }

        $best_feature = false;
        $best_score = -INF;

        foreach ($query_variants as $query_variant) {
            $request_url = add_query_arg(
                [
                    'format' => 'jsonv2',
                    'limit' => 8,
                    'countrycodes' => 'de',
                    'q' => $query_variant,
                    'addressdetails' => 1,
                    'polygon_geojson' => 1,
                ],
                self::NOMINATIM_SEARCH_URL
            );
            $response = wp_safe_remote_get($request_url, self::get_map_remote_request_args(20));
            $results = self::decode_map_json_response($response);

            if (empty($results) || !is_array($results)) {
                continue;
            }

            foreach ($results as $result) {
                $result_score = self::get_named_area_result_score($entry, $city, $result);

                if (!is_finite($result_score)) {
                    continue;
                }

                $feature = self::build_named_area_feature_from_result($entry, $result, $city);

                if (!$feature) {
                    continue;
                }

                if (!$best_feature || $result_score > $best_score) {
                    $best_feature = $feature;
                    $best_score = $result_score;
                }
            }
        }

        return $best_feature ?: false;
    }

    public static function get_area_station_feature($street, $plz = '', $city = 'Hamburg', $logo_id = 0, $logo_size = 40, $allow_remote_refresh = true) {
        $street = trim((string) $street);
        $plz = trim((string) $plz);
        $city = trim((string) $city);

        if ('' === $street) {
            return false;
        }

        if ('' === $city) {
            $city = 'Hamburg';
        }

        $cache_key = self::get_area_station_cache_key($street, $plz, $city);
        $cached_coordinates = get_transient($cache_key);
        // Verified building coordinates outlive the disposable HTTP cache.
        $stored_station = get_option('feu_einsatz_verified_station_coordinates', []);
        if (!is_array($cached_coordinates) && is_array($stored_station)
            && ($stored_station['address_key'] ?? '') === $cache_key) {
            $cached_coordinates = $stored_station['coordinates'] ?? false;
        }
        // Station settings combine street and house. Incident lookups strip an
        // embedded house, so pass it explicitly and verify the returned house.
        $station_street = $street;
        $house_number = '';
        if (preg_match('/^(.+?)\s+(\d+[\p{L}]?(?:\s*[-\/]\s*\d+[\p{L}]?)?)\s*$/u', $street, $address_parts)) {
            $station_street = trim($address_parts[1]);
            $house_number = trim($address_parts[2]);
        }

        if (
            !is_array($cached_coordinates)
            || !isset($cached_coordinates['latitude'], $cached_coordinates['longitude'])
            || !is_numeric($cached_coordinates['latitude'])
            || !is_numeric($cached_coordinates['longitude'])
            || abs((float) $cached_coordinates['latitude']) > 90
            || abs((float) $cached_coordinates['longitude']) > 180
            || ('' !== $house_number && self::normalize_house_number_for_match($house_number) !== self::normalize_house_number_for_match($cached_coordinates['house_number'] ?? ''))
        ) {
            if (!$allow_remote_refresh) {
                return false;
            }
            $geocoded_data = self::request_geocoded_address_data($station_street, $plz, $city, $house_number);

            if ($geocoded_data
                && ('' === $house_number || self::normalize_house_number_for_match($house_number) === self::normalize_house_number_for_match($geocoded_data['house_number'] ?? ''))
                && abs((float) $geocoded_data['lat']) <= 90
                && abs((float) $geocoded_data['lng']) <= 180
            ) {
                $cached_coordinates = [
                    'latitude' => (float) $geocoded_data['lat'],
                    'longitude' => (float) $geocoded_data['lng'],
                    'house_number' => (string) ($geocoded_data['house_number'] ?? ''),
                ];

                set_transient(
                    $cache_key,
                    $cached_coordinates,
                    defined('WEEK_IN_SECONDS') ? WEEK_IN_SECONDS : 604800
                );
            } else {
                return false;
            }
        }

        $verified_station = ['address_key' => $cache_key, 'coordinates' => $cached_coordinates];
        if ($stored_station !== $verified_station) {
            update_option('feu_einsatz_verified_station_coordinates', $verified_station, false);
        }
        $station_label = trim((string) get_option('feu_einsatz_area_station_name', ''));
        if ('' === $station_label) {
            $station_label = trim((string) get_option('feu_einsatz_photo_watermark_text', get_bloginfo('name')));
        }

        if ('' === $station_label) {
            $station_label = __('Feuerwehrhaus', 'feuer-einsatzberichte');
        }

        $logo_url = $logo_id > 0 ? wp_get_attachment_image_url($logo_id, 'medium') : '';
        if ('' === (string) $logo_url && defined('FEU_EINSATZ_PLUGIN_URL')) {
            $logo_url = FEU_EINSATZ_PLUGIN_URL . 'assets/images/ff-logo.png';
        }

        return [
            'label' => $station_label,
            'address' => self::build_full_address($station_street, $plz, $city, $house_number),
            'latitude' => (float) $cached_coordinates['latitude'],
            'longitude' => (float) $cached_coordinates['longitude'],
            'logo_id' => $logo_id > 0 ? $logo_id : 0,
            'logo_url' => (string) $logo_url,
            'logo_size' => max(20, min(96, absint($logo_size))),
        ];
    }

    public static function get_station_feature_from_settings($allow_remote_refresh = true) {
        $street = trim((string) get_option('feu_einsatz_area_station_street', ''));

        if ('' === $street) {
            return false;
        }

        return self::get_area_station_feature(
            $street,
            preg_replace('/\D+/', '', (string) get_option('feu_einsatz_area_station_postcode', '')),
            trim((string) get_option('feu_einsatz_area_station_city', 'Hamburg')),
            absint(get_option('feu_einsatz_area_station_logo_id', 0)),
            max(20, min(96, absint(get_option('feu_einsatz_area_station_logo_size', 40)))),
            $allow_remote_refresh
        );
    }

    public static function get_station_street_geometry_from_settings($allow_remote_refresh = false) {
        $street = trim((string) get_option('feu_einsatz_area_station_street', ''));

        if ('' === $street) {
            return false;
        }

        $plz = preg_replace('/\D+/', '', (string) get_option('feu_einsatz_area_station_postcode', ''));
        $city = trim((string) get_option('feu_einsatz_area_station_city', 'Hamburg'));

        if ('' === $city) {
            $city = 'Hamburg';
        }

        $geometry_payload = FEU_Einsatz_Street_Cache::get($street, $plz, $city);

        if (!$geometry_payload && $allow_remote_refresh) {
            $lookup_miss_key = 'feu_einsatz_station_street_geometry_miss_' . md5($street . '|' . $plz . '|' . $city);

            if (get_transient($lookup_miss_key)) {
                return false;
            }

            $station_feature = self::get_station_feature_from_settings();
            $coordinates = false;

            if (
                is_array($station_feature)
                && isset($station_feature['latitude'], $station_feature['longitude'])
                && is_numeric($station_feature['latitude'])
                && is_numeric($station_feature['longitude'])
            ) {
                $coordinates = [
                    'lat' => (float) $station_feature['latitude'],
                    'lng' => (float) $station_feature['longitude'],
                ];
            } else {
                $geocoded_data = self::request_geocoded_address_data($street, $plz, $city);

                if ($geocoded_data) {
                    $coordinates = [
                        'lat' => (float) $geocoded_data['lat'],
                        'lng' => (float) $geocoded_data['lng'],
                    ];
                }
            }

            if ($coordinates) {
                $geometry_payload = self::request_street_geometry_data($street, $coordinates);

                if ($geometry_payload) {
                    FEU_Einsatz_Street_Cache::set($street, $plz, $city, $geometry_payload);
                    delete_transient($lookup_miss_key);
                } else {
                    set_transient($lookup_miss_key, 1, defined('MINUTE_IN_SECONDS') ? MINUTE_IN_SECONDS * 10 : 600);
                }
            } else {
                set_transient($lookup_miss_key, 1, defined('MINUTE_IN_SECONDS') ? MINUTE_IN_SECONDS * 10 : 600);
            }
        }

        return $geometry_payload ?: false;
    }

    public static function get_postcode_area_features($postcodes, $city = '') {
        $features = [];
        $option_cache = self::get_postcode_area_option_cache();
        $city = trim((string) $city);

        foreach (self::sanitize_postcode_list($postcodes) as $postcode) {
            $storage_key = self::build_postcode_area_storage_key($postcode, $city);
            $cache_key = self::get_postcode_area_cache_key($postcode, $city);
            $cached_feature = isset($option_cache[$storage_key]) && is_array($option_cache[$storage_key])
                ? $option_cache[$storage_key]
                : get_transient($cache_key);
            $feature = self::normalize_postcode_area_feature($postcode, $cached_feature);

            if (!is_array($feature) || empty($feature['center']) || !self::postcode_area_feature_has_shape($feature)) {
                $refreshed_feature = self::request_postcode_area_feature($postcode, $city);

                if (!$refreshed_feature) {
                    if (is_array($feature) && !empty($feature['center'])) {
                        $features[] = $feature;
                    }
                    continue;
                }

                $feature = $refreshed_feature;
                self::persist_postcode_area_feature($postcode, $feature, $city);
            } else {
                self::persist_postcode_area_feature($postcode, $feature, $city);
                set_transient(
                    $cache_key,
                    $feature,
                    defined('YEAR_IN_SECONDS') ? YEAR_IN_SECONDS : 31536000
                );
            }

            $features[] = $feature;
        }

        return $features;
    }

    public static function get_named_area_features($entries, $city = '') {
        $features = [];
        $option_cache = self::get_postcode_area_option_cache();
        $city = trim((string) $city);

        foreach (self::sanitize_area_entry_list($entries) as $entry) {
            if (preg_match('/^\d{4,6}$/', preg_replace('/\D+/', '', (string) $entry))) {
                continue;
            }

            $storage_key = self::build_named_area_storage_key($entry, $city);
            $cache_key = self::get_named_area_cache_key($entry, $city);
            $cached_feature = isset($option_cache[$storage_key]) && is_array($option_cache[$storage_key])
                ? $option_cache[$storage_key]
                : get_transient($cache_key);
            $feature = self::normalize_named_area_feature($entry, $cached_feature, $city);

            if (!is_array($feature) || empty($feature['center'])) {
                $refreshed_feature = self::request_named_area_feature($entry, $city);

                if (!$refreshed_feature) {
                    continue;
                }

                $feature = $refreshed_feature;
                self::persist_named_area_feature($entry, $feature, $city);
            } else {
                self::persist_named_area_feature($entry, $feature, $city);
                set_transient(
                    $cache_key,
                    $feature,
                    defined('YEAR_IN_SECONDS') ? YEAR_IN_SECONDS : 31536000
                );
            }

            $features[] = $feature;
        }

        return $features;
    }

    public static function get_area_features($entries, $city = '') {
        $entries = self::sanitize_area_entry_list($entries);

        if (empty($entries)) {
            return [];
        }

        $features = [];

        foreach ($entries as $entry) {
            $entry = trim((string) $entry);

            if ('' === $entry) {
                continue;
            }

            if (preg_match('/^\d{4,6}$/', preg_replace('/\D+/', '', $entry))) {
                $postcode_features = self::get_postcode_area_features([$entry], $city);

                if (!empty($postcode_features[0]) && is_array($postcode_features[0])) {
                    $features[] = $postcode_features[0];
                }

                continue;
            }

            $named_area_features = self::get_named_area_features([$entry], $city);

            if (!empty($named_area_features[0]) && is_array($named_area_features[0])) {
                $features[] = $named_area_features[0];
            }
        }

        return $features;
    }
}
