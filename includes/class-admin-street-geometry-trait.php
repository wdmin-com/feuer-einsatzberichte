<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Geocoding, OSM street geometry lookup, and address refinement for reports.
 */
trait FEU_Einsatz_Admin_Street_Geometry_Trait {
    private function build_full_address($strasse, $plz = '', $stadt = 'Hamburg', $hausnummer = '') {
        $strasse = trim((string) $strasse);
        $hausnummer = trim((string) $hausnummer);
        $plz = trim((string) $plz);
        $stadt = trim((string) $stadt);

        if ('' === $stadt) {
            $stadt = 'Hamburg';
        }

        $street_address = trim(implode(' ', array_filter([$strasse, $hausnummer], static function ($value) {
            return '' !== $value;
        })));

        $parts = array_filter([$street_address, $plz, $stadt], static function ($value) {
            return '' !== $value;
        });

        return implode(', ', $parts) . ', Deutschland';
    }

    private function get_map_remote_user_agent() {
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

    private function get_map_remote_request_args($timeout = 15, $accept = 'application/json') {
        return [
            'timeout' => max(5, (int) $timeout),
            'redirection' => 3,
            'headers' => [
                'Accept' => $accept,
                'User-Agent' => $this->get_map_remote_user_agent(),
                'Referer' => home_url('/'),
            ],
        ];
    }

    private function decode_map_json_response($response) {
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

    private function build_map_geometry_segment_from_geojson_coordinates($coordinates, $reverse = true) {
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

    private function build_map_geometry_payload_from_geojson($geojson) {
        if (!is_array($geojson) || empty($geojson['type']) || empty($geojson['coordinates'])) {
            return false;
        }

        $segments = [];
        $type = (string) $geojson['type'];
        $coordinates = $geojson['coordinates'];

        if ('LineString' === $type) {
            $segment = $this->build_map_geometry_segment_from_geojson_coordinates($coordinates);

            if (!empty($segment)) {
                $segments[] = $segment;
            }
        } elseif ('MultiLineString' === $type) {
            foreach ((array) $coordinates as $line) {
                $segment = $this->build_map_geometry_segment_from_geojson_coordinates($line);

                if (!empty($segment)) {
                    $segments[] = $segment;
                }
            }
        } elseif ('Polygon' === $type) {
            $outer_ring = isset($coordinates[0]) ? $coordinates[0] : [];
            $segment = $this->build_map_geometry_segment_from_geojson_coordinates($outer_ring);

            if (!empty($segment)) {
                $segments[] = $segment;
            }
        } elseif ('MultiPolygon' === $type) {
            foreach ((array) $coordinates as $polygon) {
                $outer_ring = isset($polygon[0]) ? $polygon[0] : [];
                $segment = $this->build_map_geometry_segment_from_geojson_coordinates($outer_ring);

                if (!empty($segment)) {
                    $segments[] = $segment;
                }
            }
        }

        if (empty($segments)) {
            return false;
        }

        $all_points = [];

        foreach ($segments as $segment) {
            foreach ($segment as $point) {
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

    private function calculate_map_distance_meters($left, $right) {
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

    private function normalize_segment_points($segment) {
        if (is_array($segment) && isset($segment['points']) && is_array($segment['points'])) {
            $segment = $segment['points'];
        }

        $normalized = [];

        foreach ((array) $segment as $point) {
            if (!is_array($point) || !isset($point[0], $point[1]) || !is_numeric($point[0]) || !is_numeric($point[1])) {
                continue;
            }

            $candidate = [round((float) $point[0], 6), round((float) $point[1], 6)];
            $last = !empty($normalized) ? $normalized[count($normalized) - 1] : null;

            if ($last && $candidate[0] === $last[0] && $candidate[1] === $last[1]) {
                continue;
            }

            $normalized[] = $candidate;
        }

        return count($normalized) > 1 ? $normalized : [];
    }

    private function get_geometry_segment_highway($segment) {
        return is_array($segment) && isset($segment['highway'])
            ? sanitize_key((string) $segment['highway'])
            : '';
    }

    private function get_geometry_segment_kind($segment) {
        if (is_array($segment) && isset($segment['kind'])) {
            $kind = sanitize_key((string) $segment['kind']);

            if (in_array($kind, ['road', 'pedestrian'], true)) {
                return $kind;
            }
        }

        return $this->is_pedestrian_map_preview_highway($this->get_geometry_segment_highway($segment))
            ? 'pedestrian'
            : 'road';
    }

    private function build_geometry_segment_payload($points, $highway = '', $kind = '') {
        $normalized_points = $this->normalize_segment_points($points);

        if (count($normalized_points) < 2) {
            return false;
        }

        $highway = sanitize_key((string) $highway);
        $kind = sanitize_key((string) $kind);

        if (!in_array($kind, ['road', 'pedestrian'], true)) {
            $kind = $this->is_pedestrian_map_preview_highway($highway) ? 'pedestrian' : 'road';
        }

        return [
            'points' => $normalized_points,
            'highway' => $highway,
            'kind' => $kind,
        ];
    }

    private function get_overpass_element_highway($element) {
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

    private function extract_overpass_element_geometries($element) {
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

    private function build_street_geometry_overpass_query($pattern, $radius, $include_relations = false) {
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

    private function finalize_geometry_payload_segments($segments) {
        $segments = array_values(array_filter((array) $segments));

        if (empty($segments)) {
            return false;
        }

        $segments = $this->merge_connected_segments($segments);

        if (empty($segments)) {
            return false;
        }

        $all_points = [];

        foreach ($segments as $segment) {
            foreach ($this->normalize_segment_points($segment) as $point) {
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

    private function geometry_payload_has_pedestrian_segments($payload) {
        if (!is_array($payload) || empty($payload['geometry']) || !is_array($payload['geometry'])) {
            return false;
        }

        foreach ($payload['geometry'] as $segment) {
            if ('pedestrian' === $this->get_geometry_segment_kind($segment)) {
                return true;
            }
        }

        return false;
    }

    private function merge_geometry_payloads($left, $right) {
        $left_segments = is_array($left) && !empty($left['geometry']) && is_array($left['geometry']) ? $left['geometry'] : [];
        $right_segments = is_array($right) && !empty($right['geometry']) && is_array($right['geometry']) ? $right['geometry'] : [];

        return $this->finalize_geometry_payload_segments(array_merge($left_segments, $right_segments));
    }

    private function build_segment_hash($segment) {
        $normalized = $this->normalize_segment_points($segment);

        if (empty($normalized)) {
            return '';
        }

        $forward = wp_json_encode($normalized);
        $reverse = wp_json_encode(array_reverse($normalized));

        return md5(strcmp((string) $forward, (string) $reverse) <= 0 ? (string) $forward : (string) $reverse);
    }

    private function get_segment_endpoints($segment) {
        $normalized = $this->normalize_segment_points($segment);

        if (count($normalized) < 2) {
            return false;
        }

        return [
            'start' => $normalized[0],
            'end' => $normalized[count($normalized) - 1],
        ];
    }

    private function merge_segment_pair($left, $right, $endpoint_tolerance_meters = 18.0) {
        if ($this->get_geometry_segment_kind($left) !== $this->get_geometry_segment_kind($right)) {
            return false;
        }

        $left_points = $this->normalize_segment_points($left);
        $right_points = $this->normalize_segment_points($right);

        if (empty($left_points) || empty($right_points)) {
            return false;
        }

        $left_endpoints = $this->get_segment_endpoints($left_points);
        $right_endpoints = $this->get_segment_endpoints($right_points);

        if (!$left_endpoints || !$right_endpoints) {
            return false;
        }

        if ($this->calculate_map_distance_meters($left_endpoints['end'], $right_endpoints['start']) <= $endpoint_tolerance_meters) {
            $merged_points = array_merge($left_points, array_slice($right_points, 1));
        } elseif ($this->calculate_map_distance_meters($left_endpoints['end'], $right_endpoints['end']) <= $endpoint_tolerance_meters) {
            $right_points = array_reverse($right_points);
            $merged_points = array_merge($left_points, array_slice($right_points, 1));
        } elseif ($this->calculate_map_distance_meters($left_endpoints['start'], $right_endpoints['end']) <= $endpoint_tolerance_meters) {
            $merged_points = array_merge(array_slice($right_points, 0, -1), $left_points);
        } elseif ($this->calculate_map_distance_meters($left_endpoints['start'], $right_endpoints['start']) <= $endpoint_tolerance_meters) {
            $right_points = array_reverse($right_points);
            $merged_points = array_merge(array_slice($right_points, 0, -1), $left_points);
        } else {
            return false;
        }

        return $this->build_geometry_segment_payload(
            $merged_points,
            $this->get_geometry_segment_highway($left),
            $this->get_geometry_segment_kind($left)
        );
    }

    private function merge_connected_segments($segments, $endpoint_tolerance_meters = 18.0) {
        $remaining = array_values(array_filter(array_map(function($segment) {
            return $this->build_geometry_segment_payload(
                $this->normalize_segment_points($segment),
                $this->get_geometry_segment_highway($segment),
                $this->get_geometry_segment_kind($segment)
            );
        }, (array) $segments)));
        $merged_segments = [];

        while (!empty($remaining)) {
            $current = array_shift($remaining);
            $did_merge = true;

            while ($did_merge) {
                $did_merge = false;

                foreach ($remaining as $index => $candidate) {
                    $merged = $this->merge_segment_pair($current, $candidate, $endpoint_tolerance_meters);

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

    private function segment_connects_to_group($segment, $group, $endpoint_tolerance_meters = 18.0) {
        $segment_endpoints = $this->get_segment_endpoints($segment);

        if (!$segment_endpoints) {
            return false;
        }

        foreach ((array) $group as $group_segment) {
            $group_endpoints = $this->get_segment_endpoints($group_segment);

            if (!$group_endpoints) {
                continue;
            }

            foreach (['start', 'end'] as $segment_side) {
                foreach (['start', 'end'] as $group_side) {
                    if ($this->calculate_map_distance_meters($segment_endpoints[$segment_side], $group_endpoints[$group_side]) <= $endpoint_tolerance_meters) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function build_segment_groups($segments, $endpoint_tolerance_meters = 18.0) {
        $remaining = array_values((array) $segments);
        $groups = [];

        while (!empty($remaining)) {
            $group = [array_shift($remaining)];
            $did_expand = true;

            while ($did_expand) {
                $did_expand = false;

                foreach ($remaining as $index => $candidate) {
                    if (!$this->segment_connects_to_group($candidate, $group, $endpoint_tolerance_meters)) {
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

    private function get_segment_distance_to_coordinates($segment, $coordinates) {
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

        foreach ($this->normalize_segment_points($segment) as $point) {
            $distance = min($distance, $this->calculate_map_distance_meters($point, $reference));
        }

        return $distance;
    }

    private function pick_best_segment_group($groups, $coordinates) {
        if (empty($groups)) {
            return [];
        }

        $best_group = [];
        $best_distance = INF;

        foreach ((array) $groups as $group) {
            $group_distance = INF;

            foreach ((array) $group as $segment) {
                $group_distance = min($group_distance, $this->get_segment_distance_to_coordinates($segment, $coordinates));
            }

            if ($group_distance < $best_distance) {
                $best_distance = $group_distance;
                $best_group = $group;
            }
        }

        return $best_group;
    }

    private function build_map_geometry_payload_from_overpass_elements($elements, $coordinates = null) {
        if (empty($elements) || !is_array($elements)) {
            return false;
        }

        $segments = [];
        $seen_segments = [];

        foreach ($elements as $element) {
            $highway = $this->get_overpass_element_highway($element);

            foreach ($this->extract_overpass_element_geometries($element) as $raw_geometry) {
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

                $segment_payload = $this->build_geometry_segment_payload(
                    $segment,
                    $highway,
                    $this->is_pedestrian_map_preview_highway($highway) ? 'pedestrian' : 'road'
                );

                if (!$segment_payload) {
                    continue;
                }

                $segment_hash = $this->build_segment_hash($segment_payload);

                if ('' === $segment_hash || isset($seen_segments[$segment_hash])) {
                    continue;
                }

                $seen_segments[$segment_hash] = true;
                $segments[] = $segment_payload;
            }
        }

        return $this->finalize_geometry_payload_segments($segments);
    }

    private function get_map_geometry_payload_score($payload, $coordinates = null) {
        if (
            !is_array($payload)
            || empty($payload['geometry'])
            || !is_array($payload['geometry'])
        ) {
            return -INF;
        }

        $segment_count = 0;
        $total_length = 0.0;
        $closest_distance = INF;

        foreach ($payload['geometry'] as $segment) {
            $points = $this->normalize_segment_points($segment);

            if (count($points) < 2) {
                continue;
            }

            $segment_count++;

            for ($index = 1; $index < count($points); $index++) {
                $total_length += $this->calculate_map_distance_meters($points[$index - 1], $points[$index]);
            }

            if (
                is_array($coordinates)
                && isset($coordinates['lat'], $coordinates['lng'])
                && is_numeric($coordinates['lat'])
                && is_numeric($coordinates['lng'])
            ) {
                $closest_distance = min($closest_distance, $this->get_segment_distance_to_coordinates($segment, $coordinates));
            }
        }

        if ($segment_count < 1) {
            return -INF;
        }

        $distance_penalty = is_finite($closest_distance) ? min(2000, $closest_distance) * 0.35 : 0;

        return $total_length + ($segment_count * 120) - $distance_penalty;
    }

    private function get_street_query_candidates($strasse) {
        $strasse = trim((string) preg_replace('/\s+/', ' ', (string) $strasse));

        if ('' === $strasse) {
            return [];
        }

        $candidates = [$strasse];
        $first_segment = trim((string) preg_replace('/\s*,.*$/u', '', $strasse));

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

    private function request_geocoded_address_data($strasse, $plz = '', $stadt = 'Hamburg', $hausnummer = '') {
        // Editor, background generation and public maps must resolve the same
        // address. A second, independently ranked Nominatim query previously
        // made the live preview disagree with the saved report.
        return FEU_Einsatz_Template_Helpers::request_geocoded_address_data($strasse, $plz, $stadt, $hausnummer);
    }

    private function request_street_house_number_suggestions($street, $postcode, $city, $coordinates, $requested_number = '') {
        $street = FEU_Einsatz_Template_Helpers::strip_house_number_from_street(sanitize_text_field((string) $street));
        $postcode = preg_replace('/\D+/', '', (string) $postcode);
        $city = sanitize_text_field((string) $city);

        if (
            '' === $street
            || !preg_match('/^\d{5}$/', $postcode)
            || !is_array($coordinates)
            || !isset($coordinates['lat'], $coordinates['lng'])
            || !is_numeric($coordinates['lat'])
            || !is_numeric($coordinates['lng'])
        ) {
            return [];
        }

        $cache_key = 'feu_einsatz_house_numbers_v1_' . md5(wp_json_encode([$street, $postcode, $city]));
        $cached = get_transient($cache_key);

        if (is_array($cached)) {
            $house_numbers = $cached;
        } else {
            $query_parts = [];

            foreach (array_slice($this->get_street_query_candidates($street), 0, 3) as $candidate) {
                $pattern = preg_quote((string) $candidate, '/');
                $pattern = str_replace(['\\', '"'], ['\\\\', '\\"'], $pattern);

                if ('' !== $pattern) {
                    $query_parts[] = 'nwr["addr:housenumber"]["addr:street"~"^' . $pattern . '$",i](around:2200,'
                        . (float) $coordinates['lat'] . ',' . (float) $coordinates['lng'] . ');';
                }
            }

            if (empty($query_parts)) {
                return [];
            }

            $response = wp_safe_remote_post(
                self::OVERPASS_API_URL,
                array_merge(
                    $this->get_map_remote_request_args(12),
                    ['body' => ['data' => '[out:json][timeout:12];(' . implode('', $query_parts) . ');out tags 160;']]
                )
            );
            $payload = $this->decode_map_json_response($response);
            $house_numbers = [];

            foreach ((array) ($payload['elements'] ?? []) as $element) {
                $element_postcode = isset($element['tags']['addr:postcode'])
                    ? preg_replace('/\D+/', '', (string) $element['tags']['addr:postcode'])
                    : '';
                if ('' !== $element_postcode && $postcode !== $element_postcode) {
                    continue;
                }

                $house_number = isset($element['tags']['addr:housenumber'])
                    ? sanitize_text_field((string) $element['tags']['addr:housenumber'])
                    : '';

                if ('' === $house_number || strlen($house_number) > 20) {
                    continue;
                }

                $normalized = strtolower(remove_accents((string) preg_replace('/\s+/', '', $house_number)));
                if ('' !== $normalized) {
                    $house_numbers[$normalized] = $house_number;
                }
            }

            $house_numbers = array_values($house_numbers);
            usort($house_numbers, 'strnatcasecmp');
            set_transient($cache_key, $house_numbers, 12 * HOUR_IN_SECONDS);
        }

        $requested_numeric = (int) preg_replace('/\D+/', '', (string) $requested_number);
        if ($requested_numeric > 0) {
            usort($house_numbers, static function($left, $right) use ($requested_numeric) {
                $left_distance = abs(((int) preg_replace('/\D+/', '', (string) $left)) - $requested_numeric);
                $right_distance = abs(((int) preg_replace('/\D+/', '', (string) $right)) - $requested_numeric);

                return $left_distance === $right_distance
                    ? strnatcasecmp((string) $left, (string) $right)
                    : $left_distance <=> $right_distance;
            });
        }

        $house_numbers = array_slice($house_numbers, 0, 18);
        usort($house_numbers, 'strnatcasecmp');

        return $house_numbers;
    }

    private function request_street_geometry_data($strasse, $coordinates, $plz = '', $stadt = 'Hamburg') {
        if (
            '' === trim((string) $strasse)
            || !is_array($coordinates)
            || !isset($coordinates['lat'], $coordinates['lng'])
        ) {
            return false;
        }

        $latitude = (float) $coordinates['lat'];
        $longitude = (float) $coordinates['lng'];
        $street_candidates = $this->get_street_query_candidates($strasse);

        if (empty($street_candidates)) {
            return false;
        }

        /*
         * MAP GEOMETRY BASELINE - 3.2.60
         *
         * Keep this call ahead of the legacy local geometry branches. The public
         * map, editor preview, and PNG renderer must use one city-wide, paginated
         * street result. Do not restore a PLZ-only, single-result, or artificial
         * straight-line fallback here: that caused long streets to be truncated.
         */
        if (class_exists('FEU_Einsatz_Template_Helpers')) {
            $nominatim_geometry = FEU_Einsatz_Template_Helpers::resolve_nominatim_street_geometry(
                $strasse,
                $plz,
                $stadt
            );

            if ($nominatim_geometry) {
                return $nominatim_geometry;
            }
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
            $query = $this->build_street_geometry_overpass_query($query_spec['pattern'], $query_spec['radius'], false);

            if ('' === $query) {
                continue;
            }

            $query = str_replace(['{{LAT}}', '{{LNG}}'], [$latitude, $longitude], $query);
            $response = wp_safe_remote_post(
                self::OVERPASS_API_URL,
                array_merge(
                    $this->get_map_remote_request_args(16),
                    [
                        'body' => [
                            'data' => $query,
                        ],
                    ]
                )
            );
            $payload = $this->decode_map_json_response($response);

            if (empty($payload['elements']) || !is_array($payload['elements'])) {
                continue;
            }

            $geometry_payload = $this->build_map_geometry_payload_from_overpass_elements($payload['elements'], $coordinates);

            if ($geometry_payload) {
                $geometry_score = $this->get_map_geometry_payload_score($geometry_payload, $coordinates);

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
                $supplement_query = $this->build_street_geometry_overpass_query($exact_pattern, 8000, true);

                if ('' !== $supplement_query) {
                    $supplement_query = str_replace(['{{LAT}}', '{{LNG}}'], [$latitude, $longitude], $supplement_query);
                    $response = wp_safe_remote_post(
                        self::OVERPASS_API_URL,
                        array_merge(
                            $this->get_map_remote_request_args(16),
                            [
                                'body' => [
                                    'data' => $supplement_query,
                                ],
                            ]
                        )
                    );
                    $payload = $this->decode_map_json_response($response);

                    if (!empty($payload['elements']) && is_array($payload['elements'])) {
                        $supplement_payload = $this->build_map_geometry_payload_from_overpass_elements($payload['elements'], $coordinates);

                        if ($supplement_payload) {
                            $merged_payload = $this->merge_geometry_payloads($best_geometry_payload, $supplement_payload);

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

    private function request_focused_street_geometry_data($strasse, $coordinates) {
        $strasse = trim((string) $strasse);

        if (
            '' === $strasse
            || !is_array($coordinates)
            || !isset($coordinates['lat'], $coordinates['lng'])
            || !is_numeric($coordinates['lat'])
            || !is_numeric($coordinates['lng'])
        ) {
            return false;
        }

        $street_candidates = $this->get_street_query_candidates($strasse);
        $primary_candidate = !empty($street_candidates)
            ? (string) reset($street_candidates)
            : $strasse;
        $street_pattern = preg_quote($primary_candidate, '/');

        if ('' === $street_pattern) {
            return false;
        }

        $query = $this->build_street_geometry_overpass_query('^' . $street_pattern . '$', 8000, true);

        if ('' === $query) {
            return false;
        }

        $query = str_replace(
            ['{{LAT}}', '{{LNG}}'],
            [(float) $coordinates['lat'], (float) $coordinates['lng']],
            $query
        );

        $response = wp_safe_remote_post(
            self::OVERPASS_API_URL,
            array_merge(
                $this->get_map_remote_request_args(12),
                [
                    'body' => [
                        'data' => $query,
                    ],
                ]
            )
        );
        $payload = $this->decode_map_json_response($response);

        if (empty($payload['elements']) || !is_array($payload['elements'])) {
            return false;
        }

        return $this->build_map_geometry_payload_from_overpass_elements($payload['elements'], $coordinates);
    }

    private function append_report_extra_street_geometry($post_id, $geometry_payload, $plz, $stadt, $coordinates, $allow_remote = false) {
        $post_id = absint($post_id);
        $extra_streets = FEU_Einsatz_Template_Helpers::get_report_map_extra_streets($post_id);

        if (empty($extra_streets)) {
            return $geometry_payload;
        }

        $geometry_payload = is_array($geometry_payload) ? $geometry_payload : ['geometry' => [], 'center' => []];
        $geometry_payload['geometry'] = isset($geometry_payload['geometry']) && is_array($geometry_payload['geometry'])
            ? $geometry_payload['geometry']
            : [];

        foreach ($extra_streets as $extra_street) {
            $extra_payload = FEU_Einsatz_Street_Cache::get($extra_street, $plz, $stadt);

            if (
                !$extra_payload
                && $allow_remote
                && is_array($coordinates)
                && isset($coordinates['lat'], $coordinates['lng'])
                && is_numeric($coordinates['lat'])
                && is_numeric($coordinates['lng'])
            ) {
                $extra_payload = $this->request_street_geometry_data($extra_street, $coordinates, $plz, $stadt);
                if ($extra_payload) {
                    FEU_Einsatz_Street_Cache::set($extra_street, $plz, $stadt, $extra_payload);
                }
            }

            if (is_array($extra_payload) && !empty($extra_payload['geometry'])) {
                $geometry_payload['geometry'] = array_merge($geometry_payload['geometry'], (array) $extra_payload['geometry']);
            }
        }

        return $geometry_payload;
    }

    private function build_map_preview_generation_context($post_id, $strasse, $plz = '', $stadt = 'Hamburg', $geocoded_data = null, $options = []) {
        $options = wp_parse_args($options, [
            'allow_focused_geometry_refresh' => false,
            'allow_remote_geometry_prime' => false,
            'prefer_local_canvas' => false,
            'fast_tile_mode' => true,
        ]);

        $strasse = trim((string) $strasse);
        $plz = trim((string) $plz);
        $stadt = trim((string) $stadt);

        if ('' === $stadt) {
            $stadt = 'Hamburg';
        }

        $house_number = trim((string) get_post_meta($post_id, '_feu_einsatz_hausnummer', true));
        $location_mode = FEU_Einsatz_Template_Helpers::get_report_map_location_mode($post_id);
        $highlight_settings = FEU_Einsatz_Template_Helpers::get_report_street_highlight_settings($post_id);
        $requires_verified_house = 'address' === $location_mode
            && in_array($highlight_settings['mode'], ['length', 'radius'], true);
        $latitude = '';
        $longitude = '';

        if (
            is_array($geocoded_data)
            && isset($geocoded_data['lat'], $geocoded_data['lng'])
            && is_numeric($geocoded_data['lat'])
            && is_numeric($geocoded_data['lng'])
        ) {
            $requested_house_number = strtolower((string) preg_replace('/\s+/', '', $house_number));
            $resolved_house_number = strtolower((string) preg_replace('/\s+/', '', (string) ($geocoded_data['house_number'] ?? '')));
            $house_verified = '' !== $requested_house_number && $requested_house_number === $resolved_house_number;
            if (!$requires_verified_house || $house_verified) {
                $latitude = (string) $geocoded_data['lat'];
                $longitude = (string) $geocoded_data['lng'];
            }
            if ($house_verified || (!$requires_verified_house && '' === $requested_house_number)) {
                if ('address' === $location_mode) {
                    update_post_meta($post_id, '_feu_einsatz_latitude', $latitude);
                    update_post_meta($post_id, '_feu_einsatz_longitude', $longitude);
                    FEU_Einsatz_Template_Helpers::mark_report_address_coordinates(
                        $post_id,
                        $strasse,
                        $house_number,
                        $plz,
                        $stadt
                    );
                }
            }
        } else {
            if (!$requires_verified_house || ('' !== $house_number && !FEU_Einsatz_Template_Helpers::report_needs_precise_incident_anchor($post_id, $strasse, $plz, $stadt))) {
                $latitude = $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_latitude', true), 'lat');
                $longitude = $this->sanitize_coordinate_value((string) get_post_meta($post_id, '_feu_einsatz_longitude', true), 'lng');
            }
        }

        $geometry_payload = FEU_Einsatz_Street_Cache::get_post_cache($post_id);

        if (!$geometry_payload && '' !== $strasse) {
            $geometry_payload = FEU_Einsatz_Street_Cache::get($strasse, $plz, $stadt);

            if ($geometry_payload) {
                FEU_Einsatz_Street_Cache::set_post_cache($post_id, $geometry_payload);
            }
        }

        // For limited modes, use a coordinate verified against the stored
        // house number and enrich the cache around that exact address. Full
        // street mode intentionally keeps its established city-wide baseline.
        $highlight_mode = $highlight_settings['mode'];
        if (
            in_array($highlight_mode, ['length', 'radius'], true)
            && '' !== $house_number
            && 'address' === $location_mode
            && class_exists('FEU_Einsatz_Template_Helpers')
        ) {
            $primed_map_data = FEU_Einsatz_Template_Helpers::prime_public_map_data($post_id, $strasse, $plz, $stadt);

            if (!empty($primed_map_data['coordinates']['lat']) && !empty($primed_map_data['coordinates']['lng'])) {
                $latitude = (string) $primed_map_data['coordinates']['lat'];
                $longitude = (string) $primed_map_data['coordinates']['lng'];
            }

            if (!empty($primed_map_data['geometry'])) {
                $geometry_payload = [
                    'geometry' => $primed_map_data['geometry'],
                    'center' => !empty($primed_map_data['center']) ? $primed_map_data['center'] : [],
                ];
            }
        }

        if (
            !$geometry_payload
            && is_array($geocoded_data)
            && !empty($geocoded_data['geojson'])
        ) {
            $geometry_payload = $this->build_map_geometry_payload_from_geojson($geocoded_data['geojson']);
        }

        if (
            !$geometry_payload
            && !empty($options['allow_remote_geometry_prime'])
            && '' !== $strasse
            && is_numeric($latitude)
            && is_numeric($longitude)
        ) {
            $geometry_payload = $this->request_street_geometry_data($strasse, [
                'lat' => (float) $latitude,
                'lng' => (float) $longitude,
            ], $plz, $stadt);

            if ($geometry_payload) {
                FEU_Einsatz_Street_Cache::set($strasse, $plz, $stadt, $geometry_payload);
                FEU_Einsatz_Street_Cache::set_post_cache($post_id, $geometry_payload);
            }
        }

        if (
            !empty($options['allow_focused_geometry_refresh'])
            && '' !== $strasse
            && is_numeric($latitude)
            && is_numeric($longitude)
            && (
                !$geometry_payload
                || !$this->geometry_payload_has_pedestrian_segments($geometry_payload)
            )
        ) {
            $focused_geometry_payload = $this->request_focused_street_geometry_data($strasse, [
                'lat' => (float) $latitude,
                'lng' => (float) $longitude,
            ]);

            if ($focused_geometry_payload) {
                if ($geometry_payload) {
                    $geometry_payload = $this->merge_geometry_payloads($geometry_payload, $focused_geometry_payload) ?: $focused_geometry_payload;
                } else {
                    $geometry_payload = $focused_geometry_payload;
                }

                FEU_Einsatz_Street_Cache::set($strasse, $plz, $stadt, $geometry_payload);
                FEU_Einsatz_Street_Cache::set_post_cache($post_id, $geometry_payload);
            }
        }

        $coordinates = is_numeric($latitude) && is_numeric($longitude)
            ? ['lat' => (float) $latitude, 'lng' => (float) $longitude]
            : false;
        $geometry_payload = $this->append_report_extra_street_geometry(
            $post_id,
            $geometry_payload,
            $plz,
            $stadt,
            $coordinates,
            !empty($options['allow_remote_geometry_prime'])
        );

        $area_geometry = FEU_Einsatz_Template_Helpers::get_report_map_area_points($post_id);

        $can_render_radius_without_geometry = 'radius' === $highlight_mode;
        if (
            is_numeric($latitude)
            && is_numeric($longitude)
            && (
                (is_array($geometry_payload) && !empty($geometry_payload['geometry']))
                || $can_render_radius_without_geometry
                || !empty($area_geometry)
            )
        ) {
            if (!is_array($geometry_payload)) {
                $geometry_payload = [
                    'geometry' => [],
                    'center' => [(float) $latitude, (float) $longitude],
                ];
            }
            $highlight = FEU_Einsatz_Template_Helpers::apply_street_highlight_mode(
                $geometry_payload['geometry'] ?? [],
                (float) $latitude,
                (float) $longitude,
                $highlight_settings
            );
            $geometry_payload['geometry'] = $highlight['geometry'];
            $geometry_payload['highlight_mode'] = $highlight['mode'];
            $geometry_payload['highlight_radius_meters'] = $highlight['radius_meters'];
            $geometry_payload['highlight_latitude'] = (float) $latitude;
            $geometry_payload['highlight_longitude'] = (float) $longitude;
            $geometry_payload['area_geometry'] = $area_geometry;
        }

        return [
            'street' => $strasse,
            'plz' => $plz,
            'city' => $stadt,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'geometry_payload' => $geometry_payload,
            'prefer_local_canvas' => !empty($options['prefer_local_canvas']),
            'fast_tile_mode' => !empty($options['fast_tile_mode']),
            'skip_remote_geometry' => true,
            'allow_remote_geocode' => false,
        ];
    }
}
