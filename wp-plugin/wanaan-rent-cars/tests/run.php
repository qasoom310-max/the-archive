<?php
/**
 * Tests for the parts of the plugin that need no WordPress.
 * Run from this folder:  php run.php
 *
 * The signature is checked against the ERP's own PortalSignature class (in this
 * repo), so the plugin and the ERP can never drift apart.
 */

define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../includes/class-wrc-signature.php';
require __DIR__ . '/../includes/class-wrc-strings.php';
require __DIR__ . '/../includes/class-wrc-view.php';
require __DIR__ . '/../../../Modules/Limousine/Support/PortalSignature.php';

use Modules\Limousine\Support\PortalSignature;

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
function same( $name, $expected, $actual ) {
	check( $name . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')', $expected === $actual );
}

// ── Signature: identical to the ERP ──
$secret = str_repeat( 'ab', 32 );
$cases  = array(
	array( 'GET', '/api/v1/workspaces/7/rent-cars', '', '1765000000' ),
	array( 'GET', '/api/v1/workspaces/7/rent-cars/toyota-crown/availability?pickup=2026-12-10T10%3A00%3A00%2B03%3A00&return=2026-12-13T10%3A00', '', '1765000001' ),
	array( 'POST', '/api/v1/workspaces/7/rent-cars/toyota-crown/quote', '{"pickup":"2026-12-10T10:00:00+03:00","return":"2026-12-13T10:00:00+03:00","extras":[{"id":3,"qty":1}]}', '1765000002' ),
	array( 'post', '/wp-json/wanaan/v1/rent-cars/refresh', '{"version":12,"ws":7}', '1765000003' ),
);
foreach ( $cases as $i => $c ) {
	same( "signature matches the ERP #$i", PortalSignature::signRequest( $c[0], $c[1], $c[2], $c[3], $secret ), WRC_Signature::sign( $c[0], $c[1], $c[2], $c[3], $secret ) );
}
// A fixed vector, so a change to either side is noticed even if both changed together.
same( 'fixed vector', hash_hmac( 'sha256', "GET\n/api/v1/workspaces/7/rent-cars\n1765000000.", $secret ), WRC_Signature::sign( 'GET', '/api/v1/workspaces/7/rent-cars', '', '1765000000', $secret ) );

$now  = 1765000100;
$body = '{"version":12,"ws":7}';
$sig  = PortalSignature::signRequest( 'POST', '/wp-json/wanaan/v1/rent-cars/refresh', $body, (string) $now, $secret );
check( 'verify accepts the ERP ping', WRC_Signature::verify( 'POST', '/wp-json/wanaan/v1/rent-cars/refresh', $body, (string) $now, $sig, $secret, $now ) );
check( 'verify accepts upper-case hex', WRC_Signature::verify( 'POST', '/wp-json/wanaan/v1/rent-cars/refresh', $body, (string) $now, strtoupper( $sig ), $secret, $now ) );
check( 'verify refuses another body', ! WRC_Signature::verify( 'POST', '/wp-json/wanaan/v1/rent-cars/refresh', '{"version":13,"ws":7}', (string) $now, $sig, $secret, $now ) );
check( 'verify refuses another path', ! WRC_Signature::verify( 'POST', '/wp-json/wanaan/v1/rent-cars/refresh/', $body, (string) $now, $sig, $secret, $now ) );
check( 'verify refuses an old timestamp', ! WRC_Signature::verify( 'POST', '/wp-json/wanaan/v1/rent-cars/refresh', $body, (string) $now, $sig, $secret, $now + 301 ) );
check( 'verify refuses an empty secret', ! WRC_Signature::verify( 'POST', '/wp-json/wanaan/v1/rent-cars/refresh', $body, (string) $now, hash_hmac( 'sha256', "POST\n/wp-json/wanaan/v1/rent-cars/refresh\n{$now}.{$body}", '' ), '', $now ) );
check( 'verify refuses a non-numeric timestamp', ! WRC_Signature::verify( 'POST', '/x', '', '12a', 'abc', $secret, $now ) );
$headers = WRC_Signature::headers( 'GET', '/api/v1/workspaces/7/rent-cars', '', $secret, 1765000000 );
same( 'headers carry the timestamp', '1765000000', $headers['X-Wanaan-Timestamp'] );
same( 'headers carry the signature', WRC_Signature::sign( 'GET', '/api/v1/workspaces/7/rent-cars', '', '1765000000', $secret ), $headers['X-Wanaan-Signature'] );

// ── A car as the ERP sends it ──
$car = array(
	'slug'             => 'toyota-crown',
	'replaces_old_url' => 'https://www.wanaan-bh.com/rent/toyota-crown-old/',
	'name'             => array( 'en' => 'Toyota Crown', 'ar' => 'تويوتا كراون' ),
	'category'         => 'sedan',
	'year'             => 2024,
	'or_similar'       => true,
	'specs'            => array( 'seats' => 5, 'doors' => 4, 'bags' => 3, 'transmission' => 'automatic', 'fuel' => 'hybrid' ),
	'on_request'       => false,
	'prices'           => array(
		'tiers'                 => array(
			array( 'from_days' => 7, 'per_day' => 15.0, 'per_day_incl_vat' => 16.5 ),
			array( 'from_days' => 1, 'per_day' => 20.0, 'per_day_incl_vat' => 22.0 ),
		),
		'monthly'               => 300.0,
		'monthly_incl_vat'      => 330.0,
		'deposit'               => 50.0,
		'from_per_day_incl_vat' => 16.5,
	),
	'extras'           => array( array( 'id' => 3, 'name' => array( 'en' => 'Child seat', 'ar' => 'مقعد أطفال' ), 'price' => 2.0, 'price_incl_vat' => 2.2, 'per' => 'day' ) ),
	'images'           => array(
		array( 'main' => false, 'large' => 'https://erp.test/s/b-1600.jpg', 'medium' => 'https://erp.test/s/b-600.jpg', 'small' => 'https://erp.test/s/b-300.jpg', 'alt' => array( 'en' => '', 'ar' => '' ) ),
		array( 'main' => true, 'large' => 'https://erp.test/s/a-1600.jpg', 'medium' => 'https://erp.test/s/a-600.jpg', 'small' => 'javascript:alert(1)', 'alt' => array( 'en' => 'Crown front', 'ar' => '' ) ),
	),
	'seo'              => array( 'title' => array( 'en' => 'Rent Toyota Crown in Bahrain', 'ar' => '' ), 'description' => array( 'en' => 'Desc', 'ar' => 'وصف' ), 'image_alt' => array( 'en' => 'Toyota Crown', 'ar' => 'تويوتا كراون' ) ),
	'geo'              => array(
		'summary'      => array( 'en' => 'Hybrid sedan from 16.500 BD a day.', 'ar' => '' ),
		'faq'          => array( array( 'q_en' => 'Saudi?', 'a_en' => 'No.', 'q_ar' => 'السعودية؟', 'a_ar' => '' ), array( 'q_en' => 'Deposit?', 'a_en' => '50 BD.', 'q_ar' => 'التأمين؟', 'a_ar' => '50 د.ب.' ) ),
		'areas_served' => array( 'Manama', ' ', 'Juffair' ),
	),
	'updated_at'       => '2026-12-06T20:15:00+00:00',
);
$catalogue = array( 'cars' => array( $car, array( 'slug' => 'gmc-yukon', 'replaces_old_url' => '/ar/rent/yukon/', 'name' => array( 'en' => 'GMC Yukon' ), 'prices' => array( 'monthly_incl_vat' => 990.0 ) ) ) );

same( 'money BHD 3 dp', '1,234.500 BD', WRC_View::money( 1234.5, 'en' ) );
same( 'money in Arabic', '22.000 د.ب', WRC_View::money( 22, 'ar' ) );
same( 'text falls back to the other language', 'Rent Toyota Crown in Bahrain', WRC_View::text( $car['seo']['title'], 'ar' ) );
same( 'name with year', 'Toyota Crown 2024', WRC_View::name( $car, 'en' ) );
same( 'main image first', 'https://erp.test/s/a-1600.jpg', WRC_View::gallery( $car )[0]['large'] );
same( 'srcset skips a non-https size', 'https://erp.test/s/a-600.jpg 600w, https://erp.test/s/a-1600.jpg 1600w', WRC_View::srcset( WRC_View::main_image( $car ) ) );
same( 'alt: the picture\'s own', 'Crown front', WRC_View::alt( $car, WRC_View::main_image( $car ), 'en' ) );
same( 'alt: the SEO alt when the picture has none', 'تويوتا كراون', WRC_View::alt( $car, $car['images'][0], 'ar' ) );
same( 'headline: from price per day', 'From 16.500 BD / day', WRC_View::headline_price( $car, 'en' ) );
same( 'headline: month-only card', '990.000 BD / month', WRC_View::headline_price( $catalogue['cars'][1], 'en' ) );
same( 'sort price: month-only is month / 30', 33.0, WRC_View::sort_price( $catalogue['cars'][1] ) );
$rows = WRC_View::price_rows( $car, 'en' );
same( 'price rows: tiers sorted, then the month', array( '1–2 days', '7+ days', '30 days' ), array_column( $rows, 'label' ) );
same( 'price rows: incl. VAT figures', '22.000 BD', $rows[0]['amount'] );
same( 'spec chips', array( '5 seats', '4 doors', '3 bags', 'Automatic', 'Hybrid' ), WRC_View::spec_chips( $car, 'en' ) );
same( 'faq keeps only complete pairs (ar)', array( array( 'q' => 'التأمين؟', 'a' => '50 د.ب.' ) ), WRC_View::faq( $car, 'ar' ) );
same( 'areas drop blanks', array( 'Manama', 'Juffair' ), WRC_View::areas( $car ) );
same( 'date label in Bahrain time', '6 Dec 2026', WRC_View::date_label( $car['updated_at'] ) );
same( 'find car', 'gmc-yukon', WRC_View::find_car( $catalogue, 'gmc-yukon' )['slug'] );
check( 'find car: unknown', null === WRC_View::find_car( $catalogue, 'nope' ) );

// ── Addresses and redirects ──
same( 'path: list', '/rent-new/', WRC_View::path( 'rent-new', 'en' ) );
same( 'path: Arabic car', '/ar/rent/toyota-crown/', WRC_View::path( 'rent', 'ar', 'toyota-crown' ) );
same( 'normalise full URL', '/rent/toyota-crown-old/', WRC_View::normalise_path( 'https://www.wanaan-bh.com/RENT/toyota-crown-old' ) );
check( 'normalise empty', null === WRC_View::normalise_path( '' ) );
check( 'normalise root', null === WRC_View::normalise_path( 'https://x/' ) );
same( 'redirect old address to its car', '/rent/toyota-crown/', WRC_View::redirect_for( $catalogue, '/rent/toyota-crown-old', 'rent' ) );
same( 'redirect keeps Arabic', '/ar/rent/gmc-yukon/', WRC_View::redirect_for( $catalogue, '/ar/rent/yukon/', 'rent' ) );
check( 'no redirect for an unrelated path', null === WRC_View::redirect_for( $catalogue, '/about-us/', 'rent' ) );
check( 'no redirect loop onto itself', null === WRC_View::redirect_for( array( 'cars' => array( array( 'slug' => 'a', 'replaces_old_url' => '/rent/a/' ) ) ), '/rent/a/', 'rent' ) );

// Our own live addresses are never redirected, whatever a "replaces old page" says.
$guarded = array(
	'cars' => array(
		array( 'slug' => 'a', 'replaces_old_url' => '/rent/' ),
		array( 'slug' => 'b', 'replaces_old_url' => '/ar/rent/a/' ),
		array( 'slug' => 'c', 'replaces_old_url' => '/rent/old-c/' ),
	),
);
check( 'guard: the list is never redirected', null === WRC_View::redirect_for( $guarded, '/rent/', 'rent' ) );
check( 'guard: the Arabic list is never redirected', null === WRC_View::redirect_for( array( 'cars' => array( array( 'slug' => 'a', 'replaces_old_url' => '/ar/rent/' ) ) ), '/ar/rent/', 'rent' ) );
check( 'guard: another current car (ar) is never redirected', null === WRC_View::redirect_for( $guarded, '/ar/rent/a/', 'rent' ) );
same( 'guard: a real old address still redirects', '/rent/c/', WRC_View::redirect_for( $guarded, '/rent/old-c', 'rent' ) );

// ── Hostile shapes: every field the wrong type ──
$hostile_values = array( null, array(), array( 'x' => array( 1 ) ), new stdClass(), true, -1, 'x', NAN, INF );
foreach ( $hostile_values as $i => $bad ) {
	$hostile = array(
		'slug' => 'car-' . $i, 'replaces_old_url' => $bad, 'name' => $bad, 'category' => $bad, 'year' => $bad, 'or_similar' => $bad,
		'specs' => $bad, 'on_request' => $bad, 'prices' => array( 'tiers' => array( $bad, array( 'from_days' => $bad, 'per_day_incl_vat' => $bad ) ), 'monthly_incl_vat' => $bad, 'deposit' => $bad, 'from_per_day_incl_vat' => $bad ),
		'km' => $bad, 'insurance' => array( 'included' => $bad, 'excess' => $bad ), 'rules' => $bad, 'extras' => array( $bad, array( 'id' => $bad, 'name' => $bad, 'price_incl_vat' => $bad ) ),
		'images' => array( $bad, array( 'large' => $bad, 'alt' => $bad ) ), 'seo' => $bad, 'geo' => array( 'summary' => $bad, 'faq' => array( $bad ), 'areas_served' => $bad ), 'updated_at' => $bad,
	);
	$clean = WRC_View::clean_car( $hostile );
	check( "hostile #$i: still a car", is_array( $clean ) && 'car-' . $i === $clean['slug'] );
	check( "hostile #$i: strings are strings", is_string( $clean['category'] ) && is_string( $clean['name']['en'] ) && is_string( $clean['replaces_old_url'] ) && is_string( $clean['updated_at'] ) );
	check( "hostile #$i: no bad picture", array() === $clean['images'] || WRC_View::is_https( $clean['images'][0]['large'] ) );
	check( "hostile #$i: numbers or null", null === $clean['prices']['deposit'] || is_float( $clean['prices']['deposit'] ) );
	check( "hostile #$i: renders headline without error", null === WRC_View::headline_price( $clean, 'ar' ) || is_string( WRC_View::headline_price( $clean, 'ar' ) ) );
	check( "hostile #$i: json-ld builds", is_array( WRC_View::car_json_ld( $clean, 'en', 'https://s/c/', 'https://s/', 'https://s/', 'W', '' ) ) );
	check( "hostile #$i: strings lookup safe", '' === WRC_Strings::get( $bad, 'en' ) || is_string( WRC_Strings::get( $bad, 'en' ) ) );
}
check( 'hostile: no slug → dropped', null === WRC_View::clean_car( array( 'slug' => array( 'a' ) ) ) );
check( 'hostile: bad slug chars → dropped', null === WRC_View::clean_car( array( 'slug' => '../x' ) ) );
$cat = WRC_View::clean_catalogue( array( 'cars' => array( array( 'slug' => 'a' ), array( 'slug' => 'a' ), 'junk' ), 'delivery_places' => array( array( 'id' => 'x' ), array( 'id' => 2, 'name' => 'Airport', 'fee_incl_vat' => '5.5' ) ), 'vat_rate' => array() ) );
same( 'clean catalogue: duplicate slugs dropped', 1, count( $cat['cars'] ) );
same( 'clean catalogue: places coerced', array( array( 'id' => 2, 'name' => array( 'en' => 'Airport', 'ar' => '' ), 'fee' => 0.0, 'fee_incl_vat' => 5.5 ) ), $cat['delivery_places'] );
same( 'clean catalogue: vat default', 10.0, $cat['vat_rate'] );
same( 'clean catalogue: garbage', array( 'cars' => array(), 'delivery_places' => array(), 'vat_rate' => 10.0, 'version' => 0 ), WRC_View::clean_catalogue( 'nope' ) );

// ── Structured data ──
$ld = WRC_View::car_json_ld( $car, 'en', 'https://site.test/rent/toyota-crown/', 'https://site.test/rent/', 'https://site.test/', 'Wanaan', '97312345678' );
same( 'json-ld: car, FAQ, breadcrumb', array( 'Car', 'FAQPage', 'BreadcrumbList' ), array_column( $ld, '@type' ) );
same( 'json-ld: offer in BHD incl. VAT', '16.500', $ld[0]['offers']['price'] );
check( 'json-ld: VAT included flag', true === $ld[0]['offers']['priceSpecification']['valueAddedTaxIncluded'] );
same( 'json-ld: per day', 'DAY', $ld[0]['offers']['priceSpecification']['referenceQuantity']['unitCode'] );
same( 'json-ld: seller telephone', '+97312345678', $ld[0]['offers']['seller']['telephone'] );
same( 'json-ld: seats', 5, $ld[0]['seatingCapacity'] );
same( 'json-ld: only https images', array( 'https://erp.test/s/a-1600.jpg', 'https://erp.test/s/b-1600.jpg' ), $ld[0]['image'] );
same( 'json-ld: FAQ has both English questions', 2, count( $ld[1]['mainEntity'] ) );
$script = WRC_View::json_for_script( array( 'x' => '</script><b>' ) );
check( 'json for script cannot close the tag', false === strpos( $script, '</script>' ) && false === strpos( $script, '<b>' ) );

// ── WhatsApp ──
same( 'whatsapp link', 'https://wa.me/97312345678?text=Hello%2C%20I%20would%20like%20to%20rent%20the%20Toyota%20Crown.', WRC_View::whatsapp_link( '+973 1234-5678', WRC_View::whatsapp_message( 'Toyota Crown', 'en' ) ) );
same( 'whatsapp without a number', '', WRC_View::whatsapp_link( '123', 'x' ) );
same( 'whatsapp message with dates (ar)', 'مرحباً، أرغب في استئجار كراون من 10 Dec إلى 13 Dec.', WRC_View::whatsapp_message( 'كراون', 'ar', '10 Dec', '13 Dec' ) );

// ── The quote question ──
$zone = new DateTimeZone( 'Asia/Bahrain' );
$now  = new DateTimeImmutable( '2026-12-06 12:00', $zone );
$body = WRC_View::quote_body(
	array(
		'pickup' => '2026-12-10T10:00', 'return' => '2026-12-13T10:00', 'drop_off_place_id' => '2', 'collection_place_id' => '',
		'extras' => array( array( 'id' => 3, 'qty' => 99 ), array( 'id' => 3 ), array( 'id' => 'x' ), array( 'id' => 4, 'qty' => -5 ) ),
		'secret' => 'ignored',
	),
	$now
);
same( 'quote body: dates in Bahrain with offset', '2026-12-10T10:00:00+03:00', $body['pickup'] );
same( 'quote body: place id kept, empty dropped', array( 'pickup', 'return', 'drop_off_place_id', 'extras' ), array_keys( $body ) );
same( 'quote body: extras deduped and qty clamped', array( array( 'id' => 3, 'qty' => 10 ), array( 'id' => 4, 'qty' => 1 ) ), $body['extras'] );
same( 'quote body: return before pick-up', 'error_dates', WRC_View::quote_body( array( 'pickup' => '2026-12-10T10:00', 'return' => '2026-12-09T10:00' ), $now ) );
same( 'quote body: bad format', 'error_dates', WRC_View::quote_body( array( 'pickup' => '10/12/2026', 'return' => '2026-12-13T10:00' ), $now ) );
same( 'quote body: too far ahead', 'error_dates', WRC_View::quote_body( array( 'pickup' => '2029-01-01T10:00', 'return' => '2029-01-05T10:00' ), $now ) );
same( 'quote body: too long', 'error_dates', WRC_View::quote_body( array( 'pickup' => '2026-12-10T10:00', 'return' => '2027-12-20T10:00' ), $now ) );
same( 'quote body: in the past', 'error_dates', WRC_View::quote_body( array( 'pickup' => '2026-12-01T10:00', 'return' => '2026-12-03T10:00' ), $now ) );

$public = WRC_View::public_quote(
	array(
		'quote'        => array( 'days' => 3, 'lines' => array( array( 'kind' => 'rental', 'label' => array( 'en' => '3 days', 'ar' => '3 أيام' ), 'qty' => 3, 'unit' => 18.0, 'amount' => 54.0 ) ), 'subtotal' => 54.0, 'vat_rate' => 10.0, 'vat_amount' => 5.4, 'total' => 59.4, 'deposit' => 50.0, 'secret_field' => 'x' ),
		'availability' => array( 'status' => 'unavailable', 'next_available_pickup' => '2026-12-15T10:00:00+03:00', 'plate' => '123' ),
	),
	'en'
);
same( 'public quote: total', '59.400 BD', $public['total'] );
same( 'public quote: VAT label', 'VAT 10%', $public['vat_label'] );
same( 'public quote: next free', 'Free from 15 Dec 2026', $public['next_free'] );
same( 'public quote: deposit line', '+ refundable deposit 50.000 BD', $public['deposit'] );
same( 'public quote: only known keys', array( 'days', 'lines', 'subtotal', 'vat_label', 'vat', 'total', 'deposit', 'status', 'next_free' ), array_keys( $public ) );
same( 'public quote: line has only label and amount', array( 'label', 'amount' ), array_keys( $public['lines'][0] ) );
same( 'public quote: unknown status → on request', 'on_request', WRC_View::public_quote( array( 'quote' => array(), 'availability' => array( 'status' => 'weird' ) ), 'en' )['status'] );
check( 'public quote: garbage → null', null === WRC_View::public_quote( 'x', 'en' ) );

// ── Strings: every key in both languages ──
foreach ( WRC_Strings::ALL as $key => $pair ) {
	check( "string $key has en and ar", '' !== $pair['en'] && '' !== $pair['ar'] );
	check( "string $key keeps its placeholders", substr_count( $pair['en'], '%' ) === substr_count( $pair['ar'], '%' ) );
}

echo $failures ? "\n{$failures} of {$count} checks FAILED\n" : "All {$count} checks passed.\n";
exit( $failures ? 1 : 0 );
