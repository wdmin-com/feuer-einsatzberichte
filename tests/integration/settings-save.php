<?php
/**
 * Exercises the real settings form POST path through the admin renderer.
 */

if (!defined('ABSPATH')) {
    fwrite(STDERR, "WordPress was not bootstrapped.\n");
    exit(1);
}

wp_set_current_user(1);

$core = Feuer_Einsatzberichte_Core::get_instance();
$admin = $core->get_admin();

if (!$admin instanceof FEU_Einsatz_Admin) {
    fwrite(STDERR, "::error title=Settings form integration test::Plugin admin service is unavailable.\n");
    exit(1);
}

$_SERVER['REQUEST_METHOD'] = 'POST';
$settings_section_visibility = array_fill_keys(
    array_keys(FEU_Einsatz_Admin::get_settings_section_definitions()),
    '1'
);
$settings_section_visibility['social'] = '0';

$_POST = [
    'feu_einsatz_settings_nonce' => wp_create_nonce('feu_einsatz_save_settings'),
    'feu_einsatz_settings_action' => 'save',
    'feu_einsatz_active_tab' => 'allgemein',
    'feu_einsatz_map_zoom' => '17',
    'feu_einsatz_map_height' => '420',
    'feu_einsatz_map_quick_profiles_present' => '1',
    'feu_einsatz_map_quick_profiles' => [
        'segment_100' => ['label' => 'Technische Hilfe', 'mode' => 'radius', 'meters' => '750', 'enabled' => '1', 'categories' => ['123']],
    ],
    'feu_einsatz_functions' => FEU_Einsatz_Installer::get_default_functions(),
    'feu_einsatz_settings_section_visibility_present' => '1',
    'feu_einsatz_settings_section_visibility' => $settings_section_visibility,
];

// check_admin_referer() reads the request bag. In a real HTTP request PHP fills
// this automatically; an eval-file integration test has to mirror it explicitly.
$_REQUEST = array_merge($_REQUEST, $_POST);

// WP-CLI 3 blocks every redirect with its own wp_redirect filter (it returns
// false), so the renderer would fall back to rendering the page. Capture the
// redirect target before that filter runs and stop the request like exit would.
add_filter('wp_redirect', static function ($location) {
    throw new RuntimeException('feu-settings-redirect:' . (string) $location);
}, PHP_INT_MIN);

ob_start();
try {
    $admin->render_settings();
} catch (RuntimeException $redirect) {
    ob_end_clean();
    $message = $redirect->getMessage();
    if (0 !== strpos($message, 'feu-settings-redirect:')) {
        throw $redirect;
    }
    $location = substr($message, strlen('feu-settings-redirect:'));
    if (false === strpos($location, 'settings-updated=true')) {
        fwrite(STDERR, "::error title=Settings form integration test::Unexpected redirect target: {$location}\n");
        exit(1);
    }
    exit(0);
}
ob_end_clean();

fwrite(STDERR, "::error title=Settings form integration test::Settings renderer returned without completing the POST redirect.\n");
exit(1);
