<?php
/**
 * Renders the list and car templates with stand-ins for the few WordPress
 * functions they call, using a catalogue full of wrong types, in both
 * languages. Passes when nothing errors and the pages come out.
 * Run from this folder:  php render.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'WRC_DIR', dirname( __DIR__ ) . '/' );
error_reporting( E_ALL );
set_error_handler(
	static function ( $no, $str, $file, $line ) {
		throw new ErrorException( $str, 0, $no, $file, $line );
	}
);

// ── Stand-ins for WordPress ──
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return preg_match( '#^https?://#i', (string) $s ) ? htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ) : ''; }
function wpautop( $s ) { return '<p>' . str_replace( "\n\n", '</p><p>', (string) $s ) . '</p>'; }
function home_url( $path = '' ) { return 'https://site.test' . $path; }
function get_option( $name, $default = false ) { return $default; }
function get_header() { echo '<!--header-->'; }
function get_footer() { echo '<!--footer-->'; }

require WRC_DIR . 'includes/class-wrc-signature.php';
require WRC_DIR . 'includes/class-wrc-strings.php';
require WRC_DIR . 'includes/class-wrc-view.php';
require WRC_DIR . 'includes/class-wrc-booking.php';
require WRC_DIR . 'includes/class-wrc-settings.php';
require WRC_DIR . 'includes/class-wrc-router.php';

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

function render( $template, array $page ) {
	$prop = new ReflectionProperty( 'WRC_Router', 'page' );
	$prop->setAccessible( true );
	$prop->setValue( null, $page );
	ob_start();
	try {
		include WRC_DIR . 'templates/' . $template;
	} finally {
		$html = ob_get_clean();
	}

	return $html;
}

$bad_values = array( null, array(), array( 'en' => array( 1 ), 'ar' => new stdClass() ), new stdClass(), true, 0, '<script>x</script>', NAN );
$raw        = array( 'cars' => array(), 'delivery_places' => array() );
foreach ( $bad_values as $i => $bad ) {
	$raw['cars'][] = array(
		'slug' => 'car-' . $i, 'replaces_old_url' => $bad, 'name' => 0 === $i ? array( 'en' => '<b>Crown</b>', 'ar' => 'كراون' ) : $bad, 'category' => $bad, 'year' => $bad,
		'or_similar' => $bad, 'specs' => array( 'seats' => $bad, 'transmission' => $bad, 'fuel' => $bad ), 'on_request' => $bad,
		'prices' => array( 'tiers' => array( $bad, array( 'from_days' => $bad, 'per_day_incl_vat' => 22 ) ), 'monthly_incl_vat' => $bad, 'deposit' => $bad, 'from_per_day_incl_vat' => $bad ),
		'km' => array( 'per_day' => $bad, 'extra_fee' => $bad ), 'insurance' => array( 'included' => $bad, 'excess' => $bad ), 'rules' => array( 'saudi_allowed' => $bad, 'min_driver_age' => $bad ),
		'extras' => array( $bad, array( 'id' => 3, 'name' => $bad, 'price_incl_vat' => 2.2, 'per' => $bad ) ),
		'images' => array( $bad, array( 'main' => $bad, 'large' => 'https://erp.test/a.jpg', 'medium' => $bad, 'small' => 'javascript:alert(1)', 'alt' => $bad ) ),
		'seo' => array( 'title' => $bad, 'description' => $bad, 'long_description' => $bad, 'image_alt' => $bad ),
		'geo' => array( 'summary' => $bad, 'faq' => array( $bad, array( 'q_en' => $bad, 'a_en' => 'x', 'q_ar' => 'س', 'a_ar' => 'ج' ) ), 'areas_served' => array( $bad, 'Manama' ) ),
		'updated_at' => $bad,
	);
	$raw['delivery_places'][] = array( 'id' => $i + 1, 'name' => $bad, 'fee_incl_vat' => $bad );
}
$catalogue = WRC_View::clean_catalogue( $raw );
check( 'every hostile car survived cleaning', count( $bad_values ) === count( $catalogue['cars'] ) );

foreach ( array( 'en', 'ar' ) as $lang ) {
	try {
		$html = render( 'list.php', array( 'view' => 'list', 'lang' => $lang, 'slug' => '', 'car' => null, 'catalogue' => $catalogue ) );
		check( "list ($lang) renders", false !== strpos( $html, 'wrc-grid' ) && false !== strpos( $html, '<!--footer-->' ) );
		check( "list ($lang) has no raw script", false === strpos( $html, '<script>x' ) && false === strpos( $html, 'javascript:' ) );
	} catch ( Throwable $e ) {
		check( "list ($lang) renders: " . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine(), false );
	}
	foreach ( $catalogue['cars'] as $car ) {
		try {
			$html = render( 'car.php', array( 'view' => 'car', 'lang' => $lang, 'slug' => $car['slug'], 'car' => $car, 'catalogue' => $catalogue ) );
			check( "car {$car['slug']} ($lang) renders", false !== strpos( $html, 'data-quote' ) && false !== strpos( $html, '<!--footer-->' ) );
			check( "car {$car['slug']} ($lang) has the request form with honeypot", false !== strpos( $html, 'data-request' ) && false !== strpos( $html, 'name="' . WRC_Booking::HONEYPOT . '"' ) && false !== strpos( $html, 'data-turnstile' ) && false !== strpos( $html, 'wrc-deposit-note' ) );
			check( "car {$car['slug']} ($lang) escapes", false === strpos( $html, '<script>x' ) && false === strpos( $html, '<b>Crown' ) && false === strpos( $html, 'javascript:' ) );
		} catch ( Throwable $e ) {
			check( "car {$car['slug']} ($lang) renders: " . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine(), false );
		}
	}
}

echo $failures ? "\n{$failures} of {$count} checks FAILED\n" : "All {$count} render checks passed.\n";
exit( $failures ? 1 : 0 );
