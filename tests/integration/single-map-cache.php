<?php
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
    exit(1);
}

wp_set_current_user(1);
$post_id = wp_insert_post([
    'post_type' => FEU_Einsatz_Report_Post_Type::POST_TYPE,
    'post_status' => 'draft',
    'post_title' => 'CI statische Karte',
], true);
if (is_wp_error($post_id)) {
    throw new RuntimeException($post_id->get_error_message());
}

$uploads = wp_upload_dir();
$file = trailingslashit($uploads['basedir']) . 'feu-static-map-' . $post_id . '.png';
$url = trailingslashit($uploads['baseurl']) . 'feu-static-map-' . $post_id . '.png';

try {
    update_post_meta($post_id, FEU_Einsatz_Report_Post_Type::MARKER_META, '1');
    // Without a confirmed location the plugin hides generated maps entirely.
    update_post_meta($post_id, FEU_Einsatz_Template_Helpers::MAP_LOCATION_MODE_META, 'coordinates');
    update_post_meta($post_id, '_feu_einsatz_latitude', '53.5');
    update_post_meta($post_id, '_feu_einsatz_longitude', '10.0');
    update_post_meta($post_id, '_feu_einsatz_generated_map_preview_file', $file);
    update_post_meta($post_id, '_feu_einsatz_generated_map_preview_url', $url);
    // A generated map is only served when it carries the current render revision
    // and the shape signature it was drawn for, as real map generation writes them.
    update_post_meta($post_id, FEU_Einsatz_Admin::GENERATED_MAP_PREVIEW_REVISION_META, FEU_Einsatz_Template_Helpers::PUBLIC_MAP_RENDER_REVISION . '-' . wp_generate_uuid4());
    update_post_meta($post_id, '_feu_einsatz_public_map_shape_signature', FEU_Einsatz_Template_Helpers::get_public_map_shape_signature($post_id));
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9l8gAAAABJRU5ErkJggg==');
    if (false === file_put_contents($file, $png)) {
        throw new RuntimeException('Could not write static map fixture.');
    }

    update_post_meta($post_id, '_feu_einsatz_generated_map_preview_url', 'https://old.example.invalid/uploads/feu-static-map-' . $post_id . '.png');
    $migrated_url = FEU_Einsatz_Template_Helpers::get_generated_map_preview_public_url($post_id);
    if (0 !== strpos($migrated_url, $url . '?v=')) {
        throw new RuntimeException('A migrated report still uses the obsolete map image domain.');
    }
    update_post_meta($post_id, '_feu_einsatz_generated_map_preview_url', $url);

    delete_post_meta($post_id, '_feu_einsatz_generated_map_preview_url');
    if (0 !== strpos(FEU_Einsatz_Template_Helpers::get_generated_map_preview_public_url($post_id), $url . '?v=')) {
        throw new RuntimeException('A local map image without stored URL could not be recovered.');
    }
    update_post_meta($post_id, '_feu_einsatz_generated_map_preview_url', $url);

    $fingerprint = new ReflectionMethod(FEU_Einsatz_Template_Helpers::class, 'get_single_context_cache_fingerprint');
    $first_fingerprint = $fingerprint->invoke(null, get_post($post_id));
    update_post_meta($post_id, '_feu_einsatz_generated_map_preview_revision', FEU_Einsatz_Template_Helpers::PUBLIC_MAP_RENDER_REVISION . '-ci-revision-2');
    if (false === strpos(FEU_Einsatz_Template_Helpers::get_generated_map_preview_public_url($post_id), '?v=' . FEU_Einsatz_Template_Helpers::PUBLIC_MAP_RENDER_REVISION . '-ci-revision-2')) {
        throw new RuntimeException('Regenerated same-path map image kept the previous browser cache URL.');
    }
    $revision_fingerprint = $fingerprint->invoke(null, get_post($post_id));
    if ($first_fingerprint === $revision_fingerprint) {
        throw new RuntimeException('Regenerated same-path map image did not invalidate the report context.');
    }
    file_put_contents($file, $png . $png);
    clearstatcache(true, $file);
    $second_fingerprint = $fingerprint->invoke(null, get_post($post_id));
    if ($first_fingerprint === $second_fingerprint) {
        throw new RuntimeException('Regenerated map file did not invalidate the cached report context.');
    }

    $context = [
        'display' => [
            'single_map_display_mode' => 'live',
            'single_map_privacy_mode' => 'always',
        ],
        'map' => [
            'height' => 300,
            'canvas_id' => 'ci-static-map',
            'config' => ['highlight_mode' => 'radius', 'latitude' => 53.5, 'longitude' => 10.0],
            'has_live_data' => true,
            'fallback_image_url' => $url,
            'fallback_alt' => 'CI Karte',
            'preview_markup' => '<div id="ci-svg-fallback">SVG fallback</div>',
        ],
    ];
    ob_start();
    include dirname(__DIR__, 2) . '/templates/public/single/map.php';
    $html = ob_get_clean();
    if (false === strpos($html, $url)
        || false === strpos($html, 'data-feu-map-action="activate"')
        || false !== strpos($html, 'ci-svg-fallback')
        || false !== strpos($html, 'tile.openstreetmap.org')) {
        throw new RuntimeException('The report did not render the local map image before the interactive map.');
    }
} finally {
    if (is_file($file)) {
        unlink($file);
    }
    wp_delete_post($post_id, true);
}

WP_CLI::success('Single report prefers its local map image and refreshes cached context after regeneration.');
