<?php
/**
 * The <head> block of our pages: every page must carry exactly ONE <title>,
 * written by this plugin. (The live test pages had none: Rank Math prints the
 * title inside its own head block, which is switched off on our pages.)
 * Run from this folder:  php head.php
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
$GLOBALS['wrc_removed'] = array();
$GLOBALS['wrc_added']   = array();
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return preg_match( '#^https?://#i', (string) $s ) ? htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ) : ''; }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function home_url( $path = '' ) { return 'https://site.test' . $path; }
function get_option( $name, $default = false ) { return $default; }
function get_bloginfo( $what = '' ) { return 'Wanaan & Co'; }
function add_filter( $hook, $callback, $priority = 10 ) { $GLOBALS['wrc_added'][] = $hook; }
function add_action( $hook, $callback, $priority = 10 ) { $GLOBALS['wrc_added'][] = $hook; }
function remove_action( $hook, $callback, $priority = 10 ) { $GLOBALS['wrc_removed'][] = array( $hook, $callback, $priority ); }
function remove_all_actions( $hook ) { $GLOBALS['wrc_removed'][] = array( $hook, '*', 0 ); }

require WRC_DIR . 'includes/class-wrc-signature.php';
require WRC_DIR . 'includes/class-wrc-strings.php';
require WRC_DIR . 'includes/class-wrc-view.php';
require WRC_DIR . 'includes/class-wrc-booking.php';
require WRC_DIR . 'includes/class-wrc-settings.php';
require WRC_DIR . 'includes/class-wrc-router.php';
require WRC_DIR . 'includes/class-wrc-seo.php';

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

/** The head block of one page, and the title inside it. */
function head_of( array $page ) {
	$GLOBALS['wrc_removed'] = array();
	WRC_Seo::take_over_head( $page );
	ob_start();
	try {
		WRC_Seo::head();
	} finally {
		$html = (string) ob_get_clean();
	}
	preg_match( '#<title>(.*?)</title>#s', $html, $found );

	return array( $html, $found[1] ?? null );
}

$car = array(
	'slug' => 'toyota-crown',
	'name' => array( 'en' => 'Toyota <b>Crown</b>', 'ar' => 'تويوتا كراون' ),
	'year' => 2025,
	'seo'  => array( 'title' => array( 'en' => '', 'ar' => '' ), 'description' => array( 'en' => 'A quiet saloon.', 'ar' => 'سيارة هادئة.' ) ),
);
$titled        = $car;
$titled['seo'] = array( 'title' => array( 'en' => 'Rent a Crown <script>x</script> & drive', 'ar' => 'استأجر كراون' ) );

foreach ( array( 'en', 'ar' ) as $lang ) {
	// The list.
	list( $html, $title ) = head_of( array( 'view' => 'list', 'lang' => $lang, 'slug' => null, 'car' => null, 'catalogue' => array() ) );
	check( "list ($lang) has exactly one title", 1 === substr_count( $html, '<title>' ) && 1 === substr_count( $html, '</title>' ) );
	check( "list ($lang) title is the list name and the site", $title === esc_html( WRC_Strings::get( 'list_title', $lang ) . ' | Wanaan & Co' ) );
	check( "list ($lang) title is escaped", false !== strpos( (string) $title, 'Wanaan &amp; Co' ) );
	check( "list ($lang) title equals what other code is told", $title === WRC_Seo::title() );
	check( "list ($lang) title comes before the description", strpos( $html, '<title>' ) < strpos( $html, '<meta name="description"' ) );
	check(
		"list ($lang) switches WordPress's own title off",
		in_array( array( 'wp_head', '_wp_render_title_tag', 1 ), $GLOBALS['wrc_removed'], true )
			&& in_array( array( 'wp_head', '_block_template_render_title_tag', 1 ), $GLOBALS['wrc_removed'], true )
	);

	// A car with no SEO title of its own: its name and the site.
	list( $html, $title ) = head_of( array( 'view' => 'car', 'lang' => $lang, 'slug' => 'toyota-crown', 'car' => $car, 'catalogue' => array() ) );
	check( "car ($lang) has exactly one title", 1 === substr_count( $html, '<title>' ) );
	check( "car ($lang) title falls back to the name and the site", is_string( $title ) && false !== strpos( $title, 'en' === $lang ? 'Crown' : 'كراون' ) && false !== strpos( $title, 'Wanaan &amp; Co' ) );
	check( "car ($lang) title carries no tag from the name", is_string( $title ) && false === strpos( $title, '<' ) && false === strpos( $title, '&lt;b' ) );

	// A car with its own SEO title: that title, with nothing dangerous in it.
	list( $html, $title ) = head_of( array( 'view' => 'car', 'lang' => $lang, 'slug' => 'toyota-crown', 'car' => $titled, 'catalogue' => array() ) );
	check( "titled car ($lang) has exactly one title", 1 === substr_count( $html, '<title>' ) );
	check( "titled car ($lang) uses the car's own title", is_string( $title ) && false !== strpos( $title, 'en' === $lang ? 'Rent a Crown' : 'استأجر كراون' ) );
	check( "titled car ($lang) title holds no script", is_string( $title ) && false === stripos( $title, 'script' ) && false === strpos( $title, '<' ) );
}

echo $failures ? "\n{$failures} of {$count} checks FAILED\n" : "All {$count} head checks passed.\n";
exit( $failures ? 1 : 0 );
