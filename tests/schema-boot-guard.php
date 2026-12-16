<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	$GLOBALS['version'] = '999';
	$GLOBALS['hooks'] = array();
	function get_option( string $name, $default = false ) { return $GLOBALS['version']; }
	function add_action( string $hook, $callback, int $priority = 10 ): void { $GLOBALS['hooks'][ $hook ][] = $callback; }
	function is_admin(): bool { return true; }
	function current_user_can( string $capability ): bool { return true; }
	function esc_html__( string $text, string $domain ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
	function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
}
namespace FeuerEinsatz\Updates {
	class Update_Guard { public static function register(): void { $GLOBALS['update_guard_registered'] = true; } }
	class Plugin_Updater { public static function register(): void { $GLOBALS['plugin_updater_registered'] = true; } }
}
namespace {
	require dirname( __DIR__ ) . '/src/infrastructure/class-schema.php';
	require dirname( __DIR__ ) . '/src/core/class-plugin.php';
	foreach ( array( '999', 'invalid' ) as $version ) {
		$GLOBALS['version'] = $version;
		$GLOBALS['hooks'] = array();
		$GLOBALS['update_guard_registered'] = false;
		\FeuerEinsatz\Core\Plugin::boot();
		if ( ! $GLOBALS['update_guard_registered'] || array_keys( $GLOBALS['hooks'] ) !== array( 'admin_notices' ) ) throw new \RuntimeException( 'Unsafe handlers registered with an incompatible schema.' );
		ob_start();
		( $GLOBALS['hooks']['admin_notices'][0] )();
		$notice = ob_get_clean();
		if ( ! str_contains( $notice, 'inkompatiblen Datenbankversion' ) || ! str_contains( $notice, 'Die Datenbank wurde nicht geändert' ) ) throw new \RuntimeException( 'Full schema error is missing.' );
	}
	echo "Incompatible schema boot guard OK\n";
}
