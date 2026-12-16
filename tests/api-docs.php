<?php
/**
 * API documentation: the shipped copy (assets/api, shown in the admin) equals
 * docs/API_V1_DE.md, every documented route exists, and the Markdown renderer
 * escapes everything.
 *
 * Run: php tests/api-docs.php
 *
 * @package FeuerEinsatz
 */

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
function __( $text ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function sanitize_title( $text ) { return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $text ) ), '-' ); }
function trailingslashit( $text ) { return rtrim( (string) $text, '/' ) . '/'; }
require dirname( __DIR__ ) . '/src/api/class-api-docs.php';

use FeuerEinsatz\Api\Api_Docs;

$failures = 0;
function check( bool $ok, string $label ): void {
	global $failures;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) ++$failures;
}

$root    = dirname( __DIR__ );
$docs    = (string) file_get_contents( $root . '/docs/API_V1_DE.md' );
$shipped = (string) file_get_contents( $root . '/' . Api_Docs::FILE );
check( '' !== $docs && $docs === $shipped, 'assets/api/API_V1_DE.md equals docs/API_V1_DE.md (cp docs/API_V1_DE.md assets/api/)' );

// Every route named in a heading "– `METHOD /path`" is registered in Api_Rest.
$rest = (string) file_get_contents( $root . '/src/api/class-api-rest.php' );
preg_match_all( '/`(GET|POST|PATCH|DELETE) (\/[a-z\/{}_]+)`/', $docs, $m, PREG_SET_ORDER );
$missing = array();
foreach ( $m as $route ) {
	$pattern = preg_replace( '/\{[a-z_]+\}/', '(?P<', $route[2] );
	$prefix  = explode( '(?P<', $pattern )[0];
	if ( ! str_contains( $rest, "'" . $prefix ) ) {
		$missing[] = $route[1] . ' ' . $route[2];
	}
}
check( count( $m ) >= 8 && ! $missing, 'documented routes exist (' . count( $m ) . ' found)' . ( $missing ? ': missing ' . implode( ', ', $missing ) : '' ) );

// Renderer.
$html = Api_Docs::to_html( "# Titel\n\n## 1. Teil `GET /x`\n\nText mit **fett** und `<b>code</b>` und <script>alert(1)</script>.\n\n| A | B |\n|---|:-:|\n| `a|b` | **x** |\n\n- eins\n  weiter\n- zwei\n\n1. erst\n2. dann\n\n```bash\ncurl \"\$API\" <x>\n```\n", $toc );
check( ! str_contains( $html, '<script>' ) && str_contains( $html, '&lt;script&gt;' ), 'raw HTML in text is escaped' );
check( str_contains( $html, '<code>&lt;b&gt;code&lt;/b&gt;</code>' ) && str_contains( $html, '<strong>fett</strong>' ), 'inline code and bold' );
check( ! str_contains( $html, '<h1' ) && str_contains( $html, '<h2 id="api-1-teil-get-x">' ), 'h1 skipped (page header has the title), h2 gets an anchor' );
check( array( 'api-1-teil-get-x' => '1. Teil GET /x' ) === $toc, 'table of contents from h2' );
check( str_contains( $html, '<td><code>a|b</code></td>' ) && str_contains( $html, 'style="text-align:center"' ), 'table: pipe inside code, centred column' );
check( str_contains( $html, '<ul><li>eins weiter</li><li>zwei</li></ul>' ) && str_contains( $html, '<ol><li>erst</li><li>dann</li></ol>' ), 'lists with continuation lines' );
check( str_contains( $html, '<code class="language-bash">curl &quot;$API&quot; &lt;x&gt;</code>' ), 'code block escaped and kept verbatim' );

$local = Api_Docs::localize( "`https://example.org/wp-json/feuer-einsatz/v1` und `https://example.org/?rest_route=/x`", 'https://ff.example/wp-json/feuer-einsatz/v1', 'https://ff.example' );
check( '`https://ff.example/wp-json/feuer-einsatz/v1` und `https://ff.example/?rest_route=/x`' === $local, 'sample address replaced by the site address' );

$full = Api_Docs::to_html( $docs, $toc_full );
check( count( $toc_full ) >= 10 && ! preg_match( '/\*\*|^\|/m', strip_tags( $full ) ), 'whole document renders without leftover Markdown' );

echo PHP_EOL . ( $failures ? "$failures failed" : 'all passed' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
