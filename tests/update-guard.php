<?php
define( 'ABSPATH', __DIR__ );
define( 'FEUER_EINSATZ_FILE', '/plugins/feuer-einsatzberichte/feuer-einsatzberichte.php' );
class WP_Error { public function __construct( public string $code, public string $message ) {} }
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function plugin_basename( string $file ): string { return 'feuer-einsatzberichte/feuer-einsatzberichte.php'; }
require dirname( __DIR__ ) . '/src/updates/class-update-guard.php';
$guard = \FeuerEinsatz\Updates\Update_Guard::class;
$blocked = $guard::before_install( true, array( 'plugin' => 'feuer-einsatzberichte/feuer-einsatzberichte.php' ) );
if ( ! $blocked instanceof WP_Error || 'feuer_einsatz_update_backup_unavailable' !== $blocked->code ) throw new RuntimeException( 'Plugin update was not stopped without a backup.' );
if ( true !== $guard::before_install( true, array( 'plugin' => 'other/other.php' ) ) || true !== $guard::before_install( true, array() ) ) throw new RuntimeException( 'An unrelated installation was stopped.' );
$previous = new WP_Error( 'earlier', 'Earlier error' );
if ( $previous !== $guard::before_install( $previous, array( 'plugin' => 'feuer-einsatzberichte/feuer-einsatzberichte.php' ) ) ) throw new RuntimeException( 'An earlier error was lost.' );
echo "Update backup guard OK\n";
