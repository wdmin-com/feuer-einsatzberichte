<?php
if (!defined('ABSPATH')) {
    exit;
}

/** Groups local map markup trait methods for the template helper facade. */
trait FEU_Einsatz_Template_Helpers_Local_Map_Markup_Trait {
    /** Select a label rectangle clear of the complete projected street. */
    public static function choose_map_label_position(array $lines, $width, $height, $box_width, $box_height, array $origin): array {
        $half_width = $box_width / 2;
        $half_height = $box_height / 2;
        $candidates = [];
        $add = static function ($x, $y) use (&$candidates, $width, $height, $half_width, $half_height) {
            $candidates[] = ['x' => max(24 + $half_width, min($width - 24 - $half_width, $x)), 'y' => max(24 + $half_height, min($height - 24 - $half_height, $y))];
        };
        foreach ([[0, -1], [0, 1], [-1, 0], [1, 0], [-1, -1], [1, -1], [-1, 1], [1, 1]] as [$dx, $dy]) {
            $add($origin['x'] + $dx * ($half_width + 24), $origin['y'] + $dy * ($half_height + 24));
        }
        for ($y = 24 + $half_height; $y <= $height - 24 - $half_height; $y += 32) {
            for ($x = 24 + $half_width; $x <= $width - 24 - $half_width; $x += 40) { $add($x, $y); }
        }
        $intersects = static function ($a, $b, $rect): bool {
            $start = 0; $end = 1;
            foreach (['x', 'y'] as $axis) {
                $delta = $b[$axis] - $a[$axis];
                $lo = 'x' === $axis ? $rect[0] : $rect[1];
                $hi = 'x' === $axis ? $rect[2] : $rect[3];
                if (abs($delta) < 0.00001) { if ($a[$axis] < $lo || $a[$axis] > $hi) { return false; } }
                else {
                    $t1 = ($lo - $a[$axis]) / $delta; $t2 = ($hi - $a[$axis]) / $delta;
                    $start = max($start, min($t1, $t2)); $end = min($end, max($t1, $t2));
                    if ($start > $end) { return false; }
                }
            }
            return true;
        };
        $best = $origin + ['hits' => PHP_INT_MAX, 'score' => INF];
        foreach ($candidates as $point) {
            $rect = [$point['x'] - $half_width - 10, $point['y'] - $half_height - 10, $point['x'] + $half_width + 10, $point['y'] + $half_height + 10];
            $hits = 0;
            foreach ($lines as $line) {
                $points = $line['points'] ?? $line;
                for ($i = 1; $i < count($points); $i++) { if ($intersects($points[$i - 1], $points[$i], $rect)) { $hits++; } }
            }
            $score = $hits * 100000000 + ($point['x'] - $origin['x']) ** 2 + ($point['y'] - $origin['y']) ** 2;
            if ($score < $best['score']) { $best = $point + ['hits' => $hits, 'score' => $score]; }
        }
        return $best;
    }

    public static function build_local_map_preview_markup($args = []) {
        $args = wp_parse_args($args, [
            'latitude' => null,
            'longitude' => null,
            'center' => [],
            'geometry' => [],
            'area_geometry' => [],
            'address' => '',
            'height' => 500,
            'station' => false,
            'show_station' => false,
            'line_color' => '',
            'line_width' => 0,
            'font_stack' => '',
            'heading_text' => '',
            'preview_mode' => 'full',
            'highlight_mode' => 'full',
            'highlight_radius_meters' => 0,
            'show_marker' => true,
        ]);

        $width = 1200;
        $height = max(320, min(680, absint($args['height']) ?: 500));
        $geometry_lines = 'radius' === $args['highlight_mode'] ? [] : self::normalize_map_geometry($args['geometry']);
        $area_points = [];
        foreach ((array) $args['area_geometry'] as $area_point) {
            $area_lat = is_array($area_point) && isset($area_point['lat']) ? $area_point['lat'] : (is_array($area_point) ? ($area_point[0] ?? null) : null);
            $area_lng = is_array($area_point) && isset($area_point['lng']) ? $area_point['lng'] : (is_array($area_point) ? ($area_point[1] ?? null) : null);
            if (is_numeric($area_lat) && is_numeric($area_lng)) {
                $area_points[] = ['lat' => (float) $area_lat, 'lng' => (float) $area_lng];
            }
        }
        $show_station = !empty($args['show_station']);
        $station = $show_station
            ? (is_array($args['station']) ? $args['station'] : self::get_station_feature_from_settings())
            : false;
        $line_color = sanitize_hex_color((string) $args['line_color']);
        $line_color = $line_color ? strtolower($line_color) : sanitize_hex_color((string) get_option('feu_einsatz_map_preview_highlight_color', '#d92d20'));
        $line_color = $line_color ? strtolower($line_color) : '#d92d20';
        $line_width = max(3, min(18, absint($args['line_width']) ?: absint(get_option('feu_einsatz_map_preview_stroke_width', 8))));
        $pedestrian_line_width = max(2, $line_width - 3);
        $road_glow_width = $line_width + 4;
        $pedestrian_glow_width = $pedestrian_line_width + 3;
        $font_stack = trim((string) $args['font_stack']);
        if ('' === $font_stack) {
            $font_stack = '"Segoe UI", Arial, sans-serif';
        }
        $heading_text = trim(sanitize_text_field((string) $args['heading_text']));
        if ('' === $heading_text) {
            $heading_text = trim((string) get_option('feu_einsatz_map_preview_heading_text', ''));
        }
        if ('' === $heading_text) {
            $heading_text = __('Einsatzort', 'feuer-einsatzberichte');
        }
        $preview_mode = 'minimal' === $args['preview_mode'] ? 'minimal' : 'full';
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

        $all_points = [];

        foreach ($geometry_lines as $segment) {
            foreach ($segment['points'] as $point) {
                $all_points[] = $point;
            }
        }

        foreach ($area_points as $area_point) {
            $all_points[] = $area_point;
        }

        if (null !== $marker) {
            $all_points[] = $marker;

            if ('radius' === $args['highlight_mode'] && absint($args['highlight_radius_meters']) > 0) {
                $radius_degrees = absint($args['highlight_radius_meters']) / 111320;
                $radius_longitude_degrees = absint($args['highlight_radius_meters']) / max(1, 111320 * cos(deg2rad($marker['lat'])));
                $all_points[] = ['lat' => $marker['lat'] + $radius_degrees, 'lng' => $marker['lng']];
                $all_points[] = ['lat' => $marker['lat'] - $radius_degrees, 'lng' => $marker['lng']];
                $all_points[] = ['lat' => $marker['lat'], 'lng' => $marker['lng'] + $radius_longitude_degrees];
                $all_points[] = ['lat' => $marker['lat'], 'lng' => $marker['lng'] - $radius_longitude_degrees];
            }
        }

        if (
            is_array($station)
            && isset($station['latitude'], $station['longitude'])
            && is_numeric($station['latitude'])
            && is_numeric($station['longitude'])
        ) {
            $all_points[] = [
                'lat' => (float) $station['latitude'],
                'lng' => (float) $station['longitude'],
            ];
        }

        if (empty($all_points)) {
            return '';
        }

        $min_lat = min(array_column($all_points, 'lat'));
        $max_lat = max(array_column($all_points, 'lat'));
        $min_lng = min(array_column($all_points, 'lng'));
        $max_lng = max(array_column($all_points, 'lng'));
        $lat_range = max($max_lat - $min_lat, 0.008);
        $lng_range = max($max_lng - $min_lng, 0.008);
        $min_lat -= max(0.0025, $lat_range * 0.16);
        $max_lat += max(0.0025, $lat_range * 0.16);
        $min_lng -= max(0.0025, $lng_range * 0.16);
        $max_lng += max(0.0025, $lng_range * 0.16);
        $lat_range = max($max_lat - $min_lat, 0.008);
        $lng_range = max($max_lng - $min_lng, 0.008);

        $project_point = static function(array $point) use ($min_lat, $max_lat, $min_lng, $lng_range, $lat_range, $width, $height) {
            $x = 76 + ((($point['lng'] - $min_lng) / $lng_range) * ($width - 152));
            $y = 76 + ((($max_lat - $point['lat']) / $lat_range) * ($height - 152));

            return [
                'x' => round($x, 2),
                'y' => round($y, 2),
            ];
        };

        $grid_markup = [];

        for ($column = 1; $column <= 5; $column++) {
            $x = round(($width / 6) * $column, 2);
            $grid_markup[] = '<line x1="' . esc_attr($x) . '" y1="0" x2="' . esc_attr($x) . '" y2="' . esc_attr($height) . '" stroke="#0f172a" stroke-opacity="0.10" stroke-width="1" />';
        }

        for ($row = 1; $row <= 4; $row++) {
            $y = round(($height / 5) * $row, 2);
            $grid_markup[] = '<line x1="0" y1="' . esc_attr($y) . '" x2="' . esc_attr($width) . '" y2="' . esc_attr($y) . '" stroke="#0f172a" stroke-opacity="0.10" stroke-width="1" />';
        }

        $context_markup = [];

        if ('minimal' === $preview_mode) {
            $context_roads = [
                ['path' => 'M 124 214 L 1088 214', 'halo' => 10, 'stroke' => 5],
                ['path' => 'M 188 468 Q 438 438 700 462 T 1048 432', 'halo' => 10, 'stroke' => 5],
                ['path' => 'M 944 96 L 944 560', 'halo' => 10, 'stroke' => 5],
            ];

            foreach ($context_roads as $road_definition) {
                $road_path = isset($road_definition['path']) ? (string) $road_definition['path'] : '';
                $halo_width = isset($road_definition['halo']) ? max(6, (int) $road_definition['halo']) : 10;
                $stroke_width = isset($road_definition['stroke']) ? max(3, (int) $road_definition['stroke']) : 5;

                if ('' === $road_path) {
                    continue;
                }

                $context_markup[] = '<path d="' . esc_attr($road_path) . '" fill="none" stroke="#ffffff" stroke-width="' . esc_attr((string) $halo_width) . '" stroke-linecap="round" stroke-linejoin="round" stroke-opacity="0.82" />';
                $context_markup[] = '<path d="' . esc_attr($road_path) . '" fill="none" stroke="#d4dfeb" stroke-width="' . esc_attr((string) $stroke_width) . '" stroke-linecap="round" stroke-linejoin="round" stroke-opacity="0.96" />';
            }
        }

        $street_halo_markup = [];
        $street_line_markup = [];
        $area_markup = '';
        $radius_markup = '';
        $radius_label_markup = '';

        if (count($area_points) >= 3) {
            $polygon_points = [];
            foreach ($area_points as $area_point) {
                $projected = $project_point($area_point);
                $polygon_points[] = $projected['x'] . ',' . $projected['y'];
            }
            $area_markup = '<polygon points="' . esc_attr(implode(' ', $polygon_points)) . '" fill="' . esc_attr($line_color) . '" fill-opacity="0.16" stroke="' . esc_attr($line_color) . '" stroke-width="3" stroke-opacity="0.94" stroke-linejoin="round" />';
        }

        if (null !== $marker && 'radius' === $args['highlight_mode'] && absint($args['highlight_radius_meters']) > 0) {
            $marker_screen = $project_point($marker);
            $radius_meters = absint($args['highlight_radius_meters']);
            $edge_screen_y = $project_point(['lat' => $marker['lat'] + ($radius_meters / 111320), 'lng' => $marker['lng']]);
            $edge_screen_x = $project_point(['lat' => $marker['lat'], 'lng' => $marker['lng'] + ($radius_meters / max(1, 111320 * cos(deg2rad($marker['lat']))))]);
            $radius_px_y = max(8, abs($edge_screen_y['y'] - $marker_screen['y']));
            $radius_px_x = max(8, abs($edge_screen_x['x'] - $marker_screen['x']));
            $radius_markup = '<ellipse cx="' . esc_attr($marker_screen['x']) . '" cy="' . esc_attr($marker_screen['y']) . '" rx="' . esc_attr($radius_px_x) . '" ry="' . esc_attr($radius_px_y) . '" fill="' . esc_attr($line_color) . '" fill-opacity="0.18" stroke="' . esc_attr($line_color) . '" stroke-width="3" stroke-opacity="0.92" />';
            $label_text = self::get_incident_location_label();
            $label_width = min(600, max(148, (function_exists('mb_strlen') ? mb_strlen($label_text) : strlen($label_text)) * 10 + 32));
            $label_left = max(24, min($width - $label_width - 24, (int) round($marker_screen['x'] - ($label_width / 2))));
            $label_top = max(24, min($height - 80, (int) round($marker_screen['y'] - $radius_px_y - 54)));
            $radius_label_markup = '<rect x="' . esc_attr($label_left) . '" y="' . esc_attr($label_top) . '" width="' . esc_attr($label_width) . '" height="38" rx="0" fill="' . esc_attr($line_color) . '" fill-opacity="0.94" />'
                . '<text x="' . esc_attr($label_left + ($label_width / 2)) . '" y="' . esc_attr($label_top + 25) . '" fill="#ffffff" font-size="17" font-weight="700" text-anchor="middle">' . esc_html($label_text) . '</text>';
        }

        foreach ($geometry_lines as $segment) {
            $commands = [];

            foreach ($segment['points'] as $index => $point) {
                $projected = $project_point($point);
                $commands[] = (0 === $index ? 'M' : 'L') . $projected['x'] . ' ' . $projected['y'];
            }

            if (!empty($commands)) {
                $path = esc_attr(implode(' ', $commands));
                $is_pedestrian = 'pedestrian' === $segment['kind'];
                $street_halo_markup[] = '<path d="' . $path . '" fill="none" stroke="#ffffff" stroke-width="' . ($is_pedestrian ? $pedestrian_glow_width : $road_glow_width) . '" stroke-linecap="round" stroke-linejoin="round" stroke-opacity="0.72" vector-effect="non-scaling-stroke" />';
                $street_line_markup[] = '<path d="' . $path . '" fill="none" stroke="' . ($is_pedestrian ? '#d97706' : esc_attr($line_color)) . '" stroke-width="' . ($is_pedestrian ? $pedestrian_line_width : $line_width) . '" stroke-linecap="round" stroke-linejoin="round" stroke-opacity="0.96" vector-effect="non-scaling-stroke"' . ($is_pedestrian ? ' stroke-dasharray="18 12"' : '') . ' />';
            }
        }

        $coordinates_label = '';

        if (null !== $marker && !empty($args['show_marker'])) {
            $coordinates_label = number_format($marker['lat'], 6, '.', '') . ', ' . number_format($marker['lng'], 6, '.', '');
        }

        $address_label = trim(sanitize_text_field((string) $args['address']));
        if ('' === $address_label && !empty($station['address'])) {
            $address_label = trim((string) $station['address']);
        }
        $address_label = '' !== $address_label
            ? wp_html_excerpt($address_label, 68, '...')
            : __('Lokale Einsatzkarte', 'feuer-einsatzberichte');

        $pattern_id = wp_unique_id('feu-einsatz-map-pattern-');
        $title = esc_html($heading_text);
        $card_height = '' !== $coordinates_label ? 88 : 64;
        $footer_markup = '';
        $attribution_markup = '<rect x="' . esc_attr($width - 418) . '" y="' . esc_attr($height - 52) . '" width="392" height="28" rx="14" fill="#ffffff" fill-opacity="0.92" stroke="#0f172a" stroke-opacity="0.14" />' .
            '<text x="' . esc_attr($width - 44) . '" y="' . esc_attr($height - 31) . '" fill="#334155" font-size="16" font-weight="700" text-anchor="end">Leaflet | &copy; OpenStreetMap contributors</text>';
        $station_markup = '';
        $marker_markup = '';
        $incident_label_markup = '';
        $minimal_badge_markup = '';
        $minimal_panel_markup = '';
        $minimal_attribution_markup = '';
        $minimal_panel_width = max(320, min(420, (int) round($width * 0.34)));

        if ('full' !== $preview_mode) {
            $attribution_markup = '';
        }

        if ('full' === $preview_mode && '' !== $coordinates_label) {
            $footer_y = $height - 58;
            $footer_markup =
                '<rect x="36" y="' . esc_attr($footer_y) . '" width="286" height="42" rx="16" fill="#ffffff" fill-opacity="0.92" stroke="#0f172a" stroke-opacity="0.12" />' .
                '<text x="58" y="' . esc_attr($footer_y + 26) . '" fill="#0a4b78" font-size="18" font-weight="600">' . esc_html($coordinates_label) . '</text>';
        }

        if (null !== $marker) {
            $projected_marker = $project_point($marker);
            $outer_radius = 'minimal' === $preview_mode ? 15 : 18;
            $inner_radius = 'minimal' === $preview_mode ? 7 : 8;
            $marker_markup = empty($args['show_marker']) ? '' :
                '<circle cx="' . esc_attr($projected_marker['x']) . '" cy="' . esc_attr($projected_marker['y']) . '" r="' . esc_attr((string) $outer_radius) . '" fill="#ffffff" fill-opacity="0.92" stroke="#0f172a" stroke-opacity="0.16" stroke-width="2" />' .
                '<circle cx="' . esc_attr($projected_marker['x']) . '" cy="' . esc_attr($projected_marker['y']) . '" r="' . esc_attr((string) $inner_radius) . '" fill="' . esc_attr($line_color) . '" />';

            if ('full' === $preview_mode && 'radius' !== $args['highlight_mode']) {
                $incident_label = self::get_incident_location_label();
                $incident_label_width = min(600, max(148, (function_exists('mb_strlen') ? mb_strlen($incident_label) : strlen($incident_label)) * 10 + 32));
                $incident_label_left = (int) round($projected_marker['x'] + 24);
                if ($incident_label_left + $incident_label_width > $width - 24) {
                    $incident_label_left = (int) round($projected_marker['x'] - $incident_label_width - 24);
                }
                $incident_label_left = max(24, min($width - $incident_label_width - 24, $incident_label_left));
                $incident_label_top = max(24, min($height - 64, (int) round($projected_marker['y'] - 48)));
                $projected_lines = [];
                foreach ($geometry_lines as $line) { $projected_lines[] = ['points' => array_map($project_point, $line['points'])]; }
                $placement = self::choose_map_label_position($projected_lines, $width, $height - 64, $incident_label_width, 38, $projected_marker);
                $incident_label_left = $placement['x'] - $incident_label_width / 2;
                $incident_label_top = $placement['y'] - 19;
                $incident_label_markup =
                    '<rect x="' . esc_attr($incident_label_left) . '" y="' . esc_attr($incident_label_top) . '" width="' . esc_attr($incident_label_width) . '" height="38" rx="0" fill="' . esc_attr($line_color) . '" fill-opacity="0.94" />' .
                    '<text x="' . esc_attr($incident_label_left + ($incident_label_width / 2)) . '" y="' . esc_attr($incident_label_top + 25) . '" fill="#ffffff" font-size="17" font-weight="700" text-anchor="middle">' . esc_html($incident_label) . '</text>';
            }

            if ('minimal' === $preview_mode) {
                $label_prefix = trim((string) get_option('feu_einsatz_map_preview_street_label_prefix', 'Einsatzort'));
                if ('' === $label_prefix || in_array($label_prefix, ['Einsatz Straße', 'Einsatz Strasse'], true)) {
                    $label_prefix = __('Einsatzort', 'feuer-einsatzberichte');
                }
                $label_enabled = 1 === (int) get_option('feu_einsatz_map_preview_show_street_label', 1);
                $street_label = trim((string) preg_replace('/,\s*Deutschland$/i', '', $address_label));
                $street_label_parts = explode(',', $street_label);
                $street_label = trim((string) $street_label_parts[0]);
                $street_label = trim((string) preg_replace('/\s+\d+[a-zA-Z\-\/]*\s*$/', '', $street_label));
                $label_left = max(24, min($width - 324, (int) round($projected_marker['x'] + 20)));
                $label_top = max(24, min($height - 124, (int) round($projected_marker['y'] - 68)));

                if ($label_enabled && '' !== $street_label && 'radius' !== $args['highlight_mode']) {
                    $minimal_badge_markup =
                        '<div class="feu-einsatz-map-inline-preview-badge" style="left:' . esc_attr((string) $label_left) . 'px;top:' . esc_attr((string) $label_top) . 'px;">' .
                            esc_html(self::get_incident_location_label()) .
                        '</div>';
                }

                $minimal_panel_markup =
                    '<div class="feu-einsatz-map-inline-preview-panel" style="width:' . esc_attr((string) $minimal_panel_width) . 'px;">' .
                        '<strong>' . esc_html($title) . '</strong>' .
                        '<span>' . esc_html($address_label) . '</span>' .
                    '</div>';

                $minimal_attribution_markup =
                    '<div class="feu-einsatz-map-inline-preview-attribution">Leaflet | &copy; OpenStreetMap contributors</div>';
            }
        }

        if (
            is_array($station)
            && isset($station['latitude'], $station['longitude'])
            && is_numeric($station['latitude'])
            && is_numeric($station['longitude'])
        ) {
            $station_point = $project_point([
                'lat' => (float) $station['latitude'],
                'lng' => (float) $station['longitude'],
            ]);
            $station_label = !empty($station['label']) ? (string) $station['label'] : __('Feuerwehrhaus', 'feuer-einsatzberichte');
            $station_label = wp_html_excerpt(trim($station_label), 28, '...');
            $station_bubble_width = max(170, min(280, 68 + (strlen(remove_accents($station_label)) * 8)));
            $station_bubble_left = min($width - $station_bubble_width - 32, max(32, $station_point['x'] + 22));
            $station_bubble_top = max(88, min($height - 214, $station_point['y'] - 62));
            $station_bubble_right = $station_bubble_left + $station_bubble_width;
            $station_bubble_mid_y = $station_bubble_top + 19;
            $station_logo_url = !empty($station['logo_url']) ? esc_url((string) $station['logo_url']) : '';
            $station_logo_size = max(26, min(54, absint($station['logo_size'] ?? 40)));
            $station_icon_outer = $station_logo_size + 18;
            $station_icon_left = $station_point['x'] - ($station_icon_outer / 2);
            $station_icon_top = $station_point['y'] - ($station_icon_outer / 2);
            $station_icon_markup = '';

            if ('' !== $station_logo_url) {
                $station_logo_padding = 7;
                $clip_id = wp_unique_id('feu-station-logo-');
                $logo_left = $station_icon_left + $station_logo_padding;
                $logo_top = $station_icon_top + $station_logo_padding;
                $logo_box_size = $station_icon_outer - ($station_logo_padding * 2);
                $station_icon_markup =
                    '<defs><clipPath id="' . esc_attr($clip_id) . '"><rect x="' . esc_attr($logo_left) . '" y="' . esc_attr($logo_top) . '" width="' . esc_attr($logo_box_size) . '" height="' . esc_attr($logo_box_size) . '" rx="' . esc_attr(max(8, (int) round($logo_box_size / 4))) . '" /></clipPath></defs>' .
                    '<image x="' . esc_attr($logo_left) . '" y="' . esc_attr($logo_top) . '" width="' . esc_attr($logo_box_size) . '" height="' . esc_attr($logo_box_size) . '" href="' . $station_logo_url . '" preserveAspectRatio="xMidYMid meet" clip-path="url(#' . esc_attr($clip_id) . ')" />';
            } else {
                $station_icon_markup =
                    '<circle cx="' . esc_attr($station_point['x']) . '" cy="' . esc_attr($station_point['y']) . '" r="18" fill="#ffffff" fill-opacity="0.92" stroke="#0f172a" stroke-opacity="0.16" stroke-width="2" />' .
                    '<circle cx="' . esc_attr($station_point['x']) . '" cy="' . esc_attr($station_point['y']) . '" r="9" fill="#0a4b78" />';
            }

            $station_markup =
                '<line x1="' . esc_attr($station_point['x']) . '" y1="' . esc_attr($station_point['y']) . '" x2="' . esc_attr($station_bubble_left) . '" y2="' . esc_attr($station_bubble_mid_y) . '" stroke="#ffffff" stroke-opacity="0.82" stroke-width="3" />' .
                $station_icon_markup .
                '<rect x="' . esc_attr($station_bubble_left) . '" y="' . esc_attr($station_bubble_top) . '" width="' . esc_attr($station_bubble_width) . '" height="38" rx="19" fill="#ffffff" fill-opacity="0.94" stroke="#0f172a" stroke-opacity="0.12" />' .
                '<text x="' . esc_attr($station_bubble_left + 18) . '" y="' . esc_attr($station_bubble_top + 24) . '" fill="#0f172a" font-size="17" font-weight="700">' . esc_html($station_label) . '</text>';
        }

        return
            '<div class="feu-einsatz-map-inline-preview" style="height:' . esc_attr($height) . 'px;">' .
                '<svg viewBox="0 0 ' . esc_attr($width) . ' ' . esc_attr($height) . '" role="img" aria-label="' . esc_attr($title . ': ' . $address_label) . '" preserveAspectRatio="none">' .
                    '<defs>' .
                        '<pattern id="' . esc_attr($pattern_id) . '" width="32" height="32" patternUnits="userSpaceOnUse">' .
                            '<path d="M 32 0 L 0 0 0 32" fill="none" stroke="#0f172a" stroke-opacity="0.05" stroke-width="1" />' .
                        '</pattern>' .
                    '</defs>' .
                    '<rect x="0" y="0" width="' . esc_attr($width) . '" height="' . esc_attr($height) . '" fill="#f8fbff" />' .
                    '<rect x="0" y="0" width="' . esc_attr($width) . '" height="' . esc_attr($height) . '" fill="url(#' . esc_attr($pattern_id) . ')" />' .
                    implode('', $grid_markup) .
                    implode('', $context_markup) .
                    $area_markup .
                    $radius_markup .
                    $radius_label_markup .
                    ('full' === $preview_mode
                        ? '<rect x="30" y="30" width="480" height="' . esc_attr($card_height) . '" rx="20" fill="#ffffff" fill-opacity="0.92" stroke="#0f172a" stroke-opacity="0.10" />' .
                            '<text x="56" y="62" fill="#0f172a" font-size="26" font-weight="700">' . esc_html($title) . '</text>' .
                            '<text x="56" y="92" fill="#475569" font-size="18">' . esc_html($address_label) . '</text>'
                        : '') .
                    implode('', $street_halo_markup) .
                    implode('', $street_line_markup) .
                    $marker_markup .
                    $incident_label_markup .
                    $station_markup .
                    $attribution_markup .
                    $footer_markup .
                '</svg>' .
                $minimal_badge_markup .
                $minimal_panel_markup .
                $minimal_attribution_markup .
            '</div>';
    }
}
