<?php
/**
 * WRC_Rest with stand-ins for WordPress: reply headers, the rate limits and
 * their lifetimes, and the booking endpoint's early answers (expired token,
 * where the site-wide counter starts counting).
 * Run from this folder:  php rest.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'WRC_DIR', dirname( __DIR__ ) . '/' );

// ── Stand-ins ──
$GLOBALS['transients'] = array();
$GLOBALS['ttls']       = array();
$GLOBALS['nonce_ok']   = true;
function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl ) { $GLOBALS['transients'][ $k ] = $v; $GLOBALS['ttls'][ $k ] = $ttl; return true; }
function delete_transient( $k ) { unset( $GLOBALS['transients'][ $k ] ); return true; }
function get_option( $name, $default = false ) { return $default; }
function wp_verify_nonce( $nonce, $action ) { return $GLOBALS['nonce_ok'] ? 1 : false; }
function home_url( $path = '' ) { return 'https://www.wanaan-bh.com' . $path; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function wp_unslash( $s ) { return $s; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function add_action() {}
function register_rest_route() {}

class WP_REST_Response {
	public $data;
	public $status;
	public $headers = array();
	public function __construct( $data, $status ) { $this->data = $data; $this->status = $status; }
	public function header( $k, $v ) { $this->headers[ $k ] = $v; }
}
class WP_REST_Request {
	private $json;
	private $params;
	private $headers;
	public function __construct( $json = array(), $params = array(), $headers = array() ) { $this->json = $json; $this->params = $params; $this->headers = $headers; }
	public function get_json_params() { return $this->json; }
	public function get_param( $k ) { return $this->params[ $k ] ?? ( $this->json[ $k ] ?? null ); }
	public function get_header( $k ) { return $this->headers[ $k ] ?? ''; }
	public function get_body() { return json_encode( $this->json ); }
}

require WRC_DIR . 'includes/class-wrc-signature.php';
require WRC_DIR . 'includes/class-wrc-strings.php';
require WRC_DIR . 'includes/class-wrc-view.php';
require WRC_DIR . 'includes/class-wrc-booking.php';
require WRC_DIR . 'includes/class-wrc-form-tokens.php';
require WRC_DIR . 'includes/class-wrc-settings.php';
require WRC_DIR . 'includes/class-wrc-rest.php';

$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

$failures = 0;
$count    = 0;
function check( $name, $condition ) {
	global $failures, $count;
	$count++;
	if ( ! $condition ) {
		$failures++;
		echo "FAIL: {$name}\n";
	}
}
function keys_like( $prefix ) {
	return array_values( array_filter( array_keys( $GLOBALS['transients'] ), static function ( $k ) use ( $prefix ) { return 0 === strpos( $k, $prefix ); } ) );
}

// reply(): never cached.
$r = WRC_Rest::reply( array( 'ok' => true ), 200 );
check( 'reply: no-store', 'no-store' === ( $r->headers['Cache-Control'] ?? '' ) && 200 === $r->status );

// over(): counts, stops at the limit, and lives as long as its window.
check( 'over: first under the limit', false === WRC_Rest::over( 'k_min', 2 ) );
check( 'over: second under the limit', false === WRC_Rest::over( 'k_min', 2 ) );
check( 'over: third is over', true === WRC_Rest::over( 'k_min', 2 ) );
check( 'over: per-minute key lives 70 s', WRC_Rest::MINUTE_TTL === $GLOBALS['ttls']['k_min'] );
WRC_Rest::over( 'k_hour', 5, WRC_Rest::HOUR_TTL );
check( 'over: per-hour key lives a whole hour', WRC_Rest::HOUR_TTL === $GLOBALS['ttls']['k_hour'] && WRC_Rest::HOUR_TTL >= 3600 );

// form_token(): issues a token; its per-visitor counter is an HOURLY key with an hour's life.
$r = WRC_Rest::form_token( new WP_REST_Request( array(), array( 'slug' => 'toyota-crown' ) ) );
check( 'form token: issued', 200 === $r->status && WRC_Form_Tokens::valid_token( $r->data['token'] ?? null ) );
$token = $r->data['token'];
$tkeys = keys_like( 'wrc_t_' );
check( 'form token: hourly counter lives an hour', 1 === count( $tkeys ) && WRC_Rest::HOUR_TTL === $GLOBALS['ttls'][ $tkeys[0] ] );
check( 'form token: bad slug refused', 429 === WRC_Rest::form_token( new WP_REST_Request( array(), array( 'slug' => '../x' ) ) )->status );

// booking_request(): a stale or made-up token answers kind "expired" (so the page fetches a new one) …
$r = WRC_Rest::booking_request( new WP_REST_Request( array( 'slug' => 'toyota-crown', 'token' => str_repeat( 'a', 40 ), 'lang' => 'ar' ) ) );
check( 'booking: unknown token → 422 kind expired', 422 === $r->status && 'expired' === ( $r->data['kind'] ?? null ) );
check( 'booking: expired message in Arabic', WRC_Strings::get( 'error_expired', 'ar' ) === ( $r->data['message'] ?? null ) );
check( 'booking: a token for another car → expired', 'expired' === WRC_Rest::booking_request( new WP_REST_Request( array( 'slug' => 'other-car', 'token' => $token ) ) )->data['kind'] );
// … and junk like that never counts toward the site-wide cap.
check( 'booking: invalid tokens do not use up the site-wide cap', array() === keys_like( 'wrc_bs_' ) );
$bkeys = keys_like( 'wrc_b_' );
check( 'booking: per-visitor counter is hourly with an hour\'s life', 1 === count( $bkeys ) && WRC_Rest::HOUR_TTL === $GLOBALS['ttls'][ $bkeys[0] ] );

// A real token (sent too fast) counts toward the site-wide cap, then is refused as spam.
$r = WRC_Rest::booking_request( new WP_REST_Request( array( 'slug' => 'toyota-crown', 'token' => $token ) ) );
check( 'booking: too fast → refused, kind error', 422 === $r->status && 'error' === $r->data['kind'] && WRC_Strings::get( 'error_spam', 'en' ) === $r->data['message'] );
$skeys = keys_like( 'wrc_bs_' );
check( 'booking: a real token counts toward the site-wide cap (per minute)', 1 === count( $skeys ) && 1 === $GLOBALS['transients'][ $skeys[0] ] && WRC_Rest::MINUTE_TTL === $GLOBALS['ttls'][ $skeys[0] ] );

// A filled honeypot after a human-like wait is refused too.
$GLOBALS['transients'][ 'wrc_form_' . $token ]['issued_at'] = time() - 30;
$r = WRC_Rest::booking_request( new WP_REST_Request( array( 'slug' => 'toyota-crown', 'token' => $token, WRC_Booking::HONEYPOT => 'x' ) ) );
check( 'booking: honeypot filled → refused', 422 === $r->status && WRC_Strings::get( 'error_spam', 'en' ) === $r->data['message'] );

// Bad nonce first of all.
$GLOBALS['nonce_ok'] = false;
check( 'booking: bad nonce → 403', 403 === WRC_Rest::booking_request( new WP_REST_Request( array( 'slug' => 'toyota-crown', 'token' => $token ) ) )->status );
$GLOBALS['nonce_ok'] = true;

// Per-visitor hourly limit: the 11th request in the hour is "busy".
foreach ( keys_like( 'wrc_b_' ) as $k ) {
	$GLOBALS['transients'][ $k ] = WRC_Rest::BOOKINGS_PER_HOUR;
}
$r = WRC_Rest::booking_request( new WP_REST_Request( array( 'slug' => 'toyota-crown', 'token' => $token ) ) );
check( 'booking: over the hourly limit → 429 busy', 429 === $r->status && 'busy' === $r->data['kind'] );

// The page's script, on kind "expired": forgets the token and fetches a new one; and
// the token request carries a cache-buster.
$js = (string) file_get_contents( WRC_DIR . 'assets/wrc.js' );
check( 'script: expired → token reset and a new one fetched', 1 === preg_match( "/b\\.kind === 'expired'\\)\\s*\\{\\s*token = '';\\s*getToken\\(\\);/", $js ) );
check( 'script: token request is cache-busted', false !== strpos( $js, "'&_=' + Date.now()" ) );
check( 'script: Turnstile rendered with our action', false !== strpos( $js, 'action: C.turnstileAction' ) );

// A received request is reported to Google: only from the "received" answer, with the
// address the server gave, and with nothing the customer typed.
check( 'script: a received request is reported, with its reference', 1 === preg_match( "/b\\.kind === 'received'\\)\\s*\\{[^}]*reportRequest\\(b\\.reference\\);\\s*return;/s", $js ) );
check( 'script: reported from one place only', 1 === substr_count( $js, 'reportRequest(b.reference)' ) && 2 === substr_count( $js, 'reportRequest(' ) );
$report = (string) substr( $js, (int) strpos( $js, 'function reportRequest' ), (int) strpos( $js, 'function initRequest' ) - (int) strpos( $js, 'function reportRequest' ) );
check( 'script: the Google Ads address comes from the server', false !== strpos( $report, 'send_to: C.adsSendTo' ) && false !== strpos( $report, 'if (!C.adsSendTo) { return; }' ) );
$report_code = (string) preg_replace( '#//[^\\n]*|/\\*.*?\\*/#s', '', $report ); // the comments name what is NOT sent
check( 'script: the report carries no customer detail', '' !== $report_code && 0 === preg_match( '/request\\.|\\.value|customer|phone|email|name:/', $report_code ) );
check( 'script: a request is reported once', false !== strpos( $report, 'if (reported) { return; }' ) );

echo $failures ? "\n{$failures} of {$count} checks FAILED\n" : "All {$count} REST checks passed.\n";
exit( $failures ? 1 : 0 );
