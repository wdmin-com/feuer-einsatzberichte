<?php
if (!defined('ABSPATH')) {
    exit;
}

/** Groups report assets trait methods for the template helper facade. */
trait FEU_Einsatz_Template_Helpers_Report_Assets_Trait {
    public static function find_root_category() {
        $category = get_category_by_slug('einsaetze');

        if ($category instanceof WP_Term) {
            return $category;
        }

        $categories = get_categories([
            'taxonomy' => 'category',
            'hide_empty' => false,
        ]);

        foreach ($categories as $candidate) {
            $normalized_slug = sanitize_title(remove_accents($candidate->slug));
            $normalized_name = sanitize_title(remove_accents($candidate->name));

            if (in_array($normalized_slug, ['einsaetze', 'einsatze'], true) || in_array($normalized_name, ['einsaetze', 'einsatze'], true)) {
                return $candidate;
            }
        }

        return null;
    }

    public static function get_deepest_category($post_id, $root_category_id = 0) {
        static $cache = [];

        $post_id = absint($post_id);
        $root_category_id = absint($root_category_id);
        $cache_key = $post_id . ':' . $root_category_id . ':' . self::get_overview_cache_revision()
            . ':' . (FEU_Einsatz_Report_Taxonomy::enabled() ? 'keywords' : 'legacy');

        if (array_key_exists($cache_key, $cache)) {
            return $cache[$cache_key];
        }

        if (FEU_Einsatz_Report_Taxonomy::enabled()) {
            $keywords = wp_get_object_terms($post_id, FEU_Einsatz_Report_Taxonomy::TAXONOMY);
            if (is_array($keywords) && $keywords) {
                $primary = FEU_Einsatz_Report_Taxonomy::get_primary_term($post_id);
                if ($primary instanceof WP_Term && FEU_Einsatz_Report_Taxonomy::TAXONOMY === $primary->taxonomy) {
                    $cache[$cache_key] = $primary;
                    return $primary;
                }
            }
        }

        if (!$root_category_id) {
            $root_category = self::find_root_category();
            $root_category_id = $root_category ? (int) $root_category->term_id : 0;
        }

        $post_categories = wp_get_post_categories($post_id);
        if (FEU_Einsatz_Report_Taxonomy::enabled()) {
            $post_categories = [];
            $assigned_keywords = wp_get_object_terms($post_id, FEU_Einsatz_Report_Taxonomy::TAXONOMY);
            if (is_array($assigned_keywords)) {
                foreach ($assigned_keywords as $keyword) {
                    if (!($keyword instanceof WP_Term)) {
                        continue;
                    }
                    $legacy_id = absint(get_term_meta(
                        (int) $keyword->term_id,
                        FEU_Einsatz_Report_Taxonomy::LEGACY_TERM_META,
                        true
                    ));
                    if ($legacy_id) {
                        $post_categories[] = $legacy_id;
                    }
                }
            }
        }
        $deepest_category = null;
        $deepest_level = -1;

        foreach ($post_categories as $category_id) {
            if ($root_category_id && (int) $category_id !== $root_category_id && !cat_is_ancestor_of($root_category_id, $category_id)) {
                continue;
            }

            $category = get_category($category_id);

            if (!$category || is_wp_error($category)) {
                continue;
            }

            $level = count(get_ancestors($category_id, 'category'));

            if ($level > $deepest_level) {
                $deepest_level = $level;
                $deepest_category = $category;
            }
        }

        $cache[$cache_key] = $deepest_category;

        return $deepest_category;
    }

    public static function is_generated_map_attachment($attachment_id, $post_id = 0) {
        $attachment_id = absint($attachment_id);
        $post_id = absint($post_id);

        if (!$attachment_id) {
            return false;
        }

        if ('1' === (string) get_post_meta($attachment_id, '_feu_einsatz_generated_map_preview', true)) {
            return true;
        }

        if (
            $post_id > 0
            && $attachment_id === absint(get_post_meta($post_id, '_feu_einsatz_generated_map_thumbnail_id', true))
        ) {
            return true;
        }

        $attached_file = get_attached_file($attachment_id);

        if (!$attached_file) {
            return false;
        }

        $basename = wp_basename($attached_file);

        if (
            $post_id > 0
            && (
                0 === strpos($basename, 'einsatzort-' . $post_id . '-')
                || 0 === strpos($basename, 'feuer-einsatzberichte-map-' . $post_id . '-')
            )
        ) {
            return true;
        }

        return 0 === strpos($basename, 'einsatzort-preview-' . $post_id . '.')
            || 0 === strpos($basename, 'feuer-einsatzberichte-map-preview-' . $post_id . '.')
            || 0 === strpos($basename, 'feuer-einsatzberichte-map-preview-' . $post_id . '-');
    }

    private static function resolve_local_upload_path_from_url($url) {
        $url = trim((string) $url);

        if ('' === $url) {
            return '';
        }

        $upload_dir = wp_upload_dir();
        $baseurl = isset($upload_dir['baseurl']) ? trim((string) $upload_dir['baseurl']) : '';
        $basedir = isset($upload_dir['basedir']) ? trim((string) $upload_dir['basedir']) : '';

        if ('' === $baseurl || '' === $basedir) {
            return '';
        }

        $normalized_url = strtok($url, '?');

        if (!is_string($normalized_url) || '' === $normalized_url || 0 !== strpos($normalized_url, $baseurl)) {
            return '';
        }

        $relative_path = ltrim(substr($normalized_url, strlen($baseurl)), '/');

        if ('' === $relative_path) {
            return '';
        }

        return wp_normalize_path(trailingslashit($basedir) . $relative_path);
    }

    private static function resolve_current_upload_url_from_path($path) {
        $upload_dir = wp_upload_dir();
        $basedir = isset($upload_dir['basedir']) ? rtrim(wp_normalize_path((string) $upload_dir['basedir']), '/') : '';
        $baseurl = isset($upload_dir['baseurl']) ? rtrim((string) $upload_dir['baseurl'], '/') : '';
        $path = wp_normalize_path((string) $path);
        if ('' === $basedir || '' === $baseurl || 0 !== strpos($path, $basedir . '/')) {
            return '';
        }

        return $baseurl . substr($path, strlen($basedir));
    }

    public static function is_public_generated_map_attachment($attachment_id, $post_id) {
        return 'hidden' !== self::get_report_map_public_precision($post_id)
            && !self::report_has_unverified_map_anchor($post_id)
            && self::get_public_map_shape_signature($post_id) === get_post_meta($attachment_id, '_feu_einsatz_public_map_shape_signature', true)
            && self::PUBLIC_MAP_RENDER_REVISION === get_post_meta($attachment_id, '_feu_einsatz_public_map_render_revision', true);
    }

    public static function get_public_map_shape_signature($post_id): string {
        return hash('sha256', wp_json_encode([
            'renderer' => self::PUBLIC_MAP_RENDER_REVISION,
            'incident_label' => self::get_incident_location_label(),
            'highlight' => self::get_report_street_highlight_settings($post_id),
            'precision' => self::get_report_map_public_precision($post_id),
            'street' => get_post_meta($post_id, '_feu_einsatz_strasse', true),
            'postcode' => get_post_meta($post_id, '_feu_einsatz_plz', true),
            'city' => get_post_meta($post_id, '_feu_einsatz_stadt', true),
            'latitude' => get_post_meta($post_id, '_feu_einsatz_latitude', true),
            'longitude' => get_post_meta($post_id, '_feu_einsatz_longitude', true),
            'geometry_revision' => get_post_meta($post_id, FEU_Einsatz_Street_Cache::POST_META_REVISION, true),
            'station_address_revision' => 'house-v2',
            'station' => self::get_station_feature_from_settings(false),
        ]));
    }

    /** File presence only, never permission to publish an old map. */
    public static function has_saved_generated_map_file($post_id): bool {
        $path = (string) get_post_meta($post_id, '_feu_einsatz_generated_map_preview_file', true);
        if ('' !== $path && is_file($path) && is_readable($path) && filesize($path) > 0) {
            return true;
        }
        $attachment_id = absint(get_post_meta($post_id, '_feu_einsatz_generated_map_thumbnail_id', true));
        if (!$attachment_id) {
            $thumbnail_id = get_post_thumbnail_id($post_id);
            $attachment_id = self::is_generated_map_attachment($thumbnail_id, $post_id) ? $thumbnail_id : 0;
        }
        $path = $attachment_id ? (string) get_attached_file($attachment_id) : '';
        return '' !== $path && is_file($path) && is_readable($path) && filesize($path) > 0;
    }

    public static function get_generated_map_preview_public_url($post_id, $allow_local_fallback = true) {
        $post_id = absint($post_id);

        if ($post_id < 1) {
            return '';
        }
        if ('hidden' === self::get_report_map_public_precision($post_id) || self::report_has_unverified_map_anchor($post_id)) {
            return '';
        }

        $preview_url = trim((string) get_post_meta($post_id, '_feu_einsatz_generated_map_preview_url', true));

        $preview_file = trim((string) get_post_meta($post_id, '_feu_einsatz_generated_map_preview_file', true));
        $revision = trim((string) get_post_meta($post_id, '_feu_einsatz_generated_map_preview_revision', true));

        if (('' === $preview_file || !is_file($preview_file)) && '' !== $preview_url) {
            $preview_file = self::resolve_local_upload_path_from_url($preview_url);
        }

        if (0 === strpos($revision, self::PUBLIC_MAP_RENDER_REVISION . '-')
            && self::get_public_map_shape_signature($post_id) === get_post_meta($post_id, '_feu_einsatz_public_map_shape_signature', true)
            && '' !== $preview_file && is_file($preview_file) && is_readable($preview_file) && filesize($preview_file) > 0) {
            $current_url = self::resolve_current_upload_url_from_path($preview_file);
            $public_url = '' !== $current_url ? $current_url : $preview_url;
            if ('' !== $public_url) {
                return add_query_arg('v', $revision, $public_url);
            }
        }

        $generated_attachment_id = absint(get_post_meta($post_id, '_feu_einsatz_generated_map_thumbnail_id', true));

        if ($generated_attachment_id > 0 && self::is_public_generated_map_attachment($generated_attachment_id, $post_id)) {
            $attachment_file = (string) get_attached_file($generated_attachment_id);
            $attachment_url = wp_get_attachment_image_url($generated_attachment_id, 'full');

            if (!$attachment_url) {
                $attachment_url = wp_get_attachment_url($generated_attachment_id);
            }

            if ($attachment_url && '' !== $attachment_file && is_file($attachment_file) && is_readable($attachment_file) && filesize($attachment_file) > 0) {
                return add_query_arg('v', (string) filemtime($attachment_file), (string) $attachment_url);
            }
        }

        return $allow_local_fallback ? self::get_local_public_map_preview_url($post_id) : '';
    }

    /** A cached street preview keeps old reports visible while the PNG worker runs. */
    private static function get_local_public_map_preview_url(int $post_id): string {
        if (1 !== (int) get_option('feu_einsatz_auto_map_image', 1)
            && !get_post_meta($post_id, '_feu_einsatz_generated_map_preview_file', true)
            && !get_post_meta($post_id, '_feu_einsatz_generated_map_thumbnail_id', true)
            && !self::is_generated_map_attachment(get_post_thumbnail_id($post_id), $post_id)) {
            return '';
        }
        // Public reads may serve a safe local SVG, but never enqueue PNG
        // regeneration merely because metadata changed after an update.
        $street = self::strip_house_number_from_street((string) get_post_meta($post_id, '_feu_einsatz_strasse', true));
        $cache = FEU_Einsatz_Street_Cache::get_post_cache($post_id);
        if (!$cache && '' !== $street) {
            $cache = FEU_Einsatz_Street_Cache::get(
                $street,
                (string) get_post_meta($post_id, '_feu_einsatz_plz', true),
                (string) get_post_meta($post_id, '_feu_einsatz_stadt', true)
            );
        }
        $highlight = self::get_public_map_highlight(
            $post_id,
            $cache['geometry'] ?? [],
            get_post_meta($post_id, '_feu_einsatz_latitude', true),
            get_post_meta($post_id, '_feu_einsatz_longitude', true)
        );
        if (!$highlight) {
            return '';
        }
        $markup = self::build_local_map_preview_markup([
            'latitude' => $highlight['latitude'],
            'longitude' => $highlight['longitude'],
            'geometry' => $highlight['geometry'],
            'address' => 'radius' === $highlight['mode'] ? __('Ungefährer Einsatzbereich', 'feuer-einsatzberichte') : $street,
            'show_marker' => false,
            'show_station' => 1 === (int) get_option('feu_einsatz_single_live_map_show_station', 0),
            'station' => self::get_station_feature_from_settings(false),
            'highlight_mode' => $highlight['mode'],
            'highlight_radius_meters' => $highlight['radius_meters'],
            'height' => 500,
        ]);
        $start = strpos($markup, '<svg ');
        $end = strrpos($markup, '</svg>');
        if (false === $start || false === $end) {
            return '';
        }
        $svg = substr($markup, $start, $end + 6 - $start);
        $svg = str_replace('<svg ', '<svg xmlns="http://www.w3.org/2000/svg" ', $svg);
        $svg = preg_replace('/feu-einsatz-map-pattern-\d+/', 'feu-einsatz-map-pattern-' . $post_id, $svg);
        $svg = preg_replace_callback('/&[a-zA-Z][a-zA-Z0-9]+;/', static function ($match) {
            return htmlspecialchars(html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_XML1, 'UTF-8');
        }, $svg);
        $uploads = wp_upload_dir();
        if (!empty($uploads['error'])) {
            return '';
        }
        $relative = 'feuer-einsatzberichte/public-map-previews/' . $post_id . '-' . self::PUBLIC_MAP_RENDER_REVISION . '-' . md5($svg) . '.svg';
        $path = trailingslashit($uploads['basedir']) . $relative;
        if (!is_file($path)) {
            if (!wp_mkdir_p(dirname($path))) {
                return '';
            }
            $temporary = $path . '.' . wp_generate_uuid4() . '.tmp';
            if (strlen($svg) !== file_put_contents($temporary, $svg) || !rename($temporary, $path)) {
                @unlink($temporary);
                return '';
            }
        }
        return trailingslashit($uploads['baseurl']) . $relative;
    }

    public static function get_versioned_attachment_image_url($attachment_id, $size = 'full') {
        $attachment_id = absint($attachment_id);

        if ($attachment_id < 1) {
            return '';
        }

        $image_file = (string) get_attached_file($attachment_id);
        if ('' === $image_file || !is_file($image_file) || !is_readable($image_file) || filesize($image_file) < 1) {
            return '';
        }

        $image_url = wp_get_attachment_image_url($attachment_id, $size);
        $size_file = $image_url ? self::resolve_local_upload_path_from_url($image_url) : '';
        if (!$image_url || ('' !== $size_file && !is_file($size_file))) {
            $image_url = wp_get_attachment_image_url($attachment_id, 'full');
        }

        return $image_url ? add_query_arg('v', (string) filemtime($image_file), $image_url) : '';
    }

    public static function get_card_image_data($post_id, $size = 'medium_large') {
        $post_id = absint($post_id);
        $thumbnail_id = (int) get_post_thumbnail_id($post_id);

        if ($thumbnail_id > 0 && !self::is_generated_map_attachment($thumbnail_id, $post_id)) {
            $image_url = self::get_safe_report_image_url($thumbnail_id, $size);

            if ($image_url) {
                return [
                    'url' => $image_url,
                    'attachment_id' => $thumbnail_id,
                    'is_map' => self::is_generated_map_attachment($thumbnail_id, $post_id),
                ];
            }
        }

        $gallery_ids = self::normalize_related_ids(get_post_meta($post_id, '_feu_einsatz_gallery', true));

        foreach ($gallery_ids as $attachment_id) {
            $attachment_id = absint($attachment_id);

            if ($attachment_id < 1 || self::is_generated_map_attachment($attachment_id, $post_id)) {
                continue;
            }

            $image_url = self::get_safe_report_image_url($attachment_id, $size);

            if ($image_url) {
                return [
                    'url' => $image_url,
                    'attachment_id' => $attachment_id,
                    'is_map' => false,
                ];
            }
        }

        $thumbnail_is_map = $thumbnail_id > 0 && self::is_generated_map_attachment($thumbnail_id, $post_id);
        if ($thumbnail_id > 0 && (!$thumbnail_is_map || self::is_public_generated_map_attachment($thumbnail_id, $post_id))) {
            $image_url = $thumbnail_is_map ? self::get_versioned_attachment_image_url($thumbnail_id, $size) : self::get_safe_report_image_url($thumbnail_id, $size);

            if ($image_url) {
                return [
                    'url' => $image_url,
                    'attachment_id' => $thumbnail_id,
                    'is_map' => $thumbnail_is_map,
                ];
            }
        }

        $preview_url = self::get_generated_map_preview_public_url($post_id);

        if ('' !== $preview_url) {
            return [
                'url' => $preview_url,
                'attachment_id' => 0,
                'is_map' => true,
            ];
        }

        return [
            'url' => '',
            'attachment_id' => 0,
            'is_map' => false,
        ];
    }

    public static function get_single_map_fallback_image_data($post_id, $gallery_ids = [], $size = 'large') {
        $post_id = absint($post_id);
        $thumbnail_id = (int) get_post_thumbnail_id($post_id);

        if ($thumbnail_id > 0 && !self::is_generated_map_attachment($thumbnail_id, $post_id)) {
            $image_url = self::get_safe_report_image_url($thumbnail_id, $size);

            if ($image_url) {
                $alt_text = trim((string) get_post_meta($thumbnail_id, '_wp_attachment_image_alt', true));

                if ('' === $alt_text) {
                    $alt_text = get_the_title($post_id);
                }

                return [
                    'url' => $image_url,
                    'attachment_id' => $thumbnail_id,
                    'alt' => $alt_text,
                ];
            }
        }

        $gallery_ids = self::normalize_related_ids($gallery_ids);

        if (empty($gallery_ids)) {
            $gallery_ids = self::normalize_related_ids(get_post_meta($post_id, '_feu_einsatz_gallery', true));
        }

        foreach ($gallery_ids as $attachment_id) {
            $attachment_id = absint($attachment_id);

            if ($attachment_id < 1) {
                continue;
            }

            $image_url = self::get_safe_report_image_url($attachment_id, $size);

            if (!$image_url) {
                continue;
            }

            $alt_text = trim((string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true));

            if ('' === $alt_text) {
                $alt_text = get_the_title($post_id);
            }

            return [
                'url' => $image_url,
                'attachment_id' => $attachment_id,
                'alt' => $alt_text,
            ];
        }

        $attached_images = get_children([
            'post_parent' => $post_id,
            'post_type' => 'attachment',
            'post_mime_type' => 'image',
            'post_status' => 'inherit',
            'orderby' => 'menu_order ID',
            'order' => 'ASC',
            'numberposts' => 20,
        ]);

        if (!empty($attached_images) && is_array($attached_images)) {
            foreach ($attached_images as $attachment) {
                if (!($attachment instanceof WP_Post)) {
                    continue;
                }

                $attachment_id = (int) $attachment->ID;

                if ($attachment_id < 1 || self::is_generated_map_attachment($attachment_id, $post_id)) {
                    continue;
                }

                $image_url = self::get_safe_report_image_url($attachment_id, $size);

                if (!$image_url) {
                    continue;
                }

                $alt_text = trim((string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true));

                if ('' === $alt_text) {
                    $alt_text = get_the_title($post_id);
                }

                return [
                    'url' => $image_url,
                    'attachment_id' => $attachment_id,
                    'alt' => $alt_text,
                ];
            }
        }

        return [
            'url' => '',
            'attachment_id' => 0,
            'alt' => '',
        ];
    }

    private static function get_safe_report_image_url($attachment_id, $size) {
        if (class_exists('FEU_Einsatz_Image_Protection') && FEU_Einsatz_Image_Protection::is_image_watermark_enabled()) {
            $urls = FEU_Einsatz_Image_Protection::get_protected_image_urls($attachment_id, is_admin());
            return is_array($urls) ? (string) ($urls['thumb'] ?? '') : '';
        }

        return self::get_versioned_attachment_image_url($attachment_id, $size);
    }

    public static function get_report_photo_image_data($post_id, $gallery_ids = [], $size = 'large') {
        $photo_image = self::get_single_map_fallback_image_data($post_id, $gallery_ids, $size);

        if (!empty($photo_image['attachment_id']) || '' !== trim((string) ($photo_image['url'] ?? ''))) {
            return $photo_image;
        }

        return [
            'url' => '',
            'attachment_id' => 0,
            'alt' => '',
        ];
    }

    public static function render_overview_card_image($report, $class_name = '', $args = []) {
        $report = is_array($report) ? $report : [];
        $image_url = isset($report['image_url']) ? trim((string) $report['image_url']) : '';

        if ('' === $image_url) {
            return '';
        }

        $args = wp_parse_args($args, [
            'size' => 'medium_large',
            'loading' => 'lazy',
            'fetchpriority' => 'auto',
            'sizes' => '(max-width: 768px) 100vw, 768px',
        ]);

        $class_name = trim((string) $class_name);
        $alt_text = isset($report['title']) ? (string) $report['title'] : '';
        $attributes = [
            'class' => $class_name,
            'alt' => $alt_text,
            'decoding' => 'async',
        ];
        $loading = trim((string) $args['loading']);
        $fetchpriority = trim((string) $args['fetchpriority']);
        $sizes = trim((string) $args['sizes']);

        if ('' !== $loading) {
            $attributes['loading'] = $loading;
        }

        if ('' !== $fetchpriority && 'auto' !== $fetchpriority) {
            $attributes['fetchpriority'] = $fetchpriority;
        }

        if ('' !== $sizes) {
            $attributes['sizes'] = $sizes;
        }

        $attachment_id = isset($report['image_attachment_id']) ? absint($report['image_attachment_id']) : 0;

        $watermarked_photo = class_exists('FEU_Einsatz_Image_Protection')
            && FEU_Einsatz_Image_Protection::is_image_watermark_enabled()
            && $attachment_id > 0
            && !self::is_generated_map_attachment($attachment_id);
        if ($attachment_id > 0 && !$watermarked_photo) {
            $image_markup = wp_get_attachment_image($attachment_id, $args['size'], false, $attributes);

            return self::normalize_overview_card_image_markup($image_markup, $sizes);
        }

        return sprintf(
            '<img src="%1$s" alt="%2$s" class="%3$s" decoding="async"%4$s%5$s%6$s />',
            esc_url($image_url),
            esc_attr($alt_text),
            esc_attr($class_name),
            '' !== $loading ? ' loading="' . esc_attr($loading) . '"' : '',
            '' !== $fetchpriority && 'auto' !== $fetchpriority ? ' fetchpriority="' . esc_attr($fetchpriority) . '"' : '',
            '' !== $sizes ? ' sizes="' . esc_attr($sizes) . '"' : ''
        );
    }

    private static function normalize_overview_card_image_markup($image_markup, $sizes = '') {
        $image_markup = (string) $image_markup;
        $sizes = trim((string) $sizes);

        if ('' === $image_markup) {
            return '';
        }

        if ('' !== $sizes) {
            $image_markup = preg_replace(
                '/\ssizes="auto,\s*([^"]*)"/i',
                ' sizes="' . esc_attr($sizes) . '"',
                $image_markup
            );

            if (false === stripos($image_markup, ' sizes=')) {
                $image_markup = preg_replace(
                    '/<img\b/i',
                    '<img sizes="' . esc_attr($sizes) . '"',
                    $image_markup,
                    1
                );
            }
        }

        return $image_markup;
    }
}
