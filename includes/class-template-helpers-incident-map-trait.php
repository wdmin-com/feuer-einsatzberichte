<?php
if (!defined('ABSPATH')) {
    exit;
}

/** Groups incident map trait methods for the template helper facade. */
trait FEU_Einsatz_Template_Helpers_Incident_Map_Trait {
    private static function get_map_segment_kind($highway) {
        $highway = sanitize_key((string) $highway);

        return in_array($highway, ['pedestrian', 'footway', 'path', 'steps', 'corridor', 'cycleway', 'track'], true)
            ? 'pedestrian'
            : 'road';
    }

    private static function normalize_map_geometry($geometry) {
        $normalized_geometry = [];

        foreach ((array) $geometry as $segment) {
            if (!is_array($segment)) {
                continue;
            }

            $points_source = isset($segment['points']) && is_array($segment['points'])
                ? $segment['points']
                : $segment;
            $normalized_points = [];

            foreach ($points_source as $point) {
                if (!is_array($point)) {
                    continue;
                }

                $lat = null;
                $lng = null;

                if (isset($point['lat'], $point['lng']) && is_numeric($point['lat']) && is_numeric($point['lng'])) {
                    $lat = (float) $point['lat'];
                    $lng = (float) $point['lng'];
                } elseif (isset($point['latitude'], $point['longitude']) && is_numeric($point['latitude']) && is_numeric($point['longitude'])) {
                    $lat = (float) $point['latitude'];
                    $lng = (float) $point['longitude'];
                } elseif (isset($point['lat'], $point['lon']) && is_numeric($point['lat']) && is_numeric($point['lon'])) {
                    $lat = (float) $point['lat'];
                    $lng = (float) $point['lon'];
                } elseif (isset($point[0], $point[1]) && is_numeric($point[0]) && is_numeric($point[1])) {
                    $lat = (float) $point[0];
                    $lng = (float) $point[1];
                }

                if (null === $lat || null === $lng) {
                    continue;
                }

                $normalized_points[] = [
                    'lat' => $lat,
                    'lng' => $lng,
                ];
            }

            if (count($normalized_points) < 2) {
                continue;
            }

            $highway = isset($segment['highway']) ? sanitize_key((string) $segment['highway']) : '';
            $kind = isset($segment['kind']) ? sanitize_key((string) $segment['kind']) : self::get_map_segment_kind($highway);

            $normalized_geometry[] = [
                'points' => $normalized_points,
                'highway' => $highway,
                'kind' => 'pedestrian' === $kind ? 'pedestrian' : 'road',
            ];
        }

        return $normalized_geometry;
    }

    /**
     * Returns the one map-highlight policy used by the editor, frontend and PNG renderer.
     * Keeping this here prevents a preview from promising a different result than the image.
     */
    public static function get_street_highlight_settings() {
        $mode = sanitize_key((string) get_option('feu_einsatz_street_highlight_mode', 'full'));

        if (!in_array($mode, ['full', 'length', 'radius'], true)) {
            $mode = 'full';
        }

        return [
            'mode' => $mode,
            'length_meters' => max(20, min(5000, absint(get_option('feu_einsatz_street_highlight_length_meters', 100)) ?: 100)),
            'radius_meters' => max(20, min(5000, absint(get_option('feu_einsatz_street_highlight_radius_meters', 100)) ?: 100)),
            'include_pedestrian' => 1 === (int) get_option('feu_einsatz_street_highlight_include_pedestrian', 1),
        ];
    }

    /**
     * Returns the effective highlight policy for one report.  An override is
     * intentionally opt-in: reports created before this setting retain the
     * global map behaviour byte-for-byte.
     */
    public static function get_report_street_highlight_settings($post_id = 0) {
        $settings = self::get_street_highlight_settings();
        $post_id = absint($post_id);
        $override = $post_id ? sanitize_key((string) get_post_meta($post_id, self::MAP_HIGHLIGHT_OVERRIDE_META, true)) : 'default';

        if (!in_array($override, ['full', 'length', 'radius'], true)) {
            $settings['override_mode'] = 'default';
            return $settings;
        }

        $settings['override_mode'] = $override;
        $settings['mode'] = $override;

        if ('length' === $override) {
            $value = absint(get_post_meta($post_id, self::MAP_HIGHLIGHT_LENGTH_META, true));
            if ($value > 0) {
                $settings['length_meters'] = max(20, min(5000, $value));
            }
        }

        if ('radius' === $override) {
            $value = absint(get_post_meta($post_id, self::MAP_HIGHLIGHT_RADIUS_META, true));
            if ($value > 0) {
                $settings['radius_meters'] = max(20, min(5000, $value));
            }
        }

        return $settings;
    }

    /**
     * Manual coordinates describe the incident itself and must never be
     * replaced by an address lookup in background map jobs.
     */
    public static function get_report_map_location_mode($post_id = 0) {
        return 'coordinates' === sanitize_key((string) get_post_meta(absint($post_id), self::MAP_LOCATION_MODE_META, true))
            ? 'coordinates'
            : 'address';
    }

    /**
     * Public map accuracy is deliberately separate from cookie consent. It
     * controls the incident data itself and never changes the editor view.
     */
    public static function normalize_report_map_public_precision($value) {
        $precision = sanitize_key((string) $value);

        return in_array($precision, ['exact', 'approx_100', 'approx_500', 'hidden'], true) ? $precision : 'exact';
    }

    public static function get_report_map_public_precision($post_id = 0) {
        return self::normalize_report_map_public_precision(
            get_post_meta(absint($post_id), self::MAP_PUBLIC_PRECISION_META, true)
        );
    }

    /**
     * Normalizes one additional street per line. Keeping this as a small,
     * bounded list prevents a report editor from accidentally turning one
     * preview into an unbounded series of OSM lookups.
     */
    public static function normalize_report_map_extra_streets($values) {
        $values = is_array($values) ? $values : preg_split('/[\r\n,;]+/', (string) $values);
        $streets = [];

        foreach ((array) $values as $street) {
            $street = self::strip_house_number_from_street(sanitize_text_field((string) $street));
            $key = strtolower(remove_accents($street));

            if ('' === $street || isset($streets[$key])) {
                continue;
            }

            $streets[$key] = $street;

            if (count($streets) >= 5) {
                break;
            }
        }

        return array_values($streets);
    }

    public static function get_report_map_extra_streets($post_id = 0) {
        return self::normalize_report_map_extra_streets(
            get_post_meta(absint($post_id), self::MAP_EXTRA_STREETS_META, true)
        );
    }

    /**
     * Accept only a simple Polygon ring. It is enough for an incident area,
     * can be rendered by Leaflet, SVG and GD, and keeps stored post meta
     * predictable. GeoJSON order is [longitude, latitude].
     */
    public static function normalize_report_map_area_geojson($value) {
        if (is_string($value)) {
            $value = json_decode(wp_unslash($value), true);
        }

        if (!is_array($value)) {
            return [];
        }

        if (isset($value['type'], $value['coordinates']) && 'Polygon' === (string) $value['type']) {
            $value = $value['coordinates'][0] ?? [];
        }

        $points = [];
        foreach ((array) $value as $point) {
            if (!is_array($point) || !isset($point[0], $point[1]) || !is_numeric($point[0]) || !is_numeric($point[1])) {
                continue;
            }

            $longitude = round((float) $point[0], 6);
            $latitude = round((float) $point[1], 6);
            if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
                continue;
            }

            $points[] = [$longitude, $latitude];
            if (count($points) >= 40) {
                break;
            }
        }

        if (count($points) < 3) {
            return [];
        }

        $first = $points[0];
        $last = $points[count($points) - 1];
        if ($first[0] !== $last[0] || $first[1] !== $last[1]) {
            $points[] = $first;
        }

        return [
            'type' => 'Polygon',
            'coordinates' => [$points],
        ];
    }

    public static function get_report_map_area_geojson($post_id = 0) {
        return self::normalize_report_map_area_geojson(
            get_post_meta(absint($post_id), self::MAP_AREA_GEOJSON_META, true)
        );
    }

    public static function get_report_map_area_points($post_id = 0) {
        $area = self::get_report_map_area_geojson($post_id);
        $ring = $area['coordinates'][0] ?? [];
        $points = [];

        foreach ((array) $ring as $point) {
            if (isset($point[0], $point[1]) && is_numeric($point[0]) && is_numeric($point[1])) {
                $points[] = ['lat' => (float) $point[1], 'lng' => (float) $point[0]];
            }
        }

        return $points;
    }

    public static function get_report_map_public_coordinates($post_id, $latitude, $longitude) {
        if (!is_numeric($latitude) || !is_numeric($longitude) || abs((float) $latitude) > 90 || abs((float) $longitude) > 180) {
            return false;
        }

        $precision = self::get_report_map_public_precision($post_id);
        if ('hidden' === $precision) {
            return false;
        }

        $meters = 'approx_500' === $precision ? 500 : ('approx_100' === $precision ? 100 : 0);
        if (!$meters) {
            return ['lat' => (float) $latitude, 'lng' => (float) $longitude, 'precision' => $precision, 'meters' => 0];
        }
        $latitude_step = $meters / 111320;
        $public_latitude = max(-90, min(90, round((float) $latitude / $latitude_step) * $latitude_step));
        // Derive both axes from the public cell. Using the original latitude
        // here encodes information about it in the published longitude.
        $longitude_step = min(360, $meters / max(1, 111320 * cos(deg2rad($public_latitude))));

        return [
            'lat' => round($public_latitude, 6),
            'lng' => round(max(-180, min(180, round((float) $longitude / $longitude_step) * $longitude_step)), 6),
            'precision' => $precision,
            'meters' => $meters,
        ];
    }

    /** Preserve the selected public shape while omitting the incident marker and anchor. */
    public static function get_public_map_highlight($post_id, $geometry, $latitude, $longitude, $settings = null) {
        if ('hidden' === self::get_report_map_public_precision($post_id)) {
            return false;
        }
        $settings = is_array($settings) ? $settings : self::get_report_street_highlight_settings($post_id);
        $highlight = self::apply_street_highlight_mode($geometry, $latitude, $longitude, $settings);
        if ('radius' === $highlight['mode']) {
            $coordinates = self::get_report_map_public_coordinates($post_id, $latitude, $longitude);
            if (!$coordinates) {
                return false;
            }
            return $highlight + ['latitude' => $coordinates['lat'], 'longitude' => $coordinates['lng']];
        }
        $highlight['geometry'] = self::normalize_map_geometry($highlight['geometry']);
        $latitudes = [];
        $longitudes = [];
        foreach ($highlight['geometry'] as $line) {
            foreach ($line['points'] as $point) {
                $latitudes[] = $point['lat'];
                $longitudes[] = $point['lng'];
            }
        }
        if (!$latitudes) {
            return false;
        }
        return $highlight + [
            'latitude' => (min($latitudes) + max($latitudes)) / 2,
            'longitude' => (min($longitudes) + max($longitudes)) / 2,
        ];
    }

    /**
     * A limited street segment and a radius are meaningful only around the
     * incident address - never around the centre of the entire street.
     *
     * The key records which street, house number, postcode and city the saved
     * coordinates belong to. Older reports have no key and are repaired once
     * when either limited highlighting mode is used.
     */
    public static function get_report_address_coordinates_key($street, $house_number = '', $plz = '', $city = 'Hamburg') {
        $street = self::strip_house_number_from_street($street);
        $house_number = trim((string) preg_replace('/\s+/', ' ', (string) $house_number));
        $plz = preg_replace('/\D+/', '', (string) $plz);
        $city = sanitize_title(remove_accents(trim((string) $city)));

        if ('' === $city) {
            $city = 'hamburg';
        }

        return hash('sha256', wp_json_encode([
            'street' => sanitize_title(remove_accents($street)),
            'house_number' => strtolower($house_number),
            'postcode' => $plz,
            'city' => $city,
        ]));
    }

    public static function mark_report_address_coordinates($post_id, $street, $house_number = '', $plz = '', $city = 'Hamburg') {
        $post_id = absint($post_id);

        if (!$post_id) {
            return;
        }

        update_post_meta(
            $post_id,
            self::ADDRESS_COORDINATES_META,
            self::get_report_address_coordinates_key($street, $house_number, $plz, $city)
        );
    }

    /**
     * Returns true only for the modes which must be centred on a house number.
     * Full-street rendering deliberately keeps its established resolver intact.
     */
    private static function uses_precise_incident_anchor($post_id = 0) {
        return 'address' === self::get_report_map_location_mode($post_id)
            && in_array(self::get_report_street_highlight_settings($post_id)['mode'], ['length', 'radius'], true);
    }

    public static function report_needs_precise_incident_anchor($post_id, $street, $plz = '', $city = 'Hamburg') {
        $post_id = absint($post_id);
        $house_number = trim((string) get_post_meta($post_id, '_feu_einsatz_hausnummer', true));

        if (!$post_id || 'coordinates' === self::get_report_map_location_mode($post_id) || '' === trim((string) $street) || '' === $house_number || !self::uses_precise_incident_anchor($post_id)) {
            return false;
        }

        $expected_key = self::get_report_address_coordinates_key($street, $house_number, $plz, $city);
        $saved_key = (string) get_post_meta($post_id, self::ADDRESS_COORDINATES_META, true);
        $latitude = get_post_meta($post_id, '_feu_einsatz_latitude', true);
        $longitude = get_post_meta($post_id, '_feu_einsatz_longitude', true);

        return $expected_key !== $saved_key || !is_numeric($latitude) || !is_numeric($longitude);
    }

    public static function report_has_unverified_map_anchor($post_id) {
        $post_id = absint($post_id);
        if (!$post_id || !self::uses_precise_incident_anchor($post_id)) {
            return false;
        }
        $street = trim((string) get_post_meta($post_id, '_feu_einsatz_strasse', true));
        $house_number = trim((string) get_post_meta($post_id, '_feu_einsatz_hausnummer', true));
        if ('' === $street || '' === $house_number) {
            return true;
        }
        return self::report_needs_precise_incident_anchor(
            $post_id,
            $street,
            (string) get_post_meta($post_id, '_feu_einsatz_plz', true),
            (string) get_post_meta($post_id, '_feu_einsatz_stadt', true)
        );
    }

    private static function normalize_house_number_for_match($value) {
        return strtolower((string) preg_replace('/\s+/', '', trim((string) $value)));
    }

    /**
     * Resolves coordinates for the real event address. A result is only allowed
     * to replace an existing anchor for a house number if Nominatim confirms the
     * same house number in its address details.
     */
    public static function get_report_incident_coordinates($post_id, $street, $plz = '', $city = 'Hamburg', $require_precise_anchor = false) {
        $post_id = absint($post_id);
        $house_number = trim((string) get_post_meta($post_id, '_feu_einsatz_hausnummer', true));
        $latitude = get_post_meta($post_id, '_feu_einsatz_latitude', true);
        $longitude = get_post_meta($post_id, '_feu_einsatz_longitude', true);
        $stored_coordinates = is_numeric($latitude) && is_numeric($longitude)
            ? ['lat' => (float) $latitude, 'lng' => (float) $longitude]
            : false;

        if ('coordinates' === self::get_report_map_location_mode($post_id)) {
            return $stored_coordinates;
        }
        if (self::uses_precise_incident_anchor($post_id) && '' === $house_number) {
            return false;
        }
        if (self::uses_precise_incident_anchor($post_id) && '' === trim((string) $street)) {
            return false;
        }
        // Limited modes must never reuse an old road-centre coordinate, even
        // when a caller forgets to request a precise anchor explicitly.
        $require_precise_anchor = $require_precise_anchor || self::uses_precise_incident_anchor($post_id);
        $needs_exact_lookup = !$stored_coordinates
            || ($require_precise_anchor && self::report_needs_precise_incident_anchor($post_id, $street, $plz, $city));

        if (!$needs_exact_lookup) {
            return $stored_coordinates;
        }

        $geocoded_data = self::request_geocoded_address_data($street, $plz, $city, $house_number);

        if (!$geocoded_data) {
            return $require_precise_anchor ? false : $stored_coordinates;
        }

        $requested_house_number = self::normalize_house_number_for_match($house_number);
        $resolved_house_number = self::normalize_house_number_for_match($geocoded_data['house_number'] ?? '');
        $is_verified_house = '' === $requested_house_number || $requested_house_number === $resolved_house_number;

        if (!$is_verified_house) {
            return $require_precise_anchor ? false : $stored_coordinates;
        }

        update_post_meta($post_id, '_feu_einsatz_latitude', (string) $geocoded_data['lat']);
        update_post_meta($post_id, '_feu_einsatz_longitude', (string) $geocoded_data['lng']);

        if (!empty($geocoded_data['display_name'])) {
            update_post_meta($post_id, '_feu_einsatz_display_address', $geocoded_data['display_name']);
        }

        self::mark_report_address_coordinates($post_id, $street, $house_number, $plz, $city);

        return [
            'lat' => (float) $geocoded_data['lat'],
            'lng' => (float) $geocoded_data['lng'],
        ];
    }

    private static function map_distance_meters(array $a, array $b) {
        $earth_radius = 6371000;
        $lat_delta = deg2rad($b['lat'] - $a['lat']);
        $lng_delta = deg2rad($b['lng'] - $a['lng']);
        $h = sin($lat_delta / 2) * sin($lat_delta / 2)
            + cos(deg2rad($a['lat'])) * cos(deg2rad($b['lat'])) * sin($lng_delta / 2) * sin($lng_delta / 2);

        return 2 * $earth_radius * atan2(sqrt($h), sqrt(max(0, 1 - $h)));
    }

    private static function closest_point_on_map_segment(array $point, array $a, array $b) {
        $latitude_scale = 111320;
        $longitude_scale = max(1, $latitude_scale * cos(deg2rad($point['lat'])));
        $ax = ($a['lng'] - $point['lng']) * $longitude_scale;
        $ay = ($a['lat'] - $point['lat']) * $latitude_scale;
        $bx = ($b['lng'] - $point['lng']) * $longitude_scale;
        $by = ($b['lat'] - $point['lat']) * $latitude_scale;
        $dx = $bx - $ax;
        $dy = $by - $ay;
        $denominator = ($dx * $dx) + ($dy * $dy);
        $ratio = $denominator > 0 ? max(0, min(1, - (($ax * $dx) + ($ay * $dy)) / $denominator)) : 0;

        return [
            'ratio' => $ratio,
            'point' => [
                'lat' => $a['lat'] + (($b['lat'] - $a['lat']) * $ratio),
                'lng' => $a['lng'] + (($b['lng'] - $a['lng']) * $ratio),
            ],
        ];
    }

    /**
     * A city-wide street record can be complete in total but still miss the
     * branch nearest to a particular house. Limited modes must detect that
     * situation before cropping, otherwise their marker appears at a remote
     * (often visually central) part of the street.
     */
    private static function get_geometry_distance_to_incident($geometry, array $origin) {
        $closest_distance = null;

        foreach (self::normalize_map_geometry($geometry) as $line) {
            foreach ($line['points'] as $index => $point) {
                if (!isset($line['points'][$index + 1])) {
                    continue;
                }

                $candidate = self::closest_point_on_map_segment($origin, $point, $line['points'][$index + 1]);
                $distance = self::map_distance_meters($origin, $candidate['point']);

                if (null === $closest_distance || $distance < $closest_distance) {
                    $closest_distance = $distance;
                }
            }
        }

        return $closest_distance;
    }

    /** A street cache can contain only the branch around an older report. */
    public static function is_map_geometry_near_coordinates($geometry, $latitude, $longitude, $maximum_meters = 150) {
        if (!is_numeric($latitude) || !is_numeric($longitude)) {
            return false;
        }

        $distance = self::get_geometry_distance_to_incident($geometry, [
            'lat' => (float) $latitude,
            'lng' => (float) $longitude,
        ]);

        return null !== $distance && $distance <= max(0, (float) $maximum_meters);
    }

    private static function needs_incident_anchor_geometry($geometry, array $coordinates, $post_id = 0) {
        if (!self::uses_precise_incident_anchor($post_id)) {
            return false;
        }

        $distance = self::get_geometry_distance_to_incident($geometry, $coordinates);

        // An address can legitimately sit several metres away from a road
        // centreline. Above 150 m, however, crop/radius would describe a
        // different part of the street and must be enriched around the house.
        return null === $distance || $distance > 150;
    }

    private static function interpolate_map_point(array $a, array $b, $ratio) {
        $ratio = max(0, min(1, (float) $ratio));

        return [
            'lat' => $a['lat'] + (($b['lat'] - $a['lat']) * $ratio),
            'lng' => $a['lng'] + (($b['lng'] - $a['lng']) * $ratio),
        ];
    }

    /**
     * Finds the point at which a real map segment enters or leaves a radius.
     * A binary search is used instead of drawing a straight substitute route.
     */
    private static function get_map_radius_boundary_point(array $origin, array $a, array $b, $radius, $a_is_inside) {
        $low = 0.0;
        $high = 1.0;

        for ($iteration = 0; $iteration < 20; $iteration++) {
            $middle = ($low + $high) / 2;
            $candidate = self::interpolate_map_point($a, $b, $middle);
            $is_inside = self::map_distance_meters($origin, $candidate) <= $radius;

            if ($is_inside === $a_is_inside) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        return self::interpolate_map_point($a, $b, ($low + $high) / 2);
    }

    /**
     * Returns real polyline fragments that fall inside the configured radius.
     * In particular, this retains a line that crosses the circle even if its
     * OSM nodes themselves happen to sit just outside the circle.
     */
    private static function clip_map_line_to_radius(array $line, array $origin, $radius) {
        $points = isset($line['points']) && is_array($line['points']) ? $line['points'] : [];

        if (count($points) < 2) {
            return [];
        }

        $fragments = [];
        $current = [];

        for ($index = 0, $count = count($points) - 1; $index < $count; $index++) {
            $a = $points[$index];
            $b = $points[$index + 1];
            $a_inside = self::map_distance_meters($origin, $a) <= $radius;
            $b_inside = self::map_distance_meters($origin, $b) <= $radius;

            if ($a_inside && $b_inside) {
                if (empty($current)) {
                    $current[] = $a;
                }
                $current[] = $b;
                continue;
            }

            if ($a_inside) {
                if (empty($current)) {
                    $current[] = $a;
                }
                $current[] = self::get_map_radius_boundary_point($origin, $a, $b, $radius, true);
                if (count($current) > 1) {
                    $fragment = $line;
                    $fragment['points'] = self::normalize_segment_points($current);
                    if (count($fragment['points']) > 1) {
                        $fragments[] = $fragment;
                    }
                }
                $current = [];
                continue;
            }

            if ($b_inside) {
                $current = [self::get_map_radius_boundary_point($origin, $a, $b, $radius, false), $b];
                continue;
            }

            // Both endpoints can be outside while a curved/long OSM segment
            // still crosses the radius. Keep precisely that interior part.
            $nearest = self::closest_point_on_map_segment($origin, $a, $b);
            if (self::map_distance_meters($origin, $nearest['point']) < $radius) {
                $entry = self::get_map_radius_boundary_point($origin, $a, $nearest['point'], $radius, false);
                $exit = self::get_map_radius_boundary_point($origin, $nearest['point'], $b, $radius, true);
                $fragment = $line;
                $fragment['points'] = self::normalize_segment_points([$entry, $exit]);
                if (count($fragment['points']) > 1) {
                    $fragments[] = $fragment;
                }
            }
        }

        if (count($current) > 1) {
            $fragment = $line;
            $fragment['points'] = self::normalize_segment_points($current);
            if (count($fragment['points']) > 1) {
                $fragments[] = $fragment;
            }
        }

        return $fragments;
    }

    /**
     * Crops a complete polyline around the nearest point, consuming distance
     * on both sides of the address. The former implementation looked only at
     * the one OSM edge under the address, so a 100 m setting could collapse to
     * a few metres whenever that edge had many shape points.
     */
    private static function crop_map_line_around_point(array $line, $segment_index, $ratio, $requested_length) {
        $points = isset($line['points']) && is_array($line['points']) ? $line['points'] : [];

        if (!isset($points[$segment_index], $points[$segment_index + 1])) {
            return $line;
        }

        $anchor = self::interpolate_map_point($points[$segment_index], $points[$segment_index + 1], $ratio);
        $remaining = max(10, (float) $requested_length / 2);
        $backward = [$anchor];
        $current = $anchor;

        for ($index = $segment_index; $index >= 0 && $remaining > 0; $index--) {
            $target = $points[$index];
            $distance = self::map_distance_meters($current, $target);

            if ($distance <= $remaining) {
                $backward[] = $target;
                $remaining -= $distance;
                $current = $target;
                continue;
            }

            $backward[] = self::interpolate_map_point($current, $target, $remaining / max(1, $distance));
            break;
        }

        $remaining = max(10, (float) $requested_length / 2);
        $forward = [$anchor];
        $current = $anchor;

        for ($index = $segment_index + 1, $count = count($points); $index < $count && $remaining > 0; $index++) {
            $target = $points[$index];
            $distance = self::map_distance_meters($current, $target);

            if ($distance <= $remaining) {
                $forward[] = $target;
                $remaining -= $distance;
                $current = $target;
                continue;
            }

            $forward[] = self::interpolate_map_point($current, $target, $remaining / max(1, $distance));
            break;
        }

        $line['points'] = self::normalize_segment_points(array_merge(array_reverse($backward), array_slice($forward, 1)));

        return $line;
    }

    /**
     * Crops the segment nearest to the address. If it is shorter than the requested
     * length it is intentionally retained whole: inventing a straight extension would
     * put an incident on a street where no geometry exists.
     *
     * Coordinate-format invariant: normalize_map_geometry() yields associative
     * lat/lng points. Any crop or filter added here must preserve that format (or
     * normalize it explicitly); accepting only numeric [lat, lng] pairs makes the
     * "length" mode silently return an empty street. Radius is deliberately a
     * circle-only presentation and never returns a highlighted street line.
     */
    public static function apply_street_highlight_mode($geometry, $latitude, $longitude, $settings = null) {
        $settings = is_array($settings) ? array_merge(self::get_street_highlight_settings(), $settings) : self::get_street_highlight_settings();
        $mode = in_array($settings['mode'], ['full', 'length', 'radius'], true) ? $settings['mode'] : 'full';

        // A radius describes an area around the incident point, not an
        // additionally highlighted road. Returning no line here is the single
        // source of truth for public maps, editor previews and generated images.
        if ('radius' === $mode) {
            return [
                'geometry' => [],
                'mode' => 'radius',
                'radius_meters' => is_numeric($latitude) && is_numeric($longitude)
                    ? max(20, min(5000, absint($settings['radius_meters'])))
                    : 0,
            ];
        }

        $lines = self::normalize_map_geometry($geometry);
        if (empty($settings['include_pedestrian'])) {
            $lines = array_values(array_filter($lines, static function($line) {
                return 'pedestrian' !== ($line['kind'] ?? 'road');
            }));
        }

        if (empty($lines) || !is_numeric($latitude) || !is_numeric($longitude) || 'full' === $mode) {
            // A coordinate is enough to show the radius circle. This is
            // important while a report is still fetching its street geometry:
            // the map must not degrade to the "not available" placeholder.
            return ['geometry' => $lines, 'mode' => $mode, 'radius_meters' => 0];
        }

        $origin = ['lat' => (float) $latitude, 'lng' => (float) $longitude];

        $closest = null;
        foreach ($lines as $line_index => $line) {
            foreach ($line['points'] as $point_index => $point) {
                if (!isset($line['points'][$point_index + 1])) {
                    continue;
                }
                $candidate = self::closest_point_on_map_segment($origin, $point, $line['points'][$point_index + 1]);
                $distance = self::map_distance_meters($origin, $candidate['point']);
                if (null === $closest || $distance < $closest['distance']) {
                    $closest = ['line' => $line_index, 'segment' => $point_index, 'ratio' => $candidate['ratio'], 'distance' => $distance];
                }
            }
        }

        if (null === $closest) {
            return ['geometry' => $lines, 'mode' => 'length', 'radius_meters' => 0];
        }

        $requested_length = max(20, min(5000, absint($settings['length_meters'])));
        $line = self::crop_map_line_around_point(
            $lines[$closest['line']],
            $closest['segment'],
            $closest['ratio'],
            $requested_length
        );

        return ['geometry' => [$line], 'mode' => 'length', 'radius_meters' => 0];
    }
}
