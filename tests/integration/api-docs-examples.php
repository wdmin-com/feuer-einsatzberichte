<?php
/**
 * Runs every ```bash example of docs/API_V1_DE.md in order, in one shell,
 * against a real test WordPress with this plugin active.
 *
 *   API=http://127.0.0.1:8099/wp-json/feuer-einsatz/v1 \
 *   WP="php wp-cli.phar --allow-root --path=/path/to/wp" \
 *   ADMIN_USER=admin ADMIN_APP_PASSWORD="xxxx xxxx xxxx xxxx xxxx xxxx" \
 *   php tests/integration/api-docs-examples.php
 *
 * The script creates two temporary API keys (write, read), removes the
 * sample report (origin telegram/chat42-msg1001) left by an earlier run,
 * replaces the sample address, keys and application password of the
 * document, and checks:
 * - every HTTP answer is 2xx, unless the line "# Erwartet: …" above the
 *   call allows another code;
 * - every block ends with exit code 0;
 * - the variables the examples set (PERSON_ID, KAT_ID, EINSATZ_ID,
 *   ENTWURF_ID) are numbers.
 * Needs bash, curl and jq. Not shipped in the plugin ZIP.
 */

$doc  = dirname( __DIR__, 2 ) . '/docs/API_V1_DE.md';
$api  = rtrim( (string) getenv( 'API' ), '/' );
$wp   = (string) getenv( 'WP' );
$user = (string) ( getenv( 'ADMIN_USER' ) ?: 'admin' );
$pass = (string) getenv( 'ADMIN_APP_PASSWORD' );
if ( '' === $api || '' === $wp || '' === $pass ) {
	fwrite( STDERR, "API, WP und ADMIN_APP_PASSWORD setzen (siehe Kopf der Datei).\n" );
	exit( 2 );
}

$wp_eval = static function ( string $code ) use ( $wp ): string {
	return trim( (string) shell_exec( $wp . ' eval ' . escapeshellarg( $code ) . ' 2>&1' ) );
};

// Fresh keys and a clean start.
$keys = json_decode( $wp_eval( '$w=\FeuerEinsatz\Api\Api_Keys::create("Doku-Test schreiben","write");$r=\FeuerEinsatz\Api\Api_Keys::create("Doku-Test lesen","read");echo wp_json_encode(array($w,$r));' ), true );
if ( ! is_array( $keys ) || empty( $keys[0]['key'] ) || empty( $keys[1]['key'] ) ) {
	fwrite( STDERR, "Schlüssel konnten nicht erzeugt werden.\n" );
	exit( 2 );
}
$reset = $wp_eval( 'global $wpdb;$t=\FeuerEinsatz\Infrastructure\Schema::table_names()["reports"];$n=0;foreach($wpdb->get_col("SELECT post_id FROM {$t} WHERE origin=\'telegram\' AND origin_id=\'chat42-msg1001\'") as $id){wp_delete_post((int)$id,true);$n++;}echo "reset:".$n;' );
if ( ! preg_match( '/reset:\d+$/', $reset ) ) {
	fwrite( STDERR, "Zurücksetzen fehlgeschlagen: $reset\n" );
	exit( 2 );
}

// Blocks with the expectation of every curl call.
$md     = (string) file_get_contents( $doc );
$blocks = array();
preg_match_all( '/^```bash\n(.*?)^```$/ms', $md, $m );
foreach ( $m[1] as $i => $code ) {
	$expect  = array();
	$pending = null;
	foreach ( explode( "\n", $code ) as $line ) {
		if ( preg_match( '/^#\s*Erwartet:\s*(.+)$/', trim( $line ), $e ) ) {
			preg_match_all( '/\d{3}/', $e[1], $codes );
			$pending = $codes[0];
			continue;
		}
		if ( preg_match( '/(^|[\s($])curl\s/', $line ) ) {
			$expect[] = $pending;
			$pending  = null;
		}
	}
	$code = str_replace(
		array( 'https://example.org/wp-json/feuer-einsatz/v1', 'ATZDTZ4AJ2WP6JKM', 'GQUXQAREZXZXNAC4', 'admin:abcd efgh ijkl mnop qrst uvwx' ),
		array( $api, $keys[0]['key'], $keys[1]['key'], $user . ':' . $pass ),
		$code
	);
	$blocks[] = array( 'n' => $i + 1, 'code' => $code, 'expect' => $expect );
}

$dir    = sys_get_temp_dir() . '/fe-api-docs-' . getmypid();
@mkdir( $dir );
// One shell for all blocks, so the variables carry over like in the document.
$script = "set -u\ncurl() { command curl -w '%{stderr}@@HTTP %{http_code}\\n' \"\$@\" 2>>\"$dir/codes\"; }\n";
foreach ( $blocks as $b ) {
	$script .= "echo '@@BLOCK {$b['n']}' >>\"$dir/codes\"\necho '===== Beispiel {$b['n']}'\n" . $b['code'] . "\necho \"@@EXIT {$b['n']} \$?\" >>\"$dir/codes\"\n";
}
$script .= 'for v in PERSON_ID KAT_ID EINSATZ_ID ENTWURF_ID; do echo "@@VAR $v ${!v}" >>"' . $dir . '/codes"; done' . "\n";
file_put_contents( "$dir/run.sh", $script );
$output = (string) shell_exec( 'bash ' . escapeshellarg( "$dir/run.sh" ) . ' 2>&1' );
file_put_contents( "$dir/output.txt", $output );

// Evaluate.
$fail   = 0;
$pass_n = 0;
$block  = 0;
$calls  = array();
$exits  = array();
$vars   = array();
foreach ( file( "$dir/codes", FILE_IGNORE_NEW_LINES ) as $line ) {
	if ( preg_match( '/@@BLOCK (\d+)/', $line, $x ) ) {
		$block = (int) $x[1];
		$calls[ $block ] = array();
	} elseif ( preg_match( '/@@HTTP (\d{3})/', $line, $x ) ) {
		$calls[ $block ][] = $x[1];
	} elseif ( preg_match( '/@@EXIT (\d+) (\d+)/', $line, $x ) ) {
		$exits[ (int) $x[1] ] = (int) $x[2];
	} elseif ( preg_match( '/@@VAR (\w+) ?(.*)$/', $line, $x ) ) {
		$vars[ $x[1] ] = $x[2];
	} elseif ( '' !== trim( $line ) ) {
		printf( "  curl-Fehler in Beispiel %d: %s\n", $block, $line );
		++$fail;
	}
}
foreach ( $blocks as $b ) {
	$n      = $b['n'];
	$codes  = $calls[ $n ] ?? array();
	$errors = array();
	if ( ! $codes && $b['expect'] ) {
		$errors[] = 'keine HTTP-Anfrage';
	}
	foreach ( $codes as $k => $code ) {
		$allowed = $b['expect'][ $k ] ?? null;
		$ok      = $allowed ? in_array( $code, $allowed, true ) : ( $code >= 200 && $code < 300 );
		if ( ! $ok ) {
			$errors[] = sprintf( 'Anfrage %d: HTTP %s, erwartet %s', $k + 1, $code, $allowed ? implode( '/', $allowed ) : '2xx' );
		}
	}
	if ( ( $exits[ $n ] ?? 1 ) !== 0 ) {
		$errors[] = 'Exit-Code ' . ( $exits[ $n ] ?? '?' );
	}
	if ( $errors ) {
		++$fail;
		printf( "FAIL Beispiel %d (HTTP %s): %s\n", $n, implode( ',', $codes ), implode( '; ', $errors ) );
	} else {
		++$pass_n;
		printf( "ok   Beispiel %d (HTTP %s)\n", $n, implode( ',', $codes ) );
	}
}
foreach ( array( 'PERSON_ID', 'KAT_ID', 'EINSATZ_ID', 'ENTWURF_ID' ) as $v ) {
	if ( ! ctype_digit( (string) ( $vars[ $v ] ?? '' ) ) ) {
		++$fail;
		printf( "FAIL Variable %s = '%s'\n", $v, $vars[ $v ] ?? '' );
	} else {
		++$pass_n;
		printf( "ok   %s = %s\n", $v, $vars[ $v ] );
	}
}

// Revoke the temporary keys.
$wp_eval( '\FeuerEinsatz\Api\Api_Keys::revoke(' . var_export( $keys[0]['id'], true ) . ');\FeuerEinsatz\Api\Api_Keys::revoke(' . var_export( $keys[1]['id'], true ) . ');' );

printf( "\n%d ok, %d Fehler. Ausgabe: %s/output.txt\n", $pass_n, $fail, $dir );
exit( $fail ? 1 : 0 );
