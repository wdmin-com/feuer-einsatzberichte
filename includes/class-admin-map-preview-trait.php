<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Map preview settings, geometry drawing, and generated-image helpers for FEU_Einsatz_Admin.
 *
 * The trait keeps the existing admin API and private collaborator access intact while
 * the map workflow is separated from the main admin source file.
 */
trait FEU_Einsatz_Admin_Map_Preview_Trait {
    public function normalize_map_preview_font_family($value) {
        $value = sanitize_key((string) $value);
        $definitions = $this->get_map_preview_font_option_definitions();

        return isset($definitions[$value]) ? $value : 'auto';
    }

    public function normalize_map_label_style($value) {
        $allowed = ['bubble', 'badge', 'plain'];
        $value = sanitize_key((string) $value);

        return in_array($value, $allowed, true) ? $value : 'bubble';
    }

    public function get_map_preview_position_options($include_auto = false) {
        $options = [];

        if ($include_auto) {
            $options['auto'] = __('Automatisch', 'feuer-einsatzberichte');
        }

        return $options + [
            'top-left' => __('Oben links', 'feuer-einsatzberichte'),
            'top-right' => __('Oben rechts', 'feuer-einsatzberichte'),
            'bottom-left' => __('Unten links', 'feuer-einsatzberichte'),
            'bottom-right' => __('Unten rechts', 'feuer-einsatzberichte'),
            'center' => __('Mitte', 'feuer-einsatzberichte'),
        ];
    }

    public function normalize_map_preview_position($value, $default = 'bottom-right', $include_auto = false) {
        $value = sanitize_key((string) $value);
        $allowed = array_keys($this->get_map_preview_position_options($include_auto));

        return in_array($value, $allowed, true) ? $value : $default;
    }

    private function get_map_preview_font_family() {
        return $this->normalize_map_preview_font_family(get_option('feu_einsatz_map_preview_font_family', 'auto'));
    }

    private function get_map_preview_font_css_stack() {
        $definitions = $this->get_map_preview_font_option_definitions();
        $font_family = $this->get_map_preview_font_family();

        if (isset($definitions[$font_family]['css_stack'])) {
            return (string) $definitions[$font_family]['css_stack'];
        }

        return (string) $definitions['auto']['css_stack'];
    }

    private function get_map_preview_stroke_width() {
        $value = absint(get_option('feu_einsatz_map_preview_stroke_width', 8));

        return max(3, min(18, $value));
    }

    private function get_map_preview_pedestrian_stroke_width() {
        return max(2, $this->get_map_preview_stroke_width() - 3);
    }

    private function get_map_preview_highlight_rgb() {
        $hex = ltrim($this->get_map_preview_highlight_hex_color(), '#');

        if (6 !== strlen($hex)) {
            return [
                'r' => 217,
                'g' => 45,
                'b' => 32,
            ];
        }

        return [
            'r' => hexdec(substr($hex, 0, 2)),
            'g' => hexdec(substr($hex, 2, 2)),
            'b' => hexdec(substr($hex, 4, 2)),
        ];
    }

    private function allocate_map_preview_highlight_color($canvas, $alpha = 0) {
        $rgb = $this->get_map_preview_highlight_rgb();

        return imagecolorallocatealpha(
            $canvas,
            (int) $rgb['r'],
            (int) $rgb['g'],
            (int) $rgb['b'],
            max(0, min(127, (int) $alpha))
        );
    }

    private function build_map_preview_street_label($post_id, $address = '', $highlight_mode = '') {
        return $this->prepare_map_preview_text(FEU_Einsatz_Template_Helpers::get_incident_location_label());
    }

    private function get_map_preview_dimensions() {
        return [
            'width' => 1024,
            'height' => 630,
        ];
    }

    private function get_map_preview_points($geometry_payload, $coordinates = [], $station_feature = false) {
        $points = [];
        $segments = $this->normalize_map_preview_geometry(
            is_array($geometry_payload) && 'radius' !== ($geometry_payload['highlight_mode'] ?? '') && !empty($geometry_payload['geometry']) ? $geometry_payload['geometry'] : []
        );

        foreach ($segments as $segment) {
            foreach ($segment['points'] as $point) {
                $points[] = [
                    'lat' => (float) $point[0],
                    'lng' => (float) $point[1],
                ];
            }
        }

        foreach ((array) ($geometry_payload['area_geometry'] ?? []) as $point) {
            if (isset($point['lat'], $point['lng']) && is_numeric($point['lat']) && is_numeric($point['lng'])) {
                $points[] = [
                    'lat' => (float) $point['lat'],
                    'lng' => (float) $point['lng'],
                ];
            }
        }

        if (
            empty($points)
            && is_array($coordinates)
            && isset($coordinates['lat'], $coordinates['lng'])
            && is_numeric($coordinates['lat'])
            && is_numeric($coordinates['lng'])
        ) {
            $points[] = [
                'lat' => (float) $coordinates['lat'],
                'lng' => (float) $coordinates['lng'],
            ];
        }

        if (
            is_array($geometry_payload)
            && 'radius' === ($geometry_payload['highlight_mode'] ?? '')
            && is_array($coordinates)
            && isset($coordinates['lat'], $coordinates['lng'])
        ) {
            $radius_degrees = max(20, min(5000, absint($geometry_payload['highlight_radius_meters'] ?? 100))) / 111320;
            $points[] = ['lat' => (float) $coordinates['lat'] + $radius_degrees, 'lng' => (float) $coordinates['lng']];
            $points[] = ['lat' => (float) $coordinates['lat'] - $radius_degrees, 'lng' => (float) $coordinates['lng']];
        }

        if (
            is_array($station_feature)
            && isset($station_feature['latitude'], $station_feature['longitude'])
            && is_numeric($station_feature['latitude'])
            && is_numeric($station_feature['longitude'])
        ) {
            $points[] = [
                'lat' => (float) $station_feature['latitude'],
                'lng' => (float) $station_feature['longitude'],
            ];
        }

        return $points;
    }

    private function resolve_map_preview_camera($post_id, $coordinates, $width, $height, $preferred_zoom, $geometry_payload = false) {
        $width = max(120, (int) $width);
        $height = max(120, (int) $height);
        $zoom = $this->clamp_preview_zoom($preferred_zoom);
        $station_feature = $this->get_map_preview_station_feature();
        if (!$geometry_payload) {
            $geometry_payload = $this->get_map_preview_geometry($post_id);
        }
        $points = $this->get_map_preview_points($geometry_payload, $coordinates, $station_feature);
        $center = [
            'lat' => (float) $coordinates['lat'],
            'lng' => (float) $coordinates['lng'],
        ];

        if (!empty($points)) {
            $latitudes = array_column($points, 'lat');
            $longitudes = array_column($points, 'lng');
            $center = [
                'lat' => (min($latitudes) + max($latitudes)) / 2,
                'lng' => (min($longitudes) + max($longitudes)) / 2,
            ];

            if (count($points) > 1) {
                $fitted_zoom = 10;

                for ($candidate_zoom = $zoom; $candidate_zoom >= 10; $candidate_zoom--) {
                    $world_points = array_map(function($point) use ($candidate_zoom) {
                        return $this->lat_lng_to_world_pixels($point['lat'], $point['lng'], $candidate_zoom);
                    }, $points);

                    $min_x = min(array_column($world_points, 'x'));
                    $max_x = max(array_column($world_points, 'x'));
                    $min_y = min(array_column($world_points, 'y'));
                    $max_y = max(array_column($world_points, 'y'));
                    $required_width = ($max_x - $min_x) + (max(72, ($max_x - $min_x) * 0.24) * 2);
                    $required_height = ($max_y - $min_y) + (max(72, ($max_y - $min_y) * 0.24) * 2);

                    if ($required_width <= $width && $required_height <= $height) {
                        $fitted_zoom = $candidate_zoom;
                        break;
                    }
                }

                $zoom = $fitted_zoom;
            }
        }

        return [
            'center' => $center,
            'zoom' => $zoom,
            'viewport' => $this->get_map_preview_viewport($center, $width, $height, $zoom),
        ];
    }

    private function clamp_preview_zoom($zoom) {
        $zoom = absint($zoom);

        if ($zoom < 10) {
            return 10;
        }

        if ($zoom > 18) {
            return 18;
        }

        return $zoom;
    }

    private function lat_lng_to_world_pixels($lat, $lng, $zoom) {
        $lat = max(min((float) $lat, 85.05112878), -85.05112878);
        $lng = (float) $lng;
        $tile_size = 256;
        $scale = $tile_size * pow(2, (int) $zoom);
        $sin_lat = sin(deg2rad($lat));

        return [
            'x' => (($lng + 180) / 360) * $scale,
            'y' => (0.5 - (log((1 + $sin_lat) / (1 - $sin_lat)) / (4 * M_PI))) * $scale,
        ];
    }

    private function get_map_preview_viewport($coordinates, $width, $height, $zoom) {
        $center = $this->lat_lng_to_world_pixels($coordinates['lat'], $coordinates['lng'], $zoom);

        return [
            'top_left_x' => $center['x'] - ($width / 2),
            'top_left_y' => $center['y'] - ($height / 2),
        ];
    }

    private function get_map_preview_screen_point($lat, $lng, $viewport, $zoom) {
        $world = $this->lat_lng_to_world_pixels($lat, $lng, $zoom);

        return [
            'x' => $world['x'] - $viewport['top_left_x'],
            'y' => $world['y'] - $viewport['top_left_y'],
        ];
    }

    private function create_local_map_canvas($width, $height) {
        if (!function_exists('imagecreatetruecolor')) {
            return false;
        }

        $width = max(120, (int) $width);
        $height = max(120, (int) $height);
        $canvas = imagecreatetruecolor($width, $height);

        imagealphablending($canvas, true);
        imagesavealpha($canvas, true);

        $top_color = [248, 251, 255];
        $bottom_color = [231, 241, 251];

        for ($y = 0; $y < $height; $y++) {
            $ratio = $height > 1 ? ($y / ($height - 1)) : 0;
            $red = (int) round($top_color[0] + (($bottom_color[0] - $top_color[0]) * $ratio));
            $green = (int) round($top_color[1] + (($bottom_color[1] - $top_color[1]) * $ratio));
            $blue = (int) round($top_color[2] + (($bottom_color[2] - $top_color[2]) * $ratio));
            $line_color = imagecolorallocate($canvas, $red, $green, $blue);
            imageline($canvas, 0, $y, $width, $y, $line_color);
        }

        $grid_color = imagecolorallocatealpha($canvas, 13, 36, 63, 108);

        for ($column = 1; $column <= 5; $column++) {
            $x = (int) round(($width / 6) * $column);
            imageline($canvas, $x, 0, $x, $height, $grid_color);
        }

        for ($row = 1; $row <= 4; $row++) {
            $y = (int) round(($height / 5) * $row);
            imageline($canvas, 0, $y, $width, $y, $grid_color);
        }

        return $canvas;
    }

    private function build_local_map_preview_canvas($post_id, $address, $camera, $geometry_payload, $width, $height) {
        $canvas = $this->create_local_map_canvas($width, $height);

        if (!$canvas) {
            return false;
        }

        $this->apply_map_preview_overlay($canvas, $post_id, $address, $camera, $geometry_payload);

        return $canvas;
    }

    private function download_static_map_canvas($coordinates, $zoom, $width, $height) {
        return false;
    }

    private function download_tile_map_canvas($camera, $width, $height, $options = []) {
        if (!function_exists('imagecreatefromstring')) {
            return false;
        }

        $options = wp_parse_args($options, [
            'timeout' => 8,
            'max_tiles' => 30,
        ]);

        $canvas = $this->create_local_map_canvas($width, $height);

        if (!$canvas) {
            return false;
        }

        if (!is_array($camera) || empty($camera['viewport']) || !isset($camera['zoom'])) {
            imagedestroy($canvas);
            return false;
        }

        $viewport = $camera['viewport'];
        $zoom = $this->clamp_preview_zoom($camera['zoom']);
        $tile_size = 256;
        $start_tile_x = (int) floor($viewport['top_left_x'] / $tile_size);
        $end_tile_x = (int) floor(($viewport['top_left_x'] + $width) / $tile_size);
        $start_tile_y = (int) floor($viewport['top_left_y'] / $tile_size);
        $end_tile_y = (int) floor(($viewport['top_left_y'] + $height) / $tile_size);
        $estimated_tile_count = max(0, ($end_tile_x - $start_tile_x + 1) * ($end_tile_y - $start_tile_y + 1));
        $max_tiles = max(4, (int) $options['max_tiles']);
        $loaded_tiles = 0;

        if ($estimated_tile_count > $max_tiles && !empty($camera['center']['lat']) && !empty($camera['center']['lng'])) {
            for ($candidate_zoom = $zoom - 1; $candidate_zoom >= 10; $candidate_zoom--) {
                $candidate_viewport = $this->get_map_preview_viewport($camera['center'], $width, $height, $candidate_zoom);
                $candidate_start_tile_x = (int) floor($candidate_viewport['top_left_x'] / $tile_size);
                $candidate_end_tile_x = (int) floor(($candidate_viewport['top_left_x'] + $width) / $tile_size);
                $candidate_start_tile_y = (int) floor($candidate_viewport['top_left_y'] / $tile_size);
                $candidate_end_tile_y = (int) floor(($candidate_viewport['top_left_y'] + $height) / $tile_size);
                $candidate_tile_count = max(0, ($candidate_end_tile_x - $candidate_start_tile_x + 1) * ($candidate_end_tile_y - $candidate_start_tile_y + 1));

                if ($candidate_tile_count <= $max_tiles) {
                    $zoom = $candidate_zoom;
                    $viewport = $candidate_viewport;
                    break;
                }
            }
        }

        $max_tile_index = (int) pow(2, (int) $zoom) - 1;
        $start_tile_x = (int) floor($viewport['top_left_x'] / $tile_size);
        $end_tile_x = (int) floor(($viewport['top_left_x'] + $width) / $tile_size);
        $start_tile_y = (int) floor($viewport['top_left_y'] / $tile_size);
        $end_tile_y = (int) floor(($viewport['top_left_y'] + $height) / $tile_size);
        $estimated_tile_count = max(0, ($end_tile_x - $start_tile_x + 1) * ($end_tile_y - $start_tile_y + 1));

        if ($estimated_tile_count > $max_tiles) {
            imagedestroy($canvas);
            return false;
        }

        for ($tile_y = $start_tile_y; $tile_y <= $end_tile_y; $tile_y++) {
            if ($tile_y < 0 || $tile_y > $max_tile_index) {
                continue;
            }

            for ($tile_x = $start_tile_x; $tile_x <= $end_tile_x; $tile_x++) {
                $wrapped_tile_x = $tile_x % ($max_tile_index + 1);

                if ($wrapped_tile_x < 0) {
                    $wrapped_tile_x += ($max_tile_index + 1);
                }

                $tile_url = 'https://tile.openstreetmap.org/' . absint($zoom) . '/' . $wrapped_tile_x . '/' . $tile_y . '.png';
                $response = wp_safe_remote_get(
                    $tile_url,
                    $this->get_map_remote_request_args((int) $options['timeout'], 'image/png,image/*;q=0.8,*/*;q=0.5')
                );

                if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
                    continue;
                }

                $tile_contents = wp_remote_retrieve_body($response);

                if ('' === trim((string) $tile_contents)) {
                    continue;
                }

                $tile_image = @imagecreatefromstring($tile_contents);

                if (!$tile_image) {
                    continue;
                }

                imagecopy(
                    $canvas,
                    $tile_image,
                    (int) round(($tile_x * $tile_size) - $viewport['top_left_x']),
                    (int) round(($tile_y * $tile_size) - $viewport['top_left_y']),
                    0,
                    0,
                    imagesx($tile_image),
                    imagesy($tile_image)
                );

                imagedestroy($tile_image);
                $loaded_tiles++;
            }
        }

        if ($loaded_tiles < 1) {
            imagedestroy($canvas);
            return false;
        }

        return $canvas;
    }

    private function get_map_preview_font_path() {
        $definitions = $this->get_map_preview_font_option_definitions();
        $font_family = $this->get_map_preview_font_family();
        $font_candidates = [];

        if ('auto' !== $font_family && !empty($definitions[$font_family]['paths'])) {
            $font_candidates = array_merge($font_candidates, (array) $definitions[$font_family]['paths']);
        }

        foreach ($definitions as $definition_key => $definition) {
            if ('auto' === $definition_key || empty($definition['paths'])) {
                continue;
            }

            $font_candidates = array_merge($font_candidates, (array) $definition['paths']);
        }

        $font_candidates = array_values(array_unique($font_candidates));

        foreach ($font_candidates as $font_path) {
            if (!$this->is_font_path_accessible($font_path)) {
                continue;
            }

            if (file_exists($font_path) && is_readable($font_path)) {
                return $font_path;
            }
        }

        return '';
    }

    private function is_font_path_accessible($font_path) {
        $font_path = (string) $font_path;

        if ('' === $font_path) {
            return false;
        }

        $open_basedir = (string) ini_get('open_basedir');

        if ('' === $open_basedir) {
            return true;
        }

        $allowed_paths = explode(PATH_SEPARATOR, $open_basedir);

        if (!is_array($allowed_paths) || empty($allowed_paths)) {
            return true;
        }

        $normalized_font_path = wp_normalize_path($font_path);
        $normalized_font_path = rtrim($normalized_font_path, '/');

        foreach ($allowed_paths as $allowed_path) {
            $allowed_path = trim((string) $allowed_path);

            if ('' === $allowed_path || '.' === $allowed_path) {
                continue;
            }

            $normalized_allowed_path = wp_normalize_path($allowed_path);
            $normalized_allowed_path = rtrim($normalized_allowed_path, '/');

            if ('' === $normalized_allowed_path) {
                continue;
            }

            if (
                $normalized_font_path === $normalized_allowed_path
                || 0 === strpos($normalized_font_path, trailingslashit($normalized_allowed_path))
            ) {
                return true;
            }
        }

        return false;
    }

    private function prepare_map_preview_text($text) {
        $text = wp_strip_all_tags((string) $text);
        $text = str_replace(['Â©', 'â€™', 'â€“', 'â€”'], ['©', '’', '–', '—'], $text);
        $text = trim(preg_replace('/\s+/', ' ', $text));

        return $text;
    }

    private function get_map_preview_text_length($text) {
        if (function_exists('mb_strlen')) {
            return (int) mb_strlen((string) $text, 'UTF-8');
        }

        return (int) strlen((string) $text);
    }

    private function slice_map_preview_text($text, $length) {
        $length = max(0, (int) $length);

        if (function_exists('mb_substr')) {
            return (string) mb_substr((string) $text, 0, $length, 'UTF-8');
        }

        return (string) substr((string) $text, 0, $length);
    }

    private function fit_map_preview_text_to_width($text, $font_size, $font_path, $max_width) {
        $text = $this->prepare_map_preview_text($text);

        if ('' === $text || $max_width <= 0 || !$font_path || !function_exists('imagettfbbox')) {
            return $text;
        }

        $candidate = $text;
        $max_iterations = max(1, $this->get_map_preview_text_length($candidate) + 2);

        for ($iteration = 0; $iteration < $max_iterations; $iteration++) {
            $box = imagettfbbox($font_size, 0, $font_path, $candidate);
            $text_width = abs((int) $box[2] - (int) $box[0]);

            if ($text_width <= $max_width) {
                return $candidate;
            }

            $base_text = $candidate;
            if (substr($base_text, -3) === '...') {
                $base_text = substr($base_text, 0, -3);
            }

            $base_text = rtrim($base_text);
            $base_length = $this->get_map_preview_text_length($base_text);

            if ($base_length <= 1) {
                return $this->slice_map_preview_text($base_text, 1);
            }

            $shortened = rtrim($this->slice_map_preview_text($base_text, $base_length - 1));
            if ('' === $shortened || $shortened === $base_text) {
                return $this->slice_map_preview_text($base_text, 1);
            }

            $candidate = $shortened;
            if ($this->get_map_preview_text_length($shortened) > 3) {
                $candidate = $shortened . '...';
            }
        }

        return $this->slice_map_preview_text($text, 1);
    }

    private function get_map_preview_ttf_text_width($text, $font_size, $font_path) {
        if ('' === $text || !$font_path || !function_exists('imagettfbbox')) {
            return 0;
        }

        $box = imagettfbbox($font_size, 0, $font_path, $text);

        return abs((int) $box[2] - (int) $box[0]);
    }

    private function draw_map_preview_text($canvas, $x, $y, $text, $font_size, $color, $max_width = 0) {
        $text = $this->prepare_map_preview_text($text);
        if ('' === $text) {
            return;
        }

        $font_path = $this->get_map_preview_font_path();

        if ($font_path && function_exists('imagettftext')) {
            $output_text = $max_width > 0
                ? $this->fit_map_preview_text_to_width($text, $font_size, $font_path, $max_width)
                : $text;

            if ('' === $output_text) {
                return;
            }

            imagettftext($canvas, $font_size, 0, $x, $y, $color, $font_path, $output_text);
            return;
        }

        $fallback_text = remove_accents($text);
        if ($max_width > 0) {
            $max_characters = max(1, (int) floor($max_width / imagefontwidth(5)));
            if (strlen($fallback_text) > $max_characters) {
                $fallback_text = $max_characters > 3 ? substr($fallback_text, 0, $max_characters - 3) . '...' : substr($fallback_text, 0, $max_characters);
            }
        }

        imagestring($canvas, 5, $x, $y - 16, $fallback_text, $color);
    }

    private function draw_map_preview_polyline($canvas, $points, $color, $thickness, $dashed = false, $dash_length = 18, $gap_length = 12) {
        $n = count($points);

        if ($n < 2) {
            return;
        }

        $half = $thickness / 2.0;
        $diam = (int) ceil($thickness);

        if (!$dashed) {
            for ($i = 1; $i < $n; $i++) {
                $x1 = (float) $points[$i - 1]['x'];
                $y1 = (float) $points[$i - 1]['y'];
                $x2 = (float) $points[$i]['x'];
                $y2 = (float) $points[$i]['y'];
                $dx = $x2 - $x1;
                $dy = $y2 - $y1;
                $len = sqrt($dx * $dx + $dy * $dy);

                if ($len < 0.01) {
                    continue;
                }

                $nx = -$dy / $len * $half;
                $ny =  $dx / $len * $half;

                imagefilledpolygon($canvas, [
                    (int) round($x1 + $nx), (int) round($y1 + $ny),
                    (int) round($x2 + $nx), (int) round($y2 + $ny),
                    (int) round($x2 - $nx), (int) round($y2 - $ny),
                    (int) round($x1 - $nx), (int) round($y1 - $ny),
                ], $color);

                imagefilledellipse($canvas, (int) round($x1), (int) round($y1), $diam, $diam, $color);
                imagefilledellipse($canvas, (int) round($x2), (int) round($y2), $diam, $diam, $color);
            }

            return;
        }

        for ($i = 1; $i < $n; $i++) {
            $x1 = (float) $points[$i - 1]['x'];
            $y1 = (float) $points[$i - 1]['y'];
            $x2 = (float) $points[$i]['x'];
            $y2 = (float) $points[$i]['y'];
            $dx = $x2 - $x1;
            $dy = $y2 - $y1;
            $len = sqrt($dx * $dx + $dy * $dy);

            if ($len < 0.01) {
                continue;
            }

            $ux = $dx / $len;
            $uy = $dy / $len;
            $nx = -$uy * $half;
            $ny =  $ux * $half;
            $offset = 0.0;

            while ($offset < $len) {
                $ds = $offset;
                $de = min($len, $offset + $dash_length);
                $ax1 = $x1 + $ux * $ds;
                $ay1 = $y1 + $uy * $ds;
                $ax2 = $x1 + $ux * $de;
                $ay2 = $y1 + $uy * $de;

                imagefilledpolygon($canvas, [
                    (int) round($ax1 + $nx), (int) round($ay1 + $ny),
                    (int) round($ax2 + $nx), (int) round($ay2 + $ny),
                    (int) round($ax2 - $nx), (int) round($ay2 - $ny),
                    (int) round($ax1 - $nx), (int) round($ay1 - $ny),
                ], $color);

                imagefilledellipse($canvas, (int) round($ax1), (int) round($ay1), $diam, $diam, $color);
                imagefilledellipse($canvas, (int) round($ax2), (int) round($ay2), $diam, $diam, $color);

                $offset += max(1, $dash_length + $gap_length);
            }
        }
    }

    private function draw_map_preview_rounded_rectangle($canvas, $left, $top, $right, $bottom, $radius, $color, $filled = true) {
        $left = (int) round($left);
        $top = (int) round($top);
        $right = (int) round($right);
        $bottom = (int) round($bottom);
        $radius = max(0, (int) round($radius));

        if ($radius < 1) {
            if ($filled) {
                imagefilledrectangle($canvas, $left, $top, $right, $bottom, $color);
            } else {
                imagerectangle($canvas, $left, $top, $right, $bottom, $color);
            }

            return;
        }

        $diameter = $radius * 2;

        if ($filled) {
            imagefilledrectangle($canvas, $left + $radius, $top, $right - $radius, $bottom, $color);
            imagefilledrectangle($canvas, $left, $top + $radius, $right, $bottom - $radius, $color);
            imagefilledellipse($canvas, $left + $radius, $top + $radius, $diameter, $diameter, $color);
            imagefilledellipse($canvas, $right - $radius, $top + $radius, $diameter, $diameter, $color);
            imagefilledellipse($canvas, $left + $radius, $bottom - $radius, $diameter, $diameter, $color);
            imagefilledellipse($canvas, $right - $radius, $bottom - $radius, $diameter, $diameter, $color);

            return;
        }

        imageline($canvas, $left + $radius, $top, $right - $radius, $top, $color);
        imageline($canvas, $left + $radius, $bottom, $right - $radius, $bottom, $color);
        imageline($canvas, $left, $top + $radius, $left, $bottom - $radius, $color);
        imageline($canvas, $right, $top + $radius, $right, $bottom - $radius, $color);
        imagearc($canvas, $left + $radius, $top + $radius, $diameter, $diameter, 180, 270, $color);
        imagearc($canvas, $right - $radius, $top + $radius, $diameter, $diameter, 270, 360, $color);
        imagearc($canvas, $left + $radius, $bottom - $radius, $diameter, $diameter, 90, 180, $color);
        imagearc($canvas, $right - $radius, $bottom - $radius, $diameter, $diameter, 0, 90, $color);
    }

    private function get_map_preview_label_anchor_from_projected_segments(array $projected_segments, $width, $height) {
        $best_candidate = null;
        $best_score = -1;

        foreach ($projected_segments as $segment) {
            if (empty($segment['points']) || count($segment['points']) < 2) {
                continue;
            }

            for ($index = 1, $count = count($segment['points']); $index < $count; $index++) {
                $start = $segment['points'][$index - 1];
                $end = $segment['points'][$index];
                $dx = (float) $end['x'] - (float) $start['x'];
                $dy = (float) $end['y'] - (float) $start['y'];
                $length = sqrt(($dx * $dx) + ($dy * $dy));

                if ($length < 24) {
                    continue;
                }

                $score = $length + ('pedestrian' !== ($segment['kind'] ?? 'road') ? 100000 : 0);

                if ($score <= $best_score) {
                    continue;
                }

                $best_score = $score;
                $best_candidate = [
                    'mid_x' => ((float) $start['x'] + (float) $end['x']) / 2,
                    'mid_y' => ((float) $start['y'] + (float) $end['y']) / 2,
                    'dx' => $dx,
                    'dy' => $dy,
                    'length' => $length,
                ];
            }
        }

        if (!$best_candidate) {
            return null;
        }

        $normal_x = 0.0;
        $normal_y = -1.0;

        if ($best_candidate['length'] > 0.01) {
            $normal_x = -$best_candidate['dy'] / $best_candidate['length'];
            $normal_y = $best_candidate['dx'] / $best_candidate['length'];
        }

        $offset = 54;
        $candidates = [
            [
                'x' => $best_candidate['mid_x'] + ($normal_x * $offset),
                'y' => $best_candidate['mid_y'] + ($normal_y * $offset),
            ],
            [
                'x' => $best_candidate['mid_x'] - ($normal_x * $offset),
                'y' => $best_candidate['mid_y'] - ($normal_y * $offset),
            ],
            [
                'x' => $best_candidate['mid_x'],
                'y' => $best_candidate['mid_y'] - 56,
            ],
            [
                'x' => $best_candidate['mid_x'],
                'y' => $best_candidate['mid_y'] + 56,
            ],
        ];

        $safe_top = 48;
        $safe_bottom = max(72, (int) $height - 210);
        $selected = $candidates[0];
        $selected_score = -PHP_INT_MAX;

        foreach ($candidates as $candidate) {
            $score = 0;

            if ($candidate['y'] >= $safe_top && $candidate['y'] <= $safe_bottom) {
                $score += 1000;
            }

            $score -= abs(($height * 0.45) - $candidate['y']);
            $score -= abs(($width * 0.5) - $candidate['x']) * 0.05;

            if ($score > $selected_score) {
                $selected_score = $score;
                $selected = $candidate;
            }
        }

        return [
            'mid_x' => $best_candidate['mid_x'],
            'mid_y' => $best_candidate['mid_y'],
            'x' => $selected['x'],
            'y' => $selected['y'],
        ];
    }

    private function get_map_preview_fixed_anchor(string $position, int $width, int $height): array {
        $margin_x = 190;
        $margin_y = 64;

        switch ($position) {
            case 'top-left':
                return ['x' => $margin_x, 'y' => $margin_y];
            case 'top-right':
                return ['x' => $width - $margin_x, 'y' => $margin_y];
            case 'bottom-left':
                return ['x' => $margin_x, 'y' => $height - 92];
            case 'bottom-right':
                return ['x' => $width - $margin_x, 'y' => $height - 92];
            case 'center':
                return ['x' => $width / 2, 'y' => $height / 2];
        }

        return ['x' => $width / 2, 'y' => $height / 2];
    }

    private function get_map_preview_box_coordinates(string $position, int $canvas_width, int $canvas_height, int $box_width, int $box_height, int $margin = 24): array {
        switch ($position) {
            case 'top-right':
                $left = $canvas_width - $box_width - $margin;
                $top = $margin;
                break;
            case 'bottom-left':
                $left = $margin;
                $top = $canvas_height - $box_height - $margin;
                break;
            case 'bottom-right':
                $left = $canvas_width - $box_width - $margin;
                $top = $canvas_height - $box_height - $margin;
                break;
            case 'center':
                $left = (int) round(($canvas_width - $box_width) / 2);
                $top = (int) round(($canvas_height - $box_height) / 2);
                break;
            case 'top-left':
            default:
                $left = $margin;
                $top = $margin;
                break;
        }

        $left = max($margin, min((int) $left, $canvas_width - $box_width - $margin));
        $top = max($margin, min((int) $top, $canvas_height - $box_height - $margin));

        return [
            'left' => $left,
            'top' => $top,
            'right' => $left + $box_width,
            'bottom' => $top + $box_height,
        ];
    }

    private function draw_map_preview_street_label_bubble($canvas, $label, array $anchor, $fill_color, $text_color, $outline_color, $connector_color, $show_connector = true, array $projected_segments = []) {
        $label = $this->prepare_map_preview_text($label);

        if ('' === $label) {
            return;
        }

        $canvas_width = imagesx($canvas);
        $canvas_height = imagesy($canvas);
        $font_size = 16;
        $bubble_height = 40;
        $bubble_radius = 0;
        $padding_x = 16;
        $font_path = $this->get_map_preview_font_path();
        $max_text_width = min(560, max(90, $canvas_width - 80));

        if ($font_path && function_exists('imagettfbbox')) {
            $label = $this->fit_map_preview_text_to_width($label, $font_size, $font_path, $max_text_width);
            $text_width = $this->get_map_preview_ttf_text_width($label, $font_size, $font_path);
        } else {
            $label = remove_accents($label);
            $max_characters = max(1, (int) floor($max_text_width / imagefontwidth(5)));
            if (strlen($label) > $max_characters) {
                $label = substr($label, 0, $max_characters - 3) . '...';
            }

            $text_width = max(90, strlen(remove_accents($label)) * imagefontwidth(5));
        }

        $bubble_width = max(150, min($canvas_width - 48, $text_width + ($padding_x * 2)));
        if ($projected_segments) {
            $placement = FEU_Einsatz_Template_Helpers::choose_map_label_position($projected_segments, $canvas_width, $canvas_height - 190, $bubble_width, $bubble_height, $anchor);
            $anchor['x'] = $placement['x'];
            $anchor['y'] = $placement['y'];
        }
        $bubble_left = (int) round($anchor['x'] - ($bubble_width / 2));
        $bubble_top = (int) round($anchor['y'] - ($bubble_height / 2));
        $bubble_left = max(24, min($bubble_left, $canvas_width - $bubble_width - 24));
        $bubble_top = max(24, min($bubble_top, $canvas_height - $bubble_height - 190));
        $bubble_right = $bubble_left + $bubble_width;
        $bubble_bottom = $bubble_top + $bubble_height;
        $connector_start_x = (int) round($anchor['mid_x']);
        $connector_start_y = (int) round($anchor['mid_y']);
        $connector_end_x = (int) round(
            $connector_start_x < $bubble_left
                ? $bubble_left
                : ($connector_start_x > $bubble_right ? $bubble_right : $connector_start_x)
        );
        $connector_end_y = (int) round(
            $connector_start_y < $bubble_top
                ? $bubble_top
                : ($connector_start_y > $bubble_bottom ? $bubble_bottom : $connector_start_y)
        );

        if ($show_connector) {
            imagesetthickness($canvas, 4);
            imageline($canvas, $connector_start_x, $connector_start_y, $connector_end_x, $connector_end_y, $connector_color);
            imagesetthickness($canvas, 1);
        }
        $this->draw_map_preview_rounded_rectangle($canvas, $bubble_left, $bubble_top, $bubble_right, $bubble_bottom, $bubble_radius, $fill_color, true);
        $this->draw_map_preview_rounded_rectangle($canvas, $bubble_left, $bubble_top, $bubble_right, $bubble_bottom, $bubble_radius, $outline_color, false);
        $this->draw_map_preview_text(
            $canvas,
            $bubble_left + $padding_x,
            $bubble_top + 26,
            $label,
            $font_size,
            $text_color,
            $bubble_width - ($padding_x * 2)
        );
    }

    /**
     * @return resource|GdImage|false
     */
    private function create_map_preview_image_resource_from_path(string $file_path) {
        if ('' === $file_path || !file_exists($file_path) || !is_readable($file_path)) {
            return false;
        }

        $mime_type = '';

        if (function_exists('wp_check_filetype')) {
            $filetype = wp_check_filetype($file_path);
            $mime_type = isset($filetype['type']) ? (string) $filetype['type'] : '';
        }

        if ('' === $mime_type && function_exists('mime_content_type')) {
            $mime_type = (string) mime_content_type($file_path);
        }

        switch ($mime_type) {
            case 'image/jpeg':
                return function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($file_path) : false;
            case 'image/png':
                return function_exists('imagecreatefrompng') ? @imagecreatefrompng($file_path) : false;
            case 'image/gif':
                return function_exists('imagecreatefromgif') ? @imagecreatefromgif($file_path) : false;
            case 'image/webp':
                return function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file_path) : false;
        }

        if (!function_exists('imagecreatefromstring')) {
            return false;
        }

        $contents = @file_get_contents($file_path);

        return false !== $contents ? @imagecreatefromstring($contents) : false;
    }

    /**
     * @param resource|GdImage $canvas
     * @param resource|GdImage $image_resource
     */
    private function draw_map_preview_contain_image($canvas, $image_resource, int $left, int $top, int $width, int $height): void {
        if (!$canvas || !$image_resource || $width < 1 || $height < 1) {
            return;
        }

        $source_width = imagesx($image_resource);
        $source_height = imagesy($image_resource);

        if ($source_width < 1 || $source_height < 1) {
            return;
        }

        $source_ratio = $source_width / $source_height;
        $destination_ratio = $width / $height;
        $draw_width = $width;
        $draw_height = $height;

        if ($source_ratio > $destination_ratio) {
            $draw_height = (int) round($width / $source_ratio);
        } else {
            $draw_width = (int) round($height * $source_ratio);
        }

        $dest_x = (int) round($left + (($width - $draw_width) / 2));
        $dest_y = (int) round($top + (($height - $draw_height) / 2));

        imagecopyresampled($canvas, $image_resource, $dest_x, $dest_y, 0, 0, $draw_width, $draw_height, $source_width, $source_height);
    }

    private function draw_map_preview_station_marker($canvas, array $station_feature, array $point, $fill_color, $outline_color, $text_color, $connector_color) {
        $label = $this->prepare_map_preview_text((string) ($station_feature['label'] ?? __('Feuerwehrhaus', 'feuer-einsatzberichte')));

        if ('' === $label) {
            $label = __('Feuerwehrhaus', 'feuer-einsatzberichte');
        }

        $canvas_width = imagesx($canvas);
        $canvas_height = imagesy($canvas);
        $radius_outer = 16;
        $radius_inner = 8;
        $bubble_height = 38;
        $bubble_radius = 18;
        $padding_x = 18;
        $font_size = 16;
        $font_path = $this->get_map_preview_font_path();
        $max_text_width = 260;
        $logo_id = !empty($station_feature['logo_id']) ? absint($station_feature['logo_id']) : 0;
        $logo_size = max(24, min(64, absint($station_feature['logo_size'] ?? 40)));
        $logo_outer_size = $logo_id > 0 ? max(34, min(82, $logo_size + 18)) : ($radius_outer * 2);
        $logo_left = (int) round($point['x'] - ($logo_outer_size / 2));
        $logo_top = (int) round($point['y'] - ($logo_outer_size / 2));
        $logo_shell_radius = max(12, (int) round($logo_outer_size / 3));

        if ($font_path && function_exists('imagettfbbox')) {
            $label = $this->fit_map_preview_text_to_width($label, $font_size, $font_path, $max_text_width);
            $text_width = $this->get_map_preview_ttf_text_width($label, $font_size, $font_path);
        } else {
            $max_characters = max(10, (int) floor($max_text_width / 8));
            if (strlen($label) > $max_characters) {
                $label = substr($label, 0, $max_characters - 3) . '...';
            }

            $text_width = max(90, strlen(remove_accents($label)) * 8);
        }

        $bubble_width = max(168, min(300, $text_width + ($padding_x * 2)));
        $bubble_left = (int) round(min($canvas_width - $bubble_width - 24, max(24, $point['x'] + 22)));
        $bubble_top = (int) round(max(28, min($canvas_height - $bubble_height - 190, $point['y'] - 56)));
        $bubble_right = $bubble_left + $bubble_width;
        $bubble_bottom = $bubble_top + $bubble_height;
        $connector_end_x = $bubble_left;
        $connector_end_y = $bubble_top + (int) round($bubble_height / 2);

        imagesetthickness($canvas, 3);
        imageline(
            $canvas,
            (int) round($point['x']),
            (int) round($point['y']),
            $connector_end_x,
            $connector_end_y,
            $connector_color
        );
        imagesetthickness($canvas, 1);

        if ($logo_id > 0) {
            $logo_path = (string) get_attached_file($logo_id);
            $logo_resource = $this->create_map_preview_image_resource_from_path($logo_path);

            $this->draw_map_preview_rounded_rectangle(
                $canvas,
                $logo_left,
                $logo_top,
                $logo_left + $logo_outer_size,
                $logo_top + $logo_outer_size,
                $logo_shell_radius,
                $outline_color,
                true
            );

            if ($logo_resource) {
                $logo_padding = max(6, (int) round($logo_outer_size * 0.14));
                $this->draw_map_preview_contain_image(
                    $canvas,
                    $logo_resource,
                    $logo_left + $logo_padding,
                    $logo_top + $logo_padding,
                    $logo_outer_size - ($logo_padding * 2),
                    $logo_outer_size - ($logo_padding * 2)
                );
                imagedestroy($logo_resource);
            } else {
                imagefilledellipse($canvas, (int) round($point['x']), (int) round($point['y']), $radius_outer * 2, $radius_outer * 2, $outline_color);
                imagefilledellipse($canvas, (int) round($point['x']), (int) round($point['y']), $radius_inner * 2, $radius_inner * 2, $fill_color);
            }
        } else {
            imagefilledellipse($canvas, (int) round($point['x']), (int) round($point['y']), $radius_outer * 2, $radius_outer * 2, $outline_color);
            imagefilledellipse($canvas, (int) round($point['x']), (int) round($point['y']), $radius_inner * 2, $radius_inner * 2, $fill_color);
        }

        $this->draw_map_preview_rounded_rectangle($canvas, $bubble_left, $bubble_top, $bubble_right, $bubble_bottom, $bubble_radius, $outline_color, true);
        $this->draw_map_preview_rounded_rectangle($canvas, $bubble_left, $bubble_top, $bubble_right, $bubble_bottom, $bubble_radius, $connector_color, false);
        $this->draw_map_preview_text(
            $canvas,
            $bubble_left + $padding_x,
            $bubble_top + 24,
            $label,
            $font_size,
            $text_color,
            $bubble_width - ($padding_x * 2)
        );
    }

    private function apply_map_preview_overlay($canvas, $post_id, $address, $camera, $geometry_payload = false) {
        $width = imagesx($canvas);
        $height = imagesy($canvas);
        $viewport = (is_array($camera) && !empty($camera['viewport'])) ? $camera['viewport'] : [
            'top_left_x' => 0,
            'top_left_y' => 0,
        ];
        $zoom = (is_array($camera) && isset($camera['zoom'])) ? $this->clamp_preview_zoom($camera['zoom']) : $this->clamp_preview_zoom(get_option('feu_einsatz_map_zoom', 16));
        $station_feature = $this->get_map_preview_station_feature();
        if (!$geometry_payload) {
            $geometry_payload = $this->get_map_preview_geometry($post_id);
        }
        $segments = $this->normalize_map_preview_geometry(
            is_array($geometry_payload) && 'radius' !== ($geometry_payload['highlight_mode'] ?? '') && !empty($geometry_payload['geometry']) ? $geometry_payload['geometry'] : []
        );

        $panel_color = imagecolorallocatealpha($canvas, 255, 255, 255, 18);
        $panel_border = imagecolorallocatealpha($canvas, 15, 23, 42, 84);
        $text_title = imagecolorallocate($canvas, 15, 23, 42);
        $text_subtitle = imagecolorallocate($canvas, 51, 65, 85);
        $attribution_panel = imagecolorallocate($canvas, 238, 240, 243);
        $attribution_border = imagecolorallocate($canvas, 180, 188, 200);
        $attribution_text_color = imagecolorallocate($canvas, 60, 72, 88);
        $road_stroke_width = $this->get_map_preview_stroke_width();
        $pedestrian_stroke_width = $this->get_map_preview_pedestrian_stroke_width();
        $road_glow_width = $road_stroke_width + 6;
        $pedestrian_glow_width = $pedestrian_stroke_width + 3;
        $station_fill = imagecolorallocate($canvas, 10, 75, 120);
        $station_outline = imagecolorallocatealpha($canvas, 255, 255, 255, 12);
        $station_text = imagecolorallocate($canvas, 15, 23, 42);
        $station_connector = imagecolorallocatealpha($canvas, 255, 255, 255, 52);
        $projected_segments = [];

        foreach ($segments as $segment) {
            $projected_points = [];

            foreach ($segment['points'] as $point) {
                $projected_points[] = $this->get_map_preview_screen_point((float) $point[0], (float) $point[1], $viewport, $zoom);
            }

            if (count($projected_points) < 2) {
                continue;
            }

            $projected_segments[] = [
                'points' => $projected_points,
                'kind' => $segment['kind'],
            ];
        }

        usort($projected_segments, static function($left, $right) {
            return ('pedestrian' === $left['kind'] ? 1 : 0) <=> ('pedestrian' === $right['kind'] ? 1 : 0);
        });

        $projected_area = [];
        foreach ((array) ($geometry_payload['area_geometry'] ?? []) as $point) {
            if (!isset($point['lat'], $point['lng']) || !is_numeric($point['lat']) || !is_numeric($point['lng'])) {
                continue;
            }
            $projected = $this->get_map_preview_screen_point((float) $point['lat'], (float) $point['lng'], $viewport, $zoom);
            $projected_area[] = ['x' => $projected['x'], 'y' => $projected['y']];
        }

        if (count($projected_area) >= 3) {
            $area_fill = $this->allocate_map_preview_highlight_color($canvas, 96);
            $area_stroke = $this->allocate_map_preview_highlight_color($canvas, 16);
            $area_polygon = [];
            foreach ($projected_area as $point) {
                $area_polygon[] = (int) round($point['x']);
                $area_polygon[] = (int) round($point['y']);
            }
            imagefilledpolygon($canvas, $area_polygon, $area_fill);
            $closed_area = $projected_area;
            $closed_area[] = $projected_area[0];
            $this->draw_map_preview_polyline($canvas, $closed_area, $area_stroke, 3);
        }

        $ss = 2;

        $glow_layer = imagecreatetruecolor($width * $ss, $height * $ss);
        imagealphablending($glow_layer, false);
        imagesavealpha($glow_layer, true);
        imagefill($glow_layer, 0, 0, imagecolorallocatealpha($glow_layer, 0, 0, 0, 127));
        $glow_color = imagecolorallocatealpha($glow_layer, 255, 255, 255, 34);

        foreach ($projected_segments as $segment) {
            $is_pedestrian = 'pedestrian' === $segment['kind'];
            $pts2x = array_map(static fn($p) => ['x' => $p['x'] * $ss, 'y' => $p['y'] * $ss], $segment['points']);
            $this->draw_map_preview_polyline(
                $glow_layer, $pts2x, $glow_color,
                ($is_pedestrian ? $pedestrian_glow_width : $road_glow_width) * $ss,
                $is_pedestrian
            );
        }

        $glow_aa = imagecreatetruecolor($width, $height);
        imagealphablending($glow_aa, false);
        imagesavealpha($glow_aa, true);
        imagefill($glow_aa, 0, 0, imagecolorallocatealpha($glow_aa, 0, 0, 0, 127));
        imagecopyresampled($glow_aa, $glow_layer, 0, 0, 0, 0, $width, $height, $width * $ss, $height * $ss);
        imagedestroy($glow_layer);
        imagealphablending($canvas, true);
        imagecopy($canvas, $glow_aa, 0, 0, 0, 0, $width, $height);
        imagedestroy($glow_aa);

        $hl_layer = imagecreatetruecolor($width * $ss, $height * $ss);
        imagealphablending($hl_layer, false);
        imagesavealpha($hl_layer, true);
        imagefill($hl_layer, 0, 0, imagecolorallocatealpha($hl_layer, 0, 0, 0, 127));
        imagealphablending($hl_layer, true);
        $road_hl_color = $this->allocate_map_preview_highlight_color($hl_layer, 10);
        $ped_hl_color  = $this->allocate_map_preview_highlight_color($hl_layer, 18);

        foreach ($projected_segments as $segment) {
            $is_pedestrian = 'pedestrian' === $segment['kind'];
            $pts2x = array_map(static fn($p) => ['x' => $p['x'] * $ss, 'y' => $p['y'] * $ss], $segment['points']);
            $this->draw_map_preview_polyline(
                $hl_layer, $pts2x,
                $is_pedestrian ? $ped_hl_color : $road_hl_color,
                ($is_pedestrian ? $pedestrian_stroke_width : $road_stroke_width) * $ss,
                $is_pedestrian
            );
        }

        $hl_aa = imagecreatetruecolor($width, $height);
        imagealphablending($hl_aa, false);
        imagesavealpha($hl_aa, true);
        imagefill($hl_aa, 0, 0, imagecolorallocatealpha($hl_aa, 0, 0, 0, 127));
        imagecopyresampled($hl_aa, $hl_layer, 0, 0, 0, 0, $width, $height, $width * $ss, $height * $ss);
        imagedestroy($hl_layer);
        imagealphablending($canvas, true);
        imagecopy($canvas, $hl_aa, 0, 0, 0, 0, $width, $height);
        imagedestroy($hl_aa);

        $radius_label_anchor = null;
        if (
            is_array($geometry_payload)
            && 'radius' === ($geometry_payload['highlight_mode'] ?? '')
        ) {
            // The generation context can contain freshly verified address
            // coordinates before the next request reads post meta again.
            // Prefer those so the image circle never falls back to the old
            // street-centre position.
            $latitude = $geometry_payload['highlight_latitude'] ?? get_post_meta($post_id, '_feu_einsatz_latitude', true);
            $longitude = $geometry_payload['highlight_longitude'] ?? get_post_meta($post_id, '_feu_einsatz_longitude', true);
            if (is_numeric($latitude) && is_numeric($longitude)) {
                $radius_meters = max(20, min(5000, absint($geometry_payload['highlight_radius_meters'] ?? 100)));
                $center_point = $this->get_map_preview_screen_point((float) $latitude, (float) $longitude, $viewport, $zoom);
                $edge_point_y = $this->get_map_preview_screen_point((float) $latitude + ($radius_meters / 111320), (float) $longitude, $viewport, $zoom);
                $edge_point_x = $this->get_map_preview_screen_point((float) $latitude, (float) $longitude + ($radius_meters / max(1, 111320 * cos(deg2rad((float) $latitude)))), $viewport, $zoom);
                $radius_pixels_y = max(6, abs((int) round($edge_point_y['y'] - $center_point['y'])));
                $radius_pixels_x = max(6, abs((int) round($edge_point_x['x'] - $center_point['x'])));
                $radius_fill = $this->allocate_map_preview_highlight_color($canvas, 96);
                $radius_stroke = $this->allocate_map_preview_highlight_color($canvas, 18);
                imagefilledellipse($canvas, (int) round($center_point['x']), (int) round($center_point['y']), $radius_pixels_x * 2, $radius_pixels_y * 2, $radius_fill);
                imagesetthickness($canvas, 3);
                imageellipse($canvas, (int) round($center_point['x']), (int) round($center_point['y']), $radius_pixels_x * 2, $radius_pixels_y * 2, $radius_stroke);
                imagesetthickness($canvas, 1);
                $radius_label_anchor = [
                    'mid_x' => $center_point['x'],
                    'mid_y' => $center_point['y'],
                    'x' => $center_point['x'],
                    'y' => $center_point['y'] - $radius_pixels_y - 32,
                ];
            }
        }

        $incident_latitude = is_array($geometry_payload)
            ? ($geometry_payload['highlight_latitude'] ?? get_post_meta($post_id, '_feu_einsatz_latitude', true))
            : get_post_meta($post_id, '_feu_einsatz_latitude', true);
        $incident_longitude = is_array($geometry_payload)
            ? ($geometry_payload['highlight_longitude'] ?? get_post_meta($post_id, '_feu_einsatz_longitude', true))
            : get_post_meta($post_id, '_feu_einsatz_longitude', true);
        $incident_label_anchor = null;
        if (false !== ($geometry_payload['show_marker'] ?? true) && 'radius' !== ($geometry_payload['highlight_mode'] ?? '') && is_numeric($incident_latitude) && is_numeric($incident_longitude)) {
            $incident_point = $this->get_map_preview_screen_point((float) $incident_latitude, (float) $incident_longitude, $viewport, $zoom);
            $incident_fill = $this->allocate_map_preview_highlight_color($canvas, 0);
            $incident_outline = imagecolorallocate($canvas, 255, 255, 255);
            imagefilledellipse($canvas, (int) round($incident_point['x']), (int) round($incident_point['y']), 26, 26, $incident_outline);
            imagefilledellipse($canvas, (int) round($incident_point['x']), (int) round($incident_point['y']), 16, 16, $incident_fill);
            $incident_label_anchor = [
                'mid_x' => $incident_point['x'],
                'mid_y' => $incident_point['y'],
                'x' => $incident_point['x'],
                'y' => $incident_point['y'] - 46,
            ];
        }

        $is_radius_highlight = is_array($geometry_payload) && 'radius' === ($geometry_payload['highlight_mode'] ?? '');
        $street_label = $this->build_map_preview_street_label($post_id, $address, $is_radius_highlight ? 'radius' : '');

        if ('' !== $street_label) {
            $street_label_anchor = $incident_label_anchor
                ?: ($is_radius_highlight
                    ? $radius_label_anchor
                    : $this->get_map_preview_label_anchor_from_projected_segments($projected_segments, $width, $height));

            if (is_array($street_label_anchor)) {
                $street_label_position = $this->get_map_preview_street_label_position();

                if ('auto' !== $street_label_position) {
                    $fixed_anchor = $this->get_map_preview_fixed_anchor($street_label_position, $width, $height);
                    $street_label_anchor['x'] = $fixed_anchor['x'];
                    $street_label_anchor['y'] = $fixed_anchor['y'];
                }

                $street_label_fill = $this->allocate_map_preview_highlight_color($canvas, 12);
                $street_label_outline = imagecolorallocatealpha($canvas, 255, 255, 255, 48);
                $street_label_connector = imagecolorallocatealpha($canvas, 255, 255, 255, 68);

                $this->draw_map_preview_street_label_bubble(
                    $canvas,
                    $street_label,
                    $street_label_anchor,
                    $street_label_fill,
                    imagecolorallocate($canvas, 255, 255, 255),
                    $street_label_outline,
                    $street_label_connector,
                    true,
                    $projected_segments
                );
            }
        }

        if (
            is_array($station_feature)
            && isset($station_feature['latitude'], $station_feature['longitude'])
            && is_numeric($station_feature['latitude'])
            && is_numeric($station_feature['longitude'])
        ) {
            $station_point = $this->get_map_preview_screen_point(
                (float) $station_feature['latitude'],
                (float) $station_feature['longitude'],
                $viewport,
                $zoom
            );

            $this->draw_map_preview_station_marker(
                $canvas,
                $station_feature,
                $station_point,
                $station_fill,
                $station_outline,
                $station_text,
                $station_connector
            );
        }

        $show_panel = $this->is_map_preview_info_panel_enabled();
        $show_panel_heading = $this->is_map_preview_panel_heading_enabled();
        $show_panel_address = $this->is_map_preview_panel_address_enabled();

        if ($show_panel && ($show_panel_heading || $show_panel_address)) {
            $panel_width = min(600, max(260, $width - 36));
            $panel_height = ($show_panel_heading && $show_panel_address) ? 100 : 62;
            $panel = $this->get_map_preview_box_coordinates($this->get_map_preview_panel_position(), $width, $height, $panel_width, $panel_height, 24);
            $text_x = $panel['left'] + 20;
            $text_y = $panel['top'] + ($show_panel_heading ? 37 : 38);

            imagefilledrectangle($canvas, $panel['left'], $panel['top'], $panel['right'], $panel['bottom'], $panel_color);
            imagerectangle($canvas, $panel['left'], $panel['top'], $panel['right'], $panel['bottom'], $panel_border);

            if ($show_panel_heading) {
                $this->draw_map_preview_text(
                    $canvas,
                    $text_x,
                    $text_y,
                    $this->get_map_preview_heading(),
                    20,
                    $text_title,
                    $panel_width - 44
                );
                $text_y += 32;
            }

            if ($show_panel_address) {
                $this->draw_map_preview_text(
                    $canvas,
                    $text_x,
                    $text_y,
                    $address,
                    15,
                    $text_subtitle,
                    $panel_width - 44
                );
            }
        }

        $font_path = $this->get_map_preview_font_path();
        $attribution_text = $this->get_map_preview_attribution_text();
        $attribution_font_size = 13;
        $attribution_max_width = 460;
        $attribution_padding_x = 12;
        $attribution_box_height = 30;
        $attribution_margin = 18;

        if (!$this->is_map_preview_attribution_enabled()) {
            return;
        }

        $attribution_text = $this->fit_map_preview_text_to_width($attribution_text, $attribution_font_size, $font_path, $attribution_max_width);

        if ($font_path && function_exists('imagettftext')) {
            $attribution_text_width = $this->get_map_preview_ttf_text_width($attribution_text, $attribution_font_size, $font_path);
            $attribution_box_width = max(280, $attribution_text_width + ($attribution_padding_x * 2));
            $attribution_box = $this->get_map_preview_box_coordinates($this->get_map_preview_attribution_position(), $width, $height, $attribution_box_width, $attribution_box_height, $attribution_margin);

            imagealphablending($canvas, true);
            imagefilledrectangle(
                $canvas,
                $attribution_box['left'],
                $attribution_box['top'],
                $attribution_box['right'],
                $attribution_box['bottom'],
                $attribution_panel
            );
            imagerectangle(
                $canvas,
                $attribution_box['left'],
                $attribution_box['top'],
                $attribution_box['right'],
                $attribution_box['bottom'],
                $attribution_border
            );

            $this->draw_map_preview_text(
                $canvas,
                $attribution_box['left'] + $attribution_padding_x,
                $attribution_box['top'] + 20,
                $attribution_text,
                $attribution_font_size,
                $attribution_text_color,
                $attribution_max_width
            );
        } else {
            $fallback_font = 4;
            $attribution_text = str_replace('©', '(c)', $attribution_text);
            $fallback_text_width = imagefontwidth($fallback_font) * strlen($attribution_text);
            $fallback_text_height = imagefontheight($fallback_font);
            $fallback_box_width = $fallback_text_width + 24;
            $fallback_box_height = $fallback_text_height + 14;
            $fallback_box = $this->get_map_preview_box_coordinates($this->get_map_preview_attribution_position(), $width, $height, $fallback_box_width, $fallback_box_height, $attribution_margin);

            imagefilledrectangle(
                $canvas,
                $fallback_box['left'],
                $fallback_box['top'],
                $fallback_box['right'],
                $fallback_box['bottom'],
                $attribution_panel
            );
            imagerectangle(
                $canvas,
                $fallback_box['left'],
                $fallback_box['top'],
                $fallback_box['right'],
                $fallback_box['bottom'],
                $attribution_border
            );
            imagestring(
                $canvas,
                $fallback_font,
                $fallback_box['left'] + 12,
                $fallback_box['top'] + 7,
                $attribution_text,
                $attribution_text_color
            );
        }
    }

    private function encode_generated_map_canvas_as_png($canvas) {
        if (!is_resource($canvas) && !is_object($canvas)) {
            return new WP_Error(
                'feu_einsatz_map_preview_canvas_missing',
                __('Die Kartenvorschau konnte nicht in ein Bild umgewandelt werden.', 'feuer-einsatzberichte')
            );
        }

        ob_start();
        imagepng($canvas, null, 6);
        $contents = ob_get_clean();

        if (false === $contents || '' === $contents) {
            return new WP_Error(
                'feu_einsatz_map_preview_png_failed',
                __('Die Kartenvorschau konnte nicht als PNG gespeichert werden.', 'feuer-einsatzberichte')
            );
        }

        return $contents;
    }

    private function store_generated_map_canvas_as_attachment($post_id, $canvas) {
        $contents = $this->encode_generated_map_canvas_as_png($canvas);

        if (is_wp_error($contents)) {
            return $contents;
        }

        return $this->store_generated_map_preview_attachment($post_id, $contents, 'png', 'image/png');
    }

    private function store_generated_map_canvas_as_preview_file($post_id, $canvas) {
        $contents = $this->encode_generated_map_canvas_as_png($canvas);

        if (is_wp_error($contents)) {
            return $contents;
        }

        return $this->store_generated_map_preview_file($post_id, $contents, 'png');
    }

    private function build_svg_map_preview($post_id, $address, $coordinates, $geometry_payload = false) {
        if (!$geometry_payload) {
            $geometry_payload = $this->get_map_preview_geometry($post_id);
        }
        $station_feature = $this->get_map_preview_station_feature();
        $segments = $this->normalize_map_preview_geometry(
            is_array($geometry_payload) && 'radius' !== ($geometry_payload['highlight_mode'] ?? '') && !empty($geometry_payload['geometry']) ? $geometry_payload['geometry'] : []
        );
        $is_radius_highlight = is_array($geometry_payload) && 'radius' === ($geometry_payload['highlight_mode'] ?? '');
        $radius_meters = $is_radius_highlight
            ? max(20, min(5000, absint($geometry_payload['highlight_radius_meters'] ?? 100)))
            : 0;
        $width = 1200;
        $height = 630;
        $padding = 56;
        $all_points = [];

        foreach ($segments as $segment) {
            foreach ($segment['points'] as $point) {
                $all_points[] = [(float) $point[0], (float) $point[1]];
            }
        }

        $area_points = [];
        foreach ((array) ($geometry_payload['area_geometry'] ?? []) as $point) {
            if (isset($point['lat'], $point['lng']) && is_numeric($point['lat']) && is_numeric($point['lng'])) {
                $area_points[] = [(float) $point['lat'], (float) $point['lng']];
                $all_points[] = [(float) $point['lat'], (float) $point['lng']];
            }
        }

        if ($is_radius_highlight && isset($coordinates['lat'], $coordinates['lng'])) {
            $radius_latitude = $radius_meters / 111320;
            $radius_longitude = $radius_meters / max(1, 111320 * cos(deg2rad((float) $coordinates['lat'])));
            $all_points[] = [(float) $coordinates['lat'] - $radius_latitude, (float) $coordinates['lng']];
            $all_points[] = [(float) $coordinates['lat'] + $radius_latitude, (float) $coordinates['lng']];
            $all_points[] = [(float) $coordinates['lat'], (float) $coordinates['lng'] - $radius_longitude];
            $all_points[] = [(float) $coordinates['lat'], (float) $coordinates['lng'] + $radius_longitude];
        }

        if (isset($coordinates['lat'], $coordinates['lng']) && is_numeric($coordinates['lat']) && is_numeric($coordinates['lng'])) {
            $all_points[] = [(float) $coordinates['lat'], (float) $coordinates['lng']];
        }

        if (
            is_array($station_feature)
            && isset($station_feature['latitude'], $station_feature['longitude'])
            && is_numeric($station_feature['latitude'])
            && is_numeric($station_feature['longitude'])
        ) {
            $all_points[] = [
                (float) $station_feature['latitude'],
                (float) $station_feature['longitude'],
            ];
        }

        if (empty($all_points)) {
            $lat = (float) $coordinates['lat'];
            $lng = (float) $coordinates['lng'];
            $delta = 0.0028;
            $all_points[] = [$lat - $delta, $lng - $delta];
            $all_points[] = [$lat + $delta, $lng + $delta];
        }

        $lats = array_column($all_points, 0);
        $lngs = array_column($all_points, 1);
        $min_lat = min($lats);
        $max_lat = max($lats);
        $min_lng = min($lngs);
        $max_lng = max($lngs);

        if ($min_lat === $max_lat) {
            $min_lat -= 0.001;
            $max_lat += 0.001;
        }

        if ($min_lng === $max_lng) {
            $min_lng -= 0.001;
            $max_lng += 0.001;
        }

        $lat_padding = ($max_lat - $min_lat) * 0.15;
        $lng_padding = ($max_lng - $min_lng) * 0.15;
        $min_lat -= $lat_padding;
        $max_lat += $lat_padding;
        $min_lng -= $lng_padding;
        $max_lng += $lng_padding;

        $project_point = static function($lat, $lng) use ($min_lat, $max_lat, $min_lng, $max_lng, $width, $height, $padding) {
            $usable_width = $width - ($padding * 2);
            $usable_height = $height - ($padding * 2);
            $x = $padding + ((($lng - $min_lng) / ($max_lng - $min_lng)) * $usable_width);
            $y = $padding + ((1 - (($lat - $min_lat) / ($max_lat - $min_lat))) * $usable_height);

            return [round($x, 2), round($y, 2)];
        };

        $projected_segments = [];
        $svg_halos = [];
        $svg_lines = [];
        $highlight_hex = $this->get_map_preview_highlight_hex_color();
        $font_css_stack = $this->get_map_preview_font_css_stack();
        $road_stroke_width = $this->get_map_preview_stroke_width();
        $pedestrian_stroke_width = $this->get_map_preview_pedestrian_stroke_width();
        $road_glow_width = $road_stroke_width + 6;
        $pedestrian_glow_width = $pedestrian_stroke_width + 3;
        $radius_svg_markup = '';
        $radius_label_anchor = null;
        $area_svg_markup = '';

        if ($is_radius_highlight && isset($coordinates['lat'], $coordinates['lng'])) {
            $radius_center = $project_point((float) $coordinates['lat'], (float) $coordinates['lng']);
            $radius_edge_y = $project_point((float) $coordinates['lat'] + ($radius_meters / 111320), (float) $coordinates['lng']);
            $radius_edge_x = $project_point((float) $coordinates['lat'], (float) $coordinates['lng'] + ($radius_meters / max(1, 111320 * cos(deg2rad((float) $coordinates['lat'])))));
            $radius_pixels_y = max(8, abs($radius_edge_y[1] - $radius_center[1]));
            $radius_pixels_x = max(8, abs($radius_edge_x[0] - $radius_center[0]));
            $radius_svg_markup = '<ellipse cx="' . esc_attr($radius_center[0]) . '" cy="' . esc_attr($radius_center[1]) . '" rx="' . esc_attr($radius_pixels_x) . '" ry="' . esc_attr($radius_pixels_y) . '" fill="' . esc_attr($highlight_hex) . '" fill-opacity="0.18" stroke="' . esc_attr($highlight_hex) . '" stroke-width="3" stroke-opacity="0.92" />';
            $radius_label_anchor = [
                'mid_x' => $radius_center[0],
                'mid_y' => $radius_center[1],
                'x' => $radius_center[0],
                'y' => $radius_center[1] - $radius_pixels_y - 32,
            ];
        }

        $incident_marker_markup = '';
        $incident_label_anchor = null;
        if (false !== ($geometry_payload['show_marker'] ?? true) && !$is_radius_highlight && isset($coordinates['lat'], $coordinates['lng']) && is_numeric($coordinates['lat']) && is_numeric($coordinates['lng'])) {
            $incident_point = $project_point((float) $coordinates['lat'], (float) $coordinates['lng']);
            $incident_label_anchor = [
                'mid_x' => $incident_point[0],
                'mid_y' => $incident_point[1],
                'x' => $incident_point[0],
                'y' => $incident_point[1] - 46,
            ];
            $incident_marker_markup = '<g><circle cx="' . $incident_point[0] . '" cy="' . $incident_point[1] . '" r="13" fill="#ffffff" /><circle cx="' . $incident_point[0] . '" cy="' . $incident_point[1] . '" r="8" fill="' . esc_attr($highlight_hex) . '" /></g>';
        }

        if (count($area_points) >= 3) {
            $area_svg_points = [];
            foreach ($area_points as $point) {
                $projected = $project_point($point[0], $point[1]);
                $area_svg_points[] = $projected[0] . ',' . $projected[1];
            }
            $area_svg_markup = '<polygon points="' . esc_attr(implode(' ', $area_svg_points)) . '" fill="' . esc_attr($highlight_hex) . '" fill-opacity="0.16" stroke="' . esc_attr($highlight_hex) . '" stroke-width="3" stroke-linejoin="round" />';
        }

        foreach ($segments as $segment) {
            $points = [];
            $projected_points = [];

            foreach ($segment['points'] as $point) {
                $projected = $project_point((float) $point[0], (float) $point[1]);
                $points[] = $projected[0] . ',' . $projected[1];
                $projected_points[] = [
                    'x' => (float) $projected[0],
                    'y' => (float) $projected[1],
                ];
            }

            if (count($points) > 1) {
                $polyline = implode(' ', $points);
                $is_pedestrian = 'pedestrian' === $segment['kind'];
                $dash_attr = $is_pedestrian ? ' stroke-dasharray="18 12"' : '';
                $svg_halos[] = '<polyline points="' . $polyline . '" fill="none" stroke="#ffffff" stroke-width="' . ($is_pedestrian ? $pedestrian_glow_width : $road_glow_width) . '" stroke-linecap="round" stroke-linejoin="round" opacity="0.72"' . $dash_attr . ' />';
                $svg_lines[] = '<polyline points="' . $polyline . '" fill="none" stroke="' . esc_attr($highlight_hex) . '" stroke-width="' . ($is_pedestrian ? $pedestrian_stroke_width : $road_stroke_width) . '" stroke-linecap="round" stroke-linejoin="round" opacity="0.96"' . $dash_attr . ' />';
                $projected_segments[] = [
                    'points' => $projected_points,
                    'kind' => $segment['kind'],
                ];
            }
        }

        $safe_title = esc_html(get_the_title($post_id));
        $safe_address = esc_html($address);
        $safe_heading = esc_html($this->get_map_preview_heading());
        $safe_attribution = esc_html($this->get_map_preview_attribution_text());
        $street_label = $this->build_map_preview_street_label($post_id, $address, $is_radius_highlight ? 'radius' : '');
        $street_label_markup = '';
        $station_markup = '';
        $panel_markup = '';
        $attribution_markup = '';
        $grid_lines = [];

        for ($i = 1; $i <= 5; $i++) {
            $grid_x = round(($width / 6) * $i, 2);
            $grid_y = round(($height / 6) * $i, 2);
            $grid_lines[] = '<line x1="' . $grid_x . '" y1="0" x2="' . $grid_x . '" y2="' . $height . '" stroke="#0d243f" stroke-opacity="0.08" stroke-width="1" />';
            $grid_lines[] = '<line x1="0" y1="' . $grid_y . '" x2="' . $width . '" y2="' . $grid_y . '" stroke="#0d243f" stroke-opacity="0.08" stroke-width="1" />';
        }

        if ('' !== $street_label) {
            $street_label_anchor = $incident_label_anchor
                ?: ($is_radius_highlight
                    ? $radius_label_anchor
                    : $this->get_map_preview_label_anchor_from_projected_segments($projected_segments, $width, $height));

            if (is_array($street_label_anchor)) {
                $street_label_position = $this->get_map_preview_street_label_position();

                if ('auto' !== $street_label_position) {
                    $fixed_anchor = $this->get_map_preview_fixed_anchor($street_label_position, $width, $height);
                    $street_label_anchor['x'] = $fixed_anchor['x'];
                    $street_label_anchor['y'] = $fixed_anchor['y'];
                }

                $text_length = function_exists('mb_strlen')
                    ? mb_strlen($street_label, 'UTF-8')
                    : strlen($street_label);
                $bubble_width = max(150, min($width - 48, (int) round(($text_length * 9.8) + 34)));
                $bubble_height = 40;
                $placement = FEU_Einsatz_Template_Helpers::choose_map_label_position($projected_segments, $width, $height - 190, $bubble_width, $bubble_height, $street_label_anchor);
                $street_label_anchor['x'] = $placement['x'];
                $street_label_anchor['y'] = $placement['y'];
                $bubble_x = (int) round($street_label_anchor['x'] - ($bubble_width / 2));
                $bubble_y = (int) round($street_label_anchor['y'] - ($bubble_height / 2));
                $bubble_x = max(24, min($bubble_x, $width - $bubble_width - 24));
                $bubble_y = max(24, min($bubble_y, $height - $bubble_height - 190));
                $bubble_center_x = $bubble_x + ($bubble_width / 2);
                $bubble_center_y = $bubble_y + ($bubble_height / 2);
                $safe_street_label = esc_html($street_label);

                $street_label_markup = '<g>'
                    . '<line x1="' . round($street_label_anchor['mid_x'], 2) . '" y1="' . round($street_label_anchor['mid_y'], 2) . '" x2="' . round($bubble_center_x, 2) . '" y2="' . round($bubble_center_y, 2) . '" stroke="#ffffff" stroke-opacity="0.66" stroke-width="4" stroke-linecap="round" />'
                    . '<rect x="' . $bubble_x . '" y="' . $bubble_y . '" width="' . $bubble_width . '" height="' . $bubble_height . '" rx="0" fill="' . esc_attr($highlight_hex) . '" fill-opacity="0.94" stroke="#ffffff" stroke-opacity="0.42" />'
                    . '<text x="' . ($bubble_x + 16) . '" y="' . ($bubble_y + 25) . '" font-family="' . esc_attr($font_css_stack) . '" font-size="16" font-weight="600" fill="#ffffff">' . $safe_street_label . '</text>'
                    . '</g>';
            }
        }

        if (
            is_array($station_feature)
            && isset($station_feature['latitude'], $station_feature['longitude'])
            && is_numeric($station_feature['latitude'])
            && is_numeric($station_feature['longitude'])
        ) {
            $station_point = $project_point((float) $station_feature['latitude'], (float) $station_feature['longitude']);
            $station_label = esc_html(
                wp_html_excerpt(
                    $this->prepare_map_preview_text((string) ($station_feature['label'] ?? __('Feuerwehrhaus', 'feuer-einsatzberichte'))),
                    28,
                    '...'
                )
            );
            $station_bubble_width = max(170, min(280, (int) round((strlen(remove_accents((string) wp_strip_all_tags($station_label))) * 8.2) + 68)));
            $station_bubble_x = max(24, min((int) round($station_point[0] + 22), $width - $station_bubble_width - 24));
            $station_bubble_y = max(40, min((int) round($station_point[1] - 56), $height - 224));

            $station_markup = '<g>'
                . '<line x1="' . $station_point[0] . '" y1="' . $station_point[1] . '" x2="' . $station_bubble_x . '" y2="' . ($station_bubble_y + 19) . '" stroke="#ffffff" stroke-opacity="0.52" stroke-width="3" stroke-linecap="round" />'
                . '<circle cx="' . $station_point[0] . '" cy="' . $station_point[1] . '" r="16" fill="#ffffff" fill-opacity="0.94" stroke="#0f172a" stroke-opacity="0.12" stroke-width="2" />'
                . '<circle cx="' . $station_point[0] . '" cy="' . $station_point[1] . '" r="8" fill="#0a4b78" />'
                . '<rect x="' . $station_bubble_x . '" y="' . $station_bubble_y . '" width="' . $station_bubble_width . '" height="38" rx="19" fill="#ffffff" fill-opacity="0.94" stroke="#0f172a" stroke-opacity="0.12" />'
                . '<text x="' . ($station_bubble_x + 18) . '" y="' . ($station_bubble_y + 24) . '" font-family="' . esc_attr($font_css_stack) . '" font-size="16" font-weight="700" fill="#0f172a">' . $station_label . '</text>'
                . '</g>';
        }

        $show_panel = $this->is_map_preview_info_panel_enabled();
        $show_panel_heading = $this->is_map_preview_panel_heading_enabled();
        $show_panel_address = $this->is_map_preview_panel_address_enabled();

        if ($show_panel && ($show_panel_heading || $show_panel_address)) {
            $panel_width = 600;
            $panel_height = ($show_panel_heading && $show_panel_address) ? 112 : 74;
            $panel = $this->get_map_preview_box_coordinates($this->get_map_preview_panel_position(), $width, $height, $panel_width, $panel_height, 52);
            $text_y = $panel['top'] + ($show_panel_heading ? 50 : 46);
            $panel_markup = '<g><rect x="' . $panel['left'] . '" y="' . $panel['top'] . '" width="' . $panel_width . '" height="' . $panel_height . '" rx="18" fill="#ffffff" fill-opacity="0.94" stroke="#0f172a" stroke-opacity="0.10" />';

            if ($show_panel_heading) {
                $panel_markup .= '<text x="' . ($panel['left'] + 28) . '" y="' . $text_y . '" font-family="' . esc_attr($font_css_stack) . '" font-size="28" font-weight="700" fill="#0f172a">' . $safe_heading . '</text>';
                $text_y += 40;
            }

            if ($show_panel_address) {
                $panel_markup .= '<text x="' . ($panel['left'] + 28) . '" y="' . $text_y . '" font-family="' . esc_attr($font_css_stack) . '" font-size="20" fill="#334155">' . $safe_address . '</text>';
            }

            $panel_markup .= '</g>';
        }

        if ($this->is_map_preview_attribution_enabled()) {
            $attribution_width = 556;
            $attribution_height = 36;
            $attribution = $this->get_map_preview_box_coordinates($this->get_map_preview_attribution_position(), $width, $height, $attribution_width, $attribution_height, 32);
            $attribution_markup = '<g><rect x="' . $attribution['left'] . '" y="' . $attribution['top'] . '" width="' . $attribution_width . '" height="' . $attribution_height . '" rx="18" fill="#ffffff" fill-opacity="0.94" stroke="#0f172a" stroke-opacity="0.14" />'
                . '<text x="' . ($attribution['right'] - 16) . '" y="' . ($attribution['top'] + 24) . '" font-family="' . esc_attr($font_css_stack) . '" font-size="16" font-weight="700" text-anchor="end" fill="#3c4858">' . $safe_attribution . '</text></g>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<svg viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-labelledby="title desc">'
            . '<title id="title">' . $safe_title . '</title>'
            . '<desc id="desc">' . $safe_address . '</desc>'
            . '<defs>'
            . '<linearGradient id="ebBg" x1="0" y1="0" x2="1" y2="1">'
            . '<stop offset="0%" stop-color="#f8fbff" />'
            . '<stop offset="100%" stop-color="#e7f1fb" />'
            . '</linearGradient>'
            . '<filter id="shadow" x="-20%" y="-20%" width="140%" height="140%">'
            . '<feDropShadow dx="0" dy="12" stdDeviation="18" flood-color="#0f172a" flood-opacity="0.14" />'
            . '</filter>'
            . '</defs>'
            . '<rect width="' . $width . '" height="' . $height . '" rx="28" fill="url(#ebBg)" />'
            . implode('', $grid_lines)
            . '<g filter="url(#shadow)"><rect x="30" y="30" width="' . ($width - 60) . '" height="' . ($height - 60) . '" rx="24" fill="#ffffff" fill-opacity="0.72" stroke="#0d243f" stroke-opacity="0.08" /></g>'
            . '<g>' . $area_svg_markup . $radius_svg_markup . implode('', $svg_halos) . implode('', $svg_lines) . '</g>'
            . $street_label_markup
            . $incident_marker_markup
            . $station_markup
            . $panel_markup
            . $attribution_markup
            . '</svg>';
    }

    private function store_generated_map_preview_attachment($post_id, $contents, $extension = 'svg', $mime_type = 'image/svg+xml') {
        $filename = 'feuer-einsatzberichte-map-' . $post_id . '-' . FEU_Einsatz_Template_Helpers::PUBLIC_MAP_RENDER_REVISION . '-' . time() . '.' . $extension;
        $this->generated_map_upload_subdir = ltrim($this->get_generated_map_upload_subdir($post_id), '/');
        add_filter('upload_dir', [$this, 'filter_generated_map_upload_dir']);
        $upload = wp_upload_bits($filename, null, $contents);
        remove_filter('upload_dir', [$this, 'filter_generated_map_upload_dir']);
        $this->generated_map_upload_subdir = '';

        if (!empty($upload['error'])) {
            return new WP_Error(
                'feu_einsatz_map_preview_store_failed',
                __('Die Kartenvorschau konnte nicht im Upload-Ordner gespeichert werden.', 'feuer-einsatzberichte')
            );
        }

        $attachment_id = wp_insert_attachment(
            [
                'guid' => $upload['url'],
                'post_mime_type' => $mime_type,
                'post_title' => sanitize_file_name(pathinfo($filename, PATHINFO_FILENAME)),
                'post_content' => '',
                'post_status' => 'inherit',
            ],
            $upload['file'],
            $post_id
        );

        if (is_wp_error($attachment_id) || !$attachment_id) {
            @unlink($upload['file']);

            return new WP_Error(
                'feu_einsatz_map_preview_attachment_failed',
                __('Die Kartenvorschau wurde erstellt, konnte aber nicht als Anhang gespeichert werden.', 'feuer-einsatzberichte')
            );
        }

        update_post_meta($attachment_id, self::GENERATED_MAP_ATTACHMENT_META, '1');

        if (0 === strpos((string) $mime_type, 'image/')) {
            $attachment_metadata = wp_generate_attachment_metadata($attachment_id, $upload['file']);

            if (!is_wp_error($attachment_metadata) && !empty($attachment_metadata)) {
                wp_update_attachment_metadata($attachment_id, $attachment_metadata);
            }
        }

        return (int) $attachment_id;
    }

    private function store_generated_map_preview_file($post_id, $contents, $extension = 'svg') {
        $storage = $this->get_generated_map_storage_paths($post_id);

        if (is_wp_error($storage)) {
            return $storage;
        }

        $preview_dir = $storage['dir'];
        $preview_url_base = $storage['url'];

        if (!wp_mkdir_p($preview_dir)) {
            return new WP_Error(
                'feu_einsatz_map_preview_directory_failed',
                __('Der Ordner für die Kartenvorschau konnte nicht angelegt werden.', 'feuer-einsatzberichte')
            );
        }

        $preview_file = trailingslashit($preview_dir) . 'feuer-einsatzberichte-map-preview-' . $post_id . '-' . FEU_Einsatz_Template_Helpers::PUBLIC_MAP_RENDER_REVISION . '.' . $extension;
        $bytes_written = file_put_contents($preview_file, $contents);

        if (false === $bytes_written) {
            return new WP_Error(
                'feu_einsatz_map_preview_write_failed',
                __('Die lokale Kartenvorschau konnte nicht gespeichert werden.', 'feuer-einsatzberichte')
            );
        }

        update_post_meta($post_id, self::GENERATED_MAP_PREVIEW_FILE_META, $preview_file);
        update_post_meta($post_id, self::GENERATED_MAP_PREVIEW_URL_META, trailingslashit($preview_url_base) . wp_basename($preview_file));
        update_post_meta($post_id, self::GENERATED_MAP_PREVIEW_REVISION_META, FEU_Einsatz_Template_Helpers::PUBLIC_MAP_RENDER_REVISION . '-' . wp_generate_uuid4());
        $this->report_share->invalidate_share_card_cache((int) $post_id);

        return [
            'attachment_id' => 0,
            'url' => get_post_meta($post_id, self::GENERATED_MAP_PREVIEW_URL_META, true),
            'mode' => 'fallback_file',
        ];
    }

    private function generate_map_image($post_id, $address, $context = []) {
        if ('hidden' === FEU_Einsatz_Template_Helpers::get_report_map_public_precision($post_id)) {
            return new WP_Error(
                'feu_einsatz_map_hidden',
                __('Für diesen Bericht ist keine öffentliche Karte freigegeben.', 'feuer-einsatzberichte')
            );
        }

        $address = trim((string) $address);
        if ('' === $address) {
            return new WP_Error(
                'feu_einsatz_missing_address',
                __('Bitte geben Sie zuerst eine gültige Adresse ein.', 'feuer-einsatzberichte')
            );
        }

        if (FEU_Einsatz_Template_Helpers::report_has_unverified_map_anchor($post_id)) {
            return new WP_Error(
                'feu_einsatz_unverified_map_anchor',
                __('Für Abschnitt oder Radius muss die Hausnummer bestätigt sein. Bitte Adresse prüfen oder genaue Koordinaten eintragen.', 'feuer-einsatzberichte')
            );
        }
        $preview_context = $this->get_map_preview_context($post_id, $context);
        $generated_map_signature = $this->build_generated_map_signature(
            $preview_context['street'] ?? '',
            $preview_context['plz'] ?? '',
            $preview_context['city'] ?? 'Hamburg',
            $post_id
        );
        $coordinates = $preview_context['coordinates'];
        $prefer_local_canvas = !empty($context['prefer_local_canvas']);
        $fast_tile_mode = !empty($context['fast_tile_mode']);

        if (!$coordinates) {
            $coordinates = $this->get_map_image_coordinates($post_id, $address, $context);

            if (is_wp_error($coordinates)) {
                return $coordinates;
            }
        }

        $highlight = FEU_Einsatz_Template_Helpers::get_public_map_highlight(
            $post_id,
            $preview_context['geometry']['geometry'] ?? [],
            $coordinates['lat'] ?? null,
            $coordinates['lng'] ?? null
        );
        if (!$highlight) {
            return new WP_Error('feu_einsatz_missing_public_area', __('Für die gewählte Straßenmarkierung fehlen gültige Geometrien oder Koordinaten.', 'feuer-einsatzberichte'));
        }
        $coordinates = ['lat' => $highlight['latitude'], 'lng' => $highlight['longitude']];
        $geometry_payload = [
            'geometry' => $highlight['geometry'],
            'center' => [$coordinates['lat'], $coordinates['lng']],
            'highlight_mode' => $highlight['mode'],
            'highlight_radius_meters' => $highlight['radius_meters'],
            'highlight_latitude' => $coordinates['lat'],
            'highlight_longitude' => $coordinates['lng'],
            'show_marker' => false,
        ];
        $address = 'radius' === $highlight['mode'] ? __('Ungefährer Einsatzbereich', 'feuer-einsatzberichte') : FEU_Einsatz_Template_Helpers::strip_house_number_from_street($preview_context['street'] ?? '');

        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $map_dimensions = $this->get_map_preview_dimensions();
        $camera = $this->resolve_map_preview_camera(
            $post_id,
            $coordinates,
            $map_dimensions['width'],
            $map_dimensions['height'],
            get_option('feu_einsatz_map_zoom', 16),
            $geometry_payload
        );

        $canvas = false;

        if ($prefer_local_canvas) {
            $canvas = $this->build_local_map_preview_canvas(
                $post_id,
                $address,
                $camera,
                $geometry_payload,
                $map_dimensions['width'],
                $map_dimensions['height']
            );
        } else {
            $canvas = $this->download_static_map_canvas($camera['center'], $camera['zoom'], $map_dimensions['width'], $map_dimensions['height']);

            if (!$canvas) {
                $canvas = $this->download_tile_map_canvas(
                    $camera,
                    $map_dimensions['width'],
                    $map_dimensions['height'],
                    $fast_tile_mode
                        ? [
                            'timeout' => 5,
                            'max_tiles' => 24,
                        ]
                        : [
                            'timeout' => 8,
                            'max_tiles' => 30,
                        ]
                );
            }

            if (!$canvas) {
                $canvas = $this->build_local_map_preview_canvas(
                    $post_id,
                    $address,
                    $camera,
                    $geometry_payload,
                    $map_dimensions['width'],
                    $map_dimensions['height']
                );
            } else {
                $this->apply_map_preview_overlay($canvas, $post_id, $address, $camera, $geometry_payload);
            }
        }

        if ($canvas) {
            $attachment_id = $this->store_generated_map_canvas_as_attachment($post_id, $canvas);

            if (!is_wp_error($attachment_id) && $attachment_id) {
                $assign_as_featured_image = $this->should_assign_generated_map_as_featured_image($post_id);
                imagedestroy($canvas);

                update_post_meta($attachment_id, '_feu_einsatz_public_map_render_revision', FEU_Einsatz_Template_Helpers::PUBLIC_MAP_RENDER_REVISION);
                update_post_meta($attachment_id, '_feu_einsatz_public_map_shape_signature', FEU_Einsatz_Template_Helpers::get_public_map_shape_signature($post_id));
                update_post_meta($post_id, '_feu_einsatz_public_map_shape_signature', FEU_Einsatz_Template_Helpers::get_public_map_shape_signature($post_id));
                if ($assign_as_featured_image) {
                    set_post_thumbnail($post_id, $attachment_id);
                }

                update_post_meta($attachment_id, self::GENERATED_MAP_ATTACHMENT_META, '1');
                update_post_meta($post_id, self::GENERATED_MAP_SIGNATURE_META, $generated_map_signature);
                $this->cleanup_previous_generated_map_thumbnail($post_id, $attachment_id);
                $this->cleanup_generated_map_preview_file($post_id);
                $this->report_share->invalidate_share_card_cache((int) $post_id);

                return [
                    'attachment_id' => (int) $attachment_id,
                    'url' => wp_get_attachment_url($attachment_id),
                    'mode' => $assign_as_featured_image ? 'featured_image' : 'generated_attachment',
                ];
            }

            $png_preview = $this->store_generated_map_canvas_as_preview_file($post_id, $canvas);
            imagedestroy($canvas);

            if (!is_wp_error($png_preview)) {
                update_post_meta($post_id, self::GENERATED_MAP_SIGNATURE_META, $generated_map_signature);
                $this->cleanup_previous_generated_map_thumbnail($post_id);
                $this->report_share->invalidate_share_card_cache((int) $post_id);

                update_post_meta($post_id, '_feu_einsatz_public_map_shape_signature', FEU_Einsatz_Template_Helpers::get_public_map_shape_signature($post_id));
                return $png_preview;
            }
        }

        $svg_preview = $this->store_generated_map_preview_file(
            $post_id,
            $this->build_svg_map_preview($post_id, $address, $coordinates, $geometry_payload)
        );

        if (is_wp_error($svg_preview)) {
            return $svg_preview;
        }

        update_post_meta($post_id, self::GENERATED_MAP_SIGNATURE_META, $generated_map_signature);
        update_post_meta($post_id, '_feu_einsatz_public_map_shape_signature', FEU_Einsatz_Template_Helpers::get_public_map_shape_signature($post_id));
        $this->cleanup_previous_generated_map_thumbnail($post_id);
        $this->report_share->invalidate_share_card_cache((int) $post_id);

        return $svg_preview;
    }
}
