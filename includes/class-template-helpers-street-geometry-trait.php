<?php
if (!defined('ABSPATH')) {
    exit;
}

/** Groups street geometry trait methods for the template helper facade. */
trait FEU_Einsatz_Template_Helpers_Street_Geometry_Trait {
    public static function build_openstreetmap_urls($args = []) {
        $args = wp_parse_args($args, [
            'latitude' => null,
            'longitude' => null,
            'center' => [],
            'geometry' => [],
            'zoom' => 16,
        ]);

        $marker = null;

        if (is_numeric($args['latitude']) && is_numeric($args['longitude'])) {
            $marker = [
                'lat' => (float) $args['latitude'],
                'lng' => (float) $args['longitude'],
            ];
        } elseif (
            is_array($args['center'])
            && isset($args['center'][0], $args['center'][1])
            && is_numeric($args['center'][0])
            && is_numeric($args['center'][1])
        ) {
            $marker = [
                'lat' => (float) $args['center'][0],
                'lng' => (float) $args['center'][1],
            ];
        }

        if (null === $marker) {
            return [
                'embed_url' => '',
                'external_url' => '',
            ];
        }

        $points = [$marker];

        foreach (self::normalize_map_geometry($args['geometry']) as $segment) {
            foreach ($segment['points'] as $point) {
                $points[] = $point;
            }
        }

        $min_lat = min(array_column($points, 'lat'));
        $max_lat = max(array_column($points, 'lat'));
        $min_lng = min(array_column($points, 'lng'));
        $max_lng = max(array_column($points, 'lng'));
        $lat_padding = max(0.0025, ($max_lat - $min_lat) * 0.16);
        $lng_padding = max(0.0035, ($max_lng - $min_lng) * 0.16);
        $min_lat -= $lat_padding;
        $max_lat += $lat_padding;
        $min_lng -= $lng_padding;
        $max_lng += $lng_padding;
        $zoom = max(10, min(18, absint($args['zoom']) ?: 16));
        $lat_string = number_format($marker['lat'], 6, '.', '');
        $lng_string = number_format($marker['lng'], 6, '.', '');
        $bbox_string = implode(',', [
            number_format($min_lng, 6, '.', ''),
            number_format($min_lat, 6, '.', ''),
            number_format($max_lng, 6, '.', ''),
            number_format($max_lat, 6, '.', ''),
        ]);

        return [
            'embed_url' => add_query_arg(
                [
                    'bbox' => $bbox_string,
                    'layer' => 'mapnik',
                    'marker' => $lat_string . ',' . $lng_string,
                ],
                'https://www.openstreetmap.org/export/embed.html'
            ),
            'external_url' => 'https://www.openstreetmap.org/?mlat=' . rawurlencode($lat_string)
                . '&mlon=' . rawurlencode($lng_string)
                . '#map=' . rawurlencode((string) $zoom)
                . '/' . rawurlencode($lat_string)
                . '/' . rawurlencode($lng_string),
        ];
    }

    private static function get_map_remote_user_agent() {
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
        $email = sanitize_email((string) get_option('admin_email'));
        $details = array_filter([$host, $email], static function ($value) {
            return '' !== trim((string) $value);
        });

        if (empty($details)) {
            return 'Feuer-Einsatzberichte/' . FEU_EINSATZ_VERSION;
        }

        return 'Feuer-Einsatzberichte/' . FEU_EINSATZ_VERSION . ' (' . implode('; ', $details) . ')';
    }

    private static function get_map_remote_request_args($timeout = 15, $accept = 'application/json') {
        return [
            'timeout' => max(5, (int) $timeout),
            'redirection' => 3,
            'headers' => [
                'Accept' => $accept,
                'User-Agent' => self::get_map_remote_user_agent(),
                'Referer' => home_url('/'),
            ],
        ];
    }

    /**
     * Returns the primary public Overpass endpoint followed by bounded
     * fallbacks. A public Overpass instance can temporarily return 406/429 or
     * be under maintenance; such a service failure must not make a saved
     * short Nominatim fragment look like the complete street.
     */
    private static function get_overpass_api_urls() {
        $urls = array_merge([self::OVERPASS_API_URL], self::OVERPASS_FALLBACK_API_URLS);
        $urls = apply_filters('feu_einsatz_overpass_api_urls', $urls);

        return array_values(array_unique(array_filter(array_map('esc_url_raw', (array) $urls))));
    }

    /**
     * Performs one read-only Overpass request with failover. A valid JSON
     * response with no matching elements is still a valid result and does not
     * unnecessarily query another public service.
     */
    private static function request_overpass_payload($query, $timeout = 12) {
        $query = trim((string) $query);

        if ('' === $query) {
            return false;
        }

        foreach (self::get_overpass_api_urls() as $endpoint) {
            $response = wp_safe_remote_post(
                $endpoint,
                array_merge(
                    self::get_map_remote_request_args($timeout),
                    [
                        'body' => [
                            'data' => $query,
                        ],
                    ]
                )
            );
            $payload = self::decode_map_json_response($response);

            if (is_array($payload)) {
                return $payload;
            }
        }

        return false;
    }

    private static function decode_map_json_response($response) {
        if (is_wp_error($response)) {
            return false;
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);

        if ($status_code < 200 || $status_code >= 300) {
            return false;
        }

        $body = wp_remote_retrieve_body($response);

        if ('' === trim((string) $body)) {
            return false;
        }

        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : false;
    }

    private static function build_map_geometry_segment_from_geojson_coordinates($coordinates, $reverse = true) {
        $segment = [];

        foreach ((array) $coordinates as $point) {
            if (!is_array($point) || !isset($point[0], $point[1]) || !is_numeric($point[0]) || !is_numeric($point[1])) {
                continue;
            }

            $segment[] = $reverse
                ? [(float) $point[1], (float) $point[0]]
                : [(float) $point[0], (float) $point[1]];
        }

        return count($segment) > 1 ? $segment : [];
    }

    private static function build_map_geometry_payload_from_geojson($geojson) {
        if (!is_array($geojson) || empty($geojson['type']) || empty($geojson['coordinates'])) {
            return false;
        }

        $segments = [];
        $type = (string) $geojson['type'];
        $coordinates = $geojson['coordinates'];

        if ('LineString' === $type) {
            $segment = self::build_map_geometry_segment_from_geojson_coordinates($coordinates);

            if (!empty($segment)) {
                $segments[] = self::build_geometry_segment_payload($segment, '', 'road');
            }
        } elseif ('MultiLineString' === $type) {
            foreach ((array) $coordinates as $line) {
                $segment = self::build_map_geometry_segment_from_geojson_coordinates($line);

                if (!empty($segment)) {
                    $segments[] = self::build_geometry_segment_payload($segment, '', 'road');
                }
            }
        } elseif ('Polygon' === $type) {
            $outer_ring = isset($coordinates[0]) ? $coordinates[0] : [];
            $segment = self::build_map_geometry_segment_from_geojson_coordinates($outer_ring);

            if (!empty($segment)) {
                $segments[] = self::build_geometry_segment_payload($segment, '', 'road');
            }
        } elseif ('MultiPolygon' === $type) {
            foreach ((array) $coordinates as $polygon) {
                $outer_ring = isset($polygon[0]) ? $polygon[0] : [];
                $segment = self::build_map_geometry_segment_from_geojson_coordinates($outer_ring);

                if (!empty($segment)) {
                    $segments[] = self::build_geometry_segment_payload($segment, '', 'road');
                }
            }
        }

        $segments = array_values(array_filter($segments));

        if (empty($segments)) {
            return false;
        }

        $all_points = [];

        foreach ($segments as $segment) {
            foreach (self::get_geometry_segment_points($segment) as $point) {
                if (isset($point[0], $point[1])) {
                    $all_points[] = $point;
                }
            }
        }

        if (empty($all_points)) {
            return false;
        }

        $latitudes = array_column($all_points, 0);
        $longitudes = array_column($all_points, 1);

        return [
            'geometry' => $segments,
            'center' => [
                (min($latitudes) + max($latitudes)) / 2,
                (min($longitudes) + max($longitudes)) / 2,
            ],
        ];
    }

    /**
     * Nominatim lists separate OSM ways for one named street. Merge each real
     * road result so a request for "Steindamm" does not stop at the first
     * 328-metre way returned by the geocoder.
     */
    private static function build_map_geometry_payload_from_geojson_collection($geojson_items) {
        $payload = false;

        foreach ((array) $geojson_items as $geojson) {
            $candidate = self::build_map_geometry_payload_from_geojson($geojson);

            if (!$candidate) {
                continue;
            }

            $payload = $payload
                ? self::merge_geometry_payloads($payload, $candidate)
                : $candidate;
        }

        return $payload ?: false;
    }

    /*
     * MAP GEOMETRY BASELINE - 3.2.60
     *
     * This is the canonical resolver for full-street geometry used by the public
     * Leaflet map, the editor preview, and generated map/share images. Do not
     * replace it with a PLZ-scoped query (streets cross postal-code areas), one
     * deduplicated Nominatim response (it hides OSM way segments), or an
     * artificial straight line between OSM segments.
     *
     * A future rewrite must retain all of these guarantees: city-wide lookup,
     * dedupe=0, exclude_place_ids pagination, real LineString/MultiLineString
     * geometry only, cache-source versioning, and equivalent output for all map
     * consumers. Change this baseline only with map examples that prove the
     * complete geometry for long and branching streets.
     */
    /**
     * Nominatim limits one response to fifty results. Long streets such as
     * Elbchaussee can contain more OSM ways than that, so continue through a
     * small, rate-limited result set using the documented exclude_place_ids
     * cursor. Geometry lookup intentionally omits the report PLZ: a street
     * can cross several postal-code areas, while the report coordinates still
     * stay tied to its exact address.
     */
    private static function request_nominatim_street_geojson_items($street, $city = 'Hamburg') {
        $street = trim((string) $street);
        $city = trim((string) $city);

        if ('' === $street) {
            return [];
        }

        if ('' === $city) {
            $city = 'Hamburg';
        }

        $query = self::build_full_address($street, '', $city);
        $geojson_items = [];
        $seen_geometries = [];
        $excluded_place_ids = [];

        for ($page = 0; $page < self::NOMINATIM_STREET_GEOMETRY_MAX_PAGES; $page++) {
            $request_args = [
                'q' => $query,
                'format' => 'jsonv2',
                'limit' => 50,
                'dedupe' => 0,
                'polygon_geojson' => 1,
                'countrycodes' => 'de',
            ];

            if (!empty($excluded_place_ids)) {
                $request_args['exclude_place_ids'] = implode(',', array_keys($excluded_place_ids));
            }

            $request_url = add_query_arg($request_args, self::NOMINATIM_SEARCH_URL);
            $results = self::decode_map_json_response(
                wp_safe_remote_get($request_url, self::get_map_remote_request_args(15))
            );

            if (empty($results) || !is_array($results)) {
                break;
            }

            $page_place_ids = [];

            foreach ($results as $result) {
                if (!is_array($result)) {
                    continue;
                }

                if (isset($result['place_id']) && is_numeric($result['place_id'])) {
                    $place_id = (string) absint($result['place_id']);
                    $excluded_place_ids[$place_id] = true;
                    $page_place_ids[$place_id] = true;
                }

                if (empty($result['geojson']) || !is_array($result['geojson'])) {
                    continue;
                }

                $osm_type = isset($result['osm_type']) ? sanitize_key((string) $result['osm_type']) : '';
                $osm_id = isset($result['osm_id']) ? (string) absint($result['osm_id']) : '';
                $geojson_type = isset($result['geojson']['type']) ? (string) $result['geojson']['type'] : '';

                if (
                    !in_array($osm_type, ['way', 'relation'], true)
                    || '' === $osm_id
                    || !in_array($geojson_type, ['LineString', 'MultiLineString'], true)
                ) {
                    continue;
                }

                $geometry_key = $osm_type . ':' . $osm_id;
                if (isset($seen_geometries[$geometry_key])) {
                    continue;
                }

                $seen_geometries[$geometry_key] = true;
                $geojson_items[] = $result['geojson'];
            }

            if (count($results) < 50 || empty($page_place_ids)) {
                break;
            }

            // Public Nominatim permits one request per second. This runs only
            // for a cache miss or a versioned geometry repair, never per tile.
            if ($page + 1 < self::NOMINATIM_STREET_GEOMETRY_MAX_PAGES && function_exists('usleep')) {
                usleep(1100000);
            }
        }

        return $geojson_items;
    }

    /**
     * Gives every map consumer the same complete, cache-safe street fallback.
     * It never invents a connection between separated OSM geometries.
     */
    public static function resolve_nominatim_street_geometry($street, $plz = '', $city = 'Hamburg') {
        $geojson_items = self::request_nominatim_street_geojson_items($street, $city);

        if (empty($geojson_items)) {
            $geocoded_data = self::request_geocoded_address_data($street, $plz, $city);
            $geojson_items = $geocoded_data && !empty($geocoded_data['street_geojson_items'])
                ? $geocoded_data['street_geojson_items']
                : ($geocoded_data ? [$geocoded_data['geojson']] : []);
        }

        return self::build_map_geometry_payload_from_geojson_collection($geojson_items);
    }

    private static function get_overpass_element_highway($element) {
        if (!is_array($element) || empty($element['tags']) || !is_array($element['tags'])) {
            return '';
        }

        foreach (['highway', 'area:highway'] as $tag_key) {
            if (isset($element['tags'][$tag_key]) && is_scalar($element['tags'][$tag_key])) {
                return sanitize_key((string) $element['tags'][$tag_key]);
            }
        }

        return '';
    }

    private static function extract_overpass_element_geometries($element) {
        if (!is_array($element)) {
            return [];
        }

        $geometries = [];

        if (!empty($element['geometry']) && is_array($element['geometry'])) {
            $geometries[] = $element['geometry'];
        }

        if (!empty($element['members']) && is_array($element['members'])) {
            foreach ($element['members'] as $member) {
                if (!is_array($member) || empty($member['geometry']) || !is_array($member['geometry'])) {
                    continue;
                }

                $member_role = isset($member['role']) ? sanitize_key((string) $member['role']) : '';

                if ('inner' === $member_role) {
                    continue;
                }

                $geometries[] = $member['geometry'];
            }
        }

        return $geometries;
    }

    private static function build_street_geometry_overpass_query($pattern, $radius, $include_relations = false) {
        $pattern = (string) $pattern;
        $radius = absint($radius);

        if ('' === $pattern || $radius < 1) {
            return '';
        }

        $query_parts = [
            'way["name"~"' . $pattern . '",i]["highway"](around:' . $radius . ',{{LAT}},{{LNG}});',
            'way["name"~"' . $pattern . '",i]["area:highway"](around:' . $radius . ',{{LAT}},{{LNG}});',
        ];

        if ($include_relations) {
            $query_parts[] = 'relation["name"~"' . $pattern . '",i]["highway"](around:' . $radius . ',{{LAT}},{{LNG}});';
            $query_parts[] = 'relation["name"~"' . $pattern . '",i]["area:highway"](around:' . $radius . ',{{LAT}},{{LNG}});';
        }

        return '[out:json][timeout:16];(' . implode('', $query_parts) . ');out geom;';
    }

    private static function finalize_geometry_payload_segments($segments) {
        $segments = array_values(array_filter((array) $segments));

        if (empty($segments)) {
            return false;
        }

        $segments = self::merge_connected_segments($segments);
        $segments = self::filter_redundant_segments($segments);

        if (empty($segments)) {
            return false;
        }

        $all_points = [];

        foreach ($segments as $segment) {
            foreach (self::get_geometry_segment_points($segment) as $point) {
                $all_points[] = $point;
            }
        }

        if (empty($all_points)) {
            return false;
        }

        $latitudes = array_column($all_points, 0);
        $longitudes = array_column($all_points, 1);

        return [
            'geometry' => $segments,
            'center' => [
                (min($latitudes) + max($latitudes)) / 2,
                (min($longitudes) + max($longitudes)) / 2,
            ],
        ];
    }

    private static function geometry_payload_has_pedestrian_segments($payload) {
        if (!is_array($payload) || empty($payload['geometry']) || !is_array($payload['geometry'])) {
            return false;
        }

        foreach ($payload['geometry'] as $segment) {
            if ('pedestrian' === self::get_geometry_segment_kind($segment)) {
                return true;
            }
        }

        return false;
    }

    private static function merge_geometry_payloads($left, $right) {
        $left_segments = is_array($left) && !empty($left['geometry']) && is_array($left['geometry']) ? $left['geometry'] : [];
        $right_segments = is_array($right) && !empty($right['geometry']) && is_array($right['geometry']) ? $right['geometry'] : [];

        return self::finalize_geometry_payload_segments(array_merge($left_segments, $right_segments));
    }

    private static function calculate_map_distance_meters($left, $right) {
        if (
            !is_array($left)
            || !is_array($right)
            || !isset($left[0], $left[1], $right[0], $right[1])
            || !is_numeric($left[0])
            || !is_numeric($left[1])
            || !is_numeric($right[0])
            || !is_numeric($right[1])
        ) {
            return INF;
        }

        $earth_radius = 6371000;
        $lat_delta = deg2rad((float) $right[0] - (float) $left[0]);
        $lng_delta = deg2rad((float) $right[1] - (float) $left[1]);
        $left_lat = deg2rad((float) $left[0]);
        $right_lat = deg2rad((float) $right[0]);
        $a = sin($lat_delta / 2) * sin($lat_delta / 2)
            + cos($left_lat) * cos($right_lat) * sin($lng_delta / 2) * sin($lng_delta / 2);

        return 2 * $earth_radius * asin(min(1, sqrt($a)));
    }

    private static function get_geometry_segment_points($segment) {
        if (is_array($segment) && isset($segment['points']) && is_array($segment['points'])) {
            return $segment['points'];
        }

        return is_array($segment) ? $segment : [];
    }

    private static function get_geometry_segment_highway($segment) {
        return is_array($segment) && isset($segment['highway'])
            ? sanitize_key((string) $segment['highway'])
            : '';
    }

    private static function get_geometry_segment_kind($segment) {
        if (is_array($segment) && isset($segment['kind'])) {
            $kind = sanitize_key((string) $segment['kind']);
            if (in_array($kind, ['road', 'pedestrian'], true)) {
                return $kind;
            }
        }

        return self::get_map_segment_kind(self::get_geometry_segment_highway($segment));
    }

    private static function get_geometry_segment_priority($segment) {
        static $priority_map = [
            'motorway' => 100,
            'trunk' => 95,
            'primary' => 90,
            'secondary' => 85,
            'tertiary' => 80,
            'unclassified' => 75,
            'residential' => 70,
            'living_street' => 68,
            'road' => 66,
            'service' => 58,
            'pedestrian' => 48,
            'footway' => 44,
            'path' => 40,
            'cycleway' => 36,
            'track' => 32,
            'steps' => 24,
            'corridor' => 20,
        ];

        $highway = self::get_geometry_segment_highway($segment);

        return isset($priority_map[$highway]) ? $priority_map[$highway] : 50;
    }

    private static function build_geometry_segment_payload($points, $highway = '', $kind = '') {
        $normalized_points = self::normalize_segment_points($points);

        if (count($normalized_points) < 2) {
            return false;
        }

        $highway = sanitize_key((string) $highway);
        $kind = sanitize_key((string) $kind);

        if (!in_array($kind, ['road', 'pedestrian'], true)) {
            $kind = self::get_map_segment_kind($highway);
        }

        return [
            'points' => $normalized_points,
            'highway' => $highway,
            'kind' => $kind,
        ];
    }

    private static function normalize_segment_points($segment) {
        $normalized = [];

        foreach (self::get_geometry_segment_points($segment) as $point) {
            if (!is_array($point)) {
                continue;
            }

            $latitude = null;
            $longitude = null;

            if (isset($point[0], $point[1]) && is_numeric($point[0]) && is_numeric($point[1])) {
                $latitude = (float) $point[0];
                $longitude = (float) $point[1];
            } elseif (isset($point['lat'], $point['lng']) && is_numeric($point['lat']) && is_numeric($point['lng'])) {
                $latitude = (float) $point['lat'];
                $longitude = (float) $point['lng'];
            } elseif (isset($point['lat'], $point['lon']) && is_numeric($point['lat']) && is_numeric($point['lon'])) {
                $latitude = (float) $point['lat'];
                $longitude = (float) $point['lon'];
            } elseif (isset($point['latitude'], $point['longitude']) && is_numeric($point['latitude']) && is_numeric($point['longitude'])) {
                $latitude = (float) $point['latitude'];
                $longitude = (float) $point['longitude'];
            }

            if (null === $latitude || null === $longitude) {
                continue;
            }

            $candidate = [round($latitude, 6), round($longitude, 6)];
            $last = !empty($normalized) ? $normalized[count($normalized) - 1] : null;

            if ($last && $candidate[0] === $last[0] && $candidate[1] === $last[1]) {
                continue;
            }

            $normalized[] = $candidate;
        }

        return count($normalized) > 1 ? $normalized : [];
    }

    private static function get_segment_length_meters($segment) {
        $points = self::normalize_segment_points($segment);
        $length = 0.0;

        for ($index = 1; $index < count($points); $index++) {
            $length += self::calculate_map_distance_meters($points[$index - 1], $points[$index]);
        }

        return $length;
    }

    private static function build_segment_hash($segment) {
        $normalized = self::normalize_segment_points($segment);

        if (empty($normalized)) {
            return '';
        }

        $forward = wp_json_encode($normalized);
        $reverse = wp_json_encode(array_reverse($normalized));

        return md5(strcmp((string) $forward, (string) $reverse) <= 0 ? (string) $forward : (string) $reverse);
    }

    private static function get_segment_endpoints($segment) {
        $normalized = self::normalize_segment_points($segment);

        if (count($normalized) < 2) {
            return false;
        }

        return [
            'start' => $normalized[0],
            'end' => $normalized[count($normalized) - 1],
        ];
    }

    private static function merge_segment_pair($left, $right, $endpoint_tolerance_meters = 18.0) {
        if (self::get_geometry_segment_kind($left) !== self::get_geometry_segment_kind($right)) {
            return false;
        }

        $left_points = self::normalize_segment_points($left);
        $right_points = self::normalize_segment_points($right);

        if (empty($left_points) || empty($right_points)) {
            return false;
        }

        $left_endpoints = self::get_segment_endpoints($left_points);
        $right_endpoints = self::get_segment_endpoints($right_points);

        if (!$left_endpoints || !$right_endpoints) {
            return false;
        }

        if (self::calculate_map_distance_meters($left_endpoints['end'], $right_endpoints['start']) <= $endpoint_tolerance_meters) {
            $merged_points = array_merge($left_points, array_slice($right_points, 1));
        } elseif (self::calculate_map_distance_meters($left_endpoints['end'], $right_endpoints['end']) <= $endpoint_tolerance_meters) {
            $right_points = array_reverse($right_points);
            $merged_points = array_merge($left_points, array_slice($right_points, 1));
        } elseif (self::calculate_map_distance_meters($left_endpoints['start'], $right_endpoints['end']) <= $endpoint_tolerance_meters) {
            $merged_points = array_merge(array_slice($right_points, 0, -1), $left_points);
        } elseif (self::calculate_map_distance_meters($left_endpoints['start'], $right_endpoints['start']) <= $endpoint_tolerance_meters) {
            $right_points = array_reverse($right_points);
            $merged_points = array_merge(array_slice($right_points, 0, -1), $left_points);
        } else {
            return false;
        }

        $preferred = self::get_geometry_segment_priority($left) >= self::get_geometry_segment_priority($right) ? $left : $right;

        return self::build_geometry_segment_payload(
            $merged_points,
            self::get_geometry_segment_highway($preferred),
            self::get_geometry_segment_kind($preferred)
        );
    }

    private static function merge_connected_segments($segments, $endpoint_tolerance_meters = 18.0) {
        $remaining = array_values(array_filter(array_map(function($segment) {
            return self::build_geometry_segment_payload(
                self::get_geometry_segment_points($segment),
                self::get_geometry_segment_highway($segment),
                self::get_geometry_segment_kind($segment)
            );
        }, (array) $segments)));
        $merged_segments = [];

        while (!empty($remaining)) {
            $current = array_shift($remaining);
            $did_merge = true;

            while ($did_merge) {
                $did_merge = false;

                foreach ($remaining as $index => $candidate) {
                    $merged = self::merge_segment_pair($current, $candidate, $endpoint_tolerance_meters);

                    if (false === $merged) {
                        continue;
                    }

                    $current = $merged;
                    unset($remaining[$index]);
                    $remaining = array_values($remaining);
                    $did_merge = true;
                    break;
                }
            }

            $merged_segments[] = $current;
        }

        return $merged_segments;
    }

    private static function is_segment_redundant($candidate, $existing, $distance_tolerance_meters = 4.0, $coverage_ratio = 0.9) {
        if (self::get_geometry_segment_kind($candidate) !== self::get_geometry_segment_kind($existing)) {
            return false;
        }

        $candidate_points = self::normalize_segment_points($candidate);
        $existing_points = self::normalize_segment_points($existing);

        if (count($candidate_points) < 2 || count($existing_points) < 2) {
            return false;
        }

        $covered_points = 0;

        foreach ($candidate_points as $candidate_point) {
            $min_distance = INF;

            foreach ($existing_points as $existing_point) {
                $min_distance = min($min_distance, self::calculate_map_distance_meters($candidate_point, $existing_point));
            }

            if ($min_distance <= $distance_tolerance_meters) {
                $covered_points++;
            }
        }

        if (($covered_points / count($candidate_points)) < $coverage_ratio) {
            return false;
        }

        return self::get_segment_length_meters($candidate) <= (self::get_segment_length_meters($existing) * 1.15);
    }

    private static function filter_redundant_segments($segments) {
        $segments = array_values((array) $segments);

        usort($segments, static function($left, $right) {
            $priority_compare = self::get_geometry_segment_priority($right) <=> self::get_geometry_segment_priority($left);

            if (0 !== $priority_compare) {
                return $priority_compare;
            }

            return self::get_segment_length_meters($right) <=> self::get_segment_length_meters($left);
        });

        $kept_segments = [];

        foreach ($segments as $segment) {
            $is_redundant = false;

            foreach ($kept_segments as $existing_segment) {
                if (self::is_segment_redundant($segment, $existing_segment)) {
                    $is_redundant = true;
                    break;
                }
            }

            if (!$is_redundant) {
                $kept_segments[] = $segment;
            }
        }

        return $kept_segments;
    }

    private static function segment_connects_to_group($segment, $group, $endpoint_tolerance_meters = 18.0) {
        $segment_endpoints = self::get_segment_endpoints($segment);

        if (!$segment_endpoints) {
            return false;
        }

        foreach ((array) $group as $group_segment) {
            $group_endpoints = self::get_segment_endpoints($group_segment);

            if (!$group_endpoints) {
                continue;
            }

            foreach (['start', 'end'] as $segment_side) {
                foreach (['start', 'end'] as $group_side) {
                    if (self::calculate_map_distance_meters($segment_endpoints[$segment_side], $group_endpoints[$group_side]) <= $endpoint_tolerance_meters) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private static function build_segment_groups($segments, $endpoint_tolerance_meters = 18.0) {
        $remaining = array_values((array) $segments);
        $groups = [];

        while (!empty($remaining)) {
            $group = [array_shift($remaining)];
            $did_expand = true;

            while ($did_expand) {
                $did_expand = false;

                foreach ($remaining as $index => $candidate) {
                    if (!self::segment_connects_to_group($candidate, $group, $endpoint_tolerance_meters)) {
                        continue;
                    }

                    $group[] = $candidate;
                    unset($remaining[$index]);
                    $remaining = array_values($remaining);
                    $did_expand = true;
                }
            }

            $groups[] = $group;
        }

        return $groups;
    }

    private static function get_segment_distance_to_coordinates($segment, $coordinates) {
        if (
            !is_array($coordinates)
            || !isset($coordinates['lat'], $coordinates['lng'])
            || !is_numeric($coordinates['lat'])
            || !is_numeric($coordinates['lng'])
        ) {
            return INF;
        }

        $reference = [(float) $coordinates['lat'], (float) $coordinates['lng']];
        $distance = INF;

        foreach (self::normalize_segment_points($segment) as $point) {
            $distance = min($distance, self::calculate_map_distance_meters($point, $reference));
        }

        return $distance;
    }

    private static function pick_best_segment_group($groups, $coordinates) {
        if (empty($groups)) {
            return [];
        }

        $best_group = [];
        $best_distance = INF;

        foreach ((array) $groups as $group) {
            $group_distance = INF;

            foreach ((array) $group as $segment) {
                $group_distance = min($group_distance, self::get_segment_distance_to_coordinates($segment, $coordinates));
            }

            if ($group_distance < $best_distance) {
                $best_distance = $group_distance;
                $best_group = $group;
            }
        }

        return $best_group;
    }

    private static function build_map_geometry_payload_from_overpass_elements($elements, $coordinates = null) {
        if (empty($elements) || !is_array($elements)) {
            return false;
        }

        $segments = [];

        foreach ($elements as $element) {
            $highway = self::get_overpass_element_highway($element);

            foreach (self::extract_overpass_element_geometries($element) as $raw_geometry) {
                $segment = [];

                foreach ($raw_geometry as $point) {
                    if (
                        !is_array($point)
                        || !isset($point['lat'], $point['lon'])
                        || !is_numeric($point['lat'])
                        || !is_numeric($point['lon'])
                    ) {
                        continue;
                    }

                    $lat = (float) $point['lat'];
                    $lng = (float) $point['lon'];
                    $segment[] = [$lat, $lng];
                }

                $segment = self::normalize_segment_points($segment);

                if (count($segment) < 2) {
                    continue;
                }

                $segment_hash = self::build_segment_hash($segment);
                $segment_payload = self::build_geometry_segment_payload(
                    $segment,
                    $highway,
                    self::get_map_segment_kind($highway)
                );

                if ('' === $segment_hash || false === $segment_payload) {
                    continue;
                }

                if (
                    isset($segments[$segment_hash])
                    && self::get_geometry_segment_priority($segments[$segment_hash]) >= self::get_geometry_segment_priority($segment_payload)
                ) {
                    continue;
                }

                $segments[$segment_hash] = $segment_payload;
            }
        }

        return self::finalize_geometry_payload_segments(array_values($segments));
    }

    private static function get_geometry_payload_score($payload, $coordinates = null) {
        if (
            !is_array($payload)
            || empty($payload['geometry'])
            || !is_array($payload['geometry'])
        ) {
            return -INF;
        }

        $segment_count = 0;
        $pedestrian_count = 0;
        $total_length = 0.0;
        $closest_distance = INF;

        foreach ($payload['geometry'] as $segment) {
            $points = self::normalize_segment_points($segment);

            if (count($points) < 2) {
                continue;
            }

            $segment_count++;
            $total_length += self::get_segment_length_meters($segment);

            if ('pedestrian' === self::get_geometry_segment_kind($segment)) {
                $pedestrian_count++;
            }

            if (
                is_array($coordinates)
                && isset($coordinates['lat'], $coordinates['lng'])
                && is_numeric($coordinates['lat'])
                && is_numeric($coordinates['lng'])
            ) {
                $closest_distance = min($closest_distance, self::get_segment_distance_to_coordinates($segment, $coordinates));
            }
        }

        if ($segment_count < 1) {
            return -INF;
        }

        $distance_penalty = is_finite($closest_distance) ? min(2000, $closest_distance) * 0.35 : 0;

        return $total_length
            + ($segment_count * 140)
            + ($pedestrian_count * 220)
            - $distance_penalty;
    }

    private static function get_geometry_payload_segment_count($payload) {
        $segments = is_array($payload) && isset($payload['geometry']) && is_array($payload['geometry'])
            ? $payload['geometry']
            : (is_array($payload) ? $payload : []);

        return count(array_filter($segments, static function($segment) {
            return count(self::normalize_segment_points($segment)) > 1;
        }));
    }

    private static function is_geometry_payload_richer($candidate_payload, $current_payload) {
        $candidate_segment_count = self::get_geometry_payload_segment_count($candidate_payload);
        $current_segment_count = self::get_geometry_payload_segment_count($current_payload);

        if ($candidate_segment_count > $current_segment_count) {
            return true;
        }

        $candidate_has_pedestrian = self::geometry_payload_has_pedestrian_segments($candidate_payload);
        $current_has_pedestrian = self::geometry_payload_has_pedestrian_segments($current_payload);

        if ($candidate_has_pedestrian && !$current_has_pedestrian) {
            return true;
        }

        return self::get_geometry_payload_score($candidate_payload) > self::get_geometry_payload_score($current_payload);
    }

    private static function should_attempt_editor_geometry_refresh($payload) {
        $segment_count = self::get_geometry_payload_segment_count($payload);

        if ($segment_count < 3) {
            return true;
        }

        if ($segment_count < 6 && !self::geometry_payload_has_pedestrian_segments($payload)) {
            return true;
        }

        return false;
    }

    private static function get_single_geometry_refresh_lock_key($post_id) {
        return 'feu_einsatz_single_geometry_refresh_' . absint($post_id);
    }

    private static function get_single_geometry_prime_lock_key($post_id) {
        // Keep an unsuccessful repair attempt from an older implementation
        // from suppressing the current recovery path.
        return 'feu_einsatz_single_geometry_prime_v4_' . absint($post_id);
    }

    private static function get_single_context_cache_fingerprint(WP_Post $post) {
        $post_id = (int) $post->ID;
        $preview_file = trim((string) get_post_meta($post_id, '_feu_einsatz_generated_map_preview_file', true));
        if ('' === $preview_file || !is_file($preview_file)) {
            $preview_file = self::resolve_local_upload_path_from_url((string) get_post_meta($post_id, '_feu_einsatz_generated_map_preview_url', true));
        }
        $generated_attachment_id = absint(get_post_meta($post_id, '_feu_einsatz_generated_map_thumbnail_id', true));
        if ('' === $preview_file || !is_file($preview_file)) {
            $preview_file = $generated_attachment_id > 0 ? (string) get_attached_file($generated_attachment_id) : '';
        }
        $preview_file_signature = '' !== $preview_file && is_file($preview_file)
            ? (string) @filemtime($preview_file) . ':' . (string) @filesize($preview_file)
            : 'missing';

        return md5(wp_json_encode([
            'context_cache_version' => self::SINGLE_CONTEXT_CACHE_VERSION,
            'incident_label' => self::get_incident_location_label(),
            'station_feature' => self::get_station_feature_from_settings(false),
            'post_id' => $post_id,
            'post_modified_gmt' => (string) $post->post_modified_gmt,
            'post_title' => (string) $post->post_title,
            'street' => (string) get_post_meta($post_id, '_feu_einsatz_strasse', true),
            'house_number' => (string) get_post_meta($post_id, '_feu_einsatz_hausnummer', true),
            'postcode' => (string) get_post_meta($post_id, '_feu_einsatz_plz', true),
            'city' => (string) get_post_meta($post_id, '_feu_einsatz_stadt', true),
            'district' => (string) get_post_meta($post_id, '_feu_einsatz_stadtteil', true),
            'date' => (string) get_post_meta($post_id, '_feu_einsatz_datum', true),
            'time' => (string) get_post_meta($post_id, '_feu_einsatz_uhrzeit', true),
            'latitude' => (string) get_post_meta($post_id, '_feu_einsatz_latitude', true),
            'longitude' => (string) get_post_meta($post_id, '_feu_einsatz_longitude', true),
            'coordinates_address_key' => (string) get_post_meta($post_id, self::ADDRESS_COORDINATES_META, true),
            'map_location_mode' => (string) get_post_meta($post_id, self::MAP_LOCATION_MODE_META, true),
            'map_highlight_override' => (string) get_post_meta($post_id, self::MAP_HIGHLIGHT_OVERRIDE_META, true),
            'map_highlight_length_meters' => (string) get_post_meta($post_id, self::MAP_HIGHLIGHT_LENGTH_META, true),
            'map_highlight_radius_meters' => (string) get_post_meta($post_id, self::MAP_HIGHLIGHT_RADIUS_META, true),
            'map_extra_streets' => maybe_serialize(get_post_meta($post_id, self::MAP_EXTRA_STREETS_META, true)),
            'map_area_geojson' => maybe_serialize(get_post_meta($post_id, self::MAP_AREA_GEOJSON_META, true)),
            'map_public_precision' => (string) get_post_meta($post_id, self::MAP_PUBLIC_PRECISION_META, true),
            'street_geometry_source' => (string) get_post_meta($post_id, self::FOCUSED_GEOMETRY_SOURCE_META, true),
            'street_cache_version' => (string) get_post_meta($post_id, FEU_Einsatz_Street_Cache::POST_META_VERSION, true),
            'street_cache_revision' => (string) get_post_meta($post_id, FEU_Einsatz_Street_Cache::POST_META_REVISION, true),
            'participants' => maybe_serialize(get_post_meta($post_id, '_feu_einsatz_teilnehmer', true)),
            'participant_data_version' => (int) get_option('feu_einsatz_participant_data_version', 0),
            'organizations' => maybe_serialize(get_post_meta($post_id, '_feu_einsatz_organisationen', true)),
            'gallery' => maybe_serialize(get_post_meta($post_id, '_feu_einsatz_gallery', true)),
            'generated_map_preview_url' => (string) get_post_meta($post_id, '_feu_einsatz_generated_map_preview_url', true),
            'generated_map_preview_file' => (string) get_post_meta($post_id, '_feu_einsatz_generated_map_preview_file', true),
            'generated_map_preview_revision' => (string) get_post_meta($post_id, '_feu_einsatz_generated_map_preview_revision', true),
            'generated_map_attachment_id' => $generated_attachment_id,
            'generated_map_file_signature' => $preview_file_signature,
            'uploads_base_url' => (string) (wp_upload_dir()['baseurl'] ?? ''),
            'comments_enabled' => (string) get_post_meta($post_id, '_feu_einsatz_comments_enabled', true),
            'comment_count' => (int) get_comments_number($post_id),
            'display' => [
                'related_display' => (string) get_option('feu_einsatz_related_reports_display', 'cards'),
                'related_count' => (int) get_option('feu_einsatz_related_reports_count', 6),
                'card_variant' => (string) get_option('feu_einsatz_default_card_variant', 'modern'),
                'single_info_fields' => self::normalize_single_info_fields(
                    get_option('feu_einsatz_single_info_fields', self::get_default_single_info_fields())
                ),
                'organizations_display' => self::normalize_single_organizations_display(get_option('feu_einsatz_single_organizations_display', 'chips')),
                'map_display_mode' => (string) get_option('feu_einsatz_single_map_display_mode', 'live'),
                'map_privacy_mode' => (string) get_option('feu_einsatz_single_map_privacy_mode', 'always'),
                'map_height' => (int) get_option('feu_einsatz_map_height', 500),
                'map_zoom' => (int) get_option('feu_einsatz_map_zoom', 16),
                'street_highlight_mode' => (string) get_option('feu_einsatz_street_highlight_mode', 'full'),
                'street_highlight_length_meters' => (int) get_option('feu_einsatz_street_highlight_length_meters', 100),
                'street_highlight_radius_meters' => (int) get_option('feu_einsatz_street_highlight_radius_meters', 100),
                'show_station' => (int) get_option('feu_einsatz_single_live_map_show_station', 0),
                'desaturate_orgs' => (int) get_option('feu_einsatz_single_desaturate_organizations', 0),
                'public_participant_names' => (int) get_option('feu_einsatz_public_participant_names', 1),
                'watermark_enabled' => (int) get_option('feu_einsatz_photo_watermark_enabled', 1),
                'watermark_text' => (string) get_option('feu_einsatz_photo_watermark_text', get_bloginfo('name')),
                'watermark_image_id' => (int) get_option('feu_einsatz_photo_watermark_image_id', 0),
                'watermark_opacity' => (int) get_option('feu_einsatz_photo_watermark_opacity', 36),
                'watermark_scale' => (int) get_option('feu_einsatz_photo_watermark_scale', 42),
            ],
        ]));
    }

    private static function get_single_context_transient_key(WP_Post $post, $fingerprint = '') {
        $post_id = (int) $post->ID;

        if ($post_id < 1) {
            return '';
        }

        return 'feu_single_ctx_' . $post_id . '_' . ('' !== $fingerprint ? $fingerprint : self::get_single_context_cache_fingerprint($post));
    }
}
