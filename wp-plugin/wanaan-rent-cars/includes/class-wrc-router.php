<?php
/**
 * The car pages, as virtual pages inside the active theme:
 *
 *   /{prefix}/              the list          /ar/{prefix}/              in Arabic
 *   /{prefix}/{slug}/       one car           /ar/{prefix}/{slug}/       in Arabic
 *
 * {prefix} is "rent-new" (hidden, noindex) until "Take over /rent/ URLs" is
 * switched on at the switch-over (Step 7); then it is "rent", the old
 * Booking & Rental Manager addresses redirect (301) to the new pages, and the
 * car pages go into the sitemap.
 */

defined( 'ABSPATH' ) || exit;

final class WRC_Router {

	const QV_VIEW = 'wrc_view';
	const QV_SLUG = 'wrc_slug';
	const QV_LANG = 'wrc_lang';

	const RULES_VERSION_OPTION = 'wrc_rules_version';

	/** @var array{view:string, lang:string, slug:string, car:?array, catalogue:array}|null */
	private static $page = null;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'rules' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'parse_request', array( __CLASS__, 'parse_request' ) );
		add_filter( 'posts_pre_query', array( __CLASS__, 'no_posts' ), 10, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'redirect_old_addresses' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'prepare' ), 5 );
		add_filter( 'template_include', array( __CLASS__, 'template' ), 99 );
	}

	public static function rules() {
		$prefix = preg_quote( WRC_Settings::prefix(), '#' );
		add_rewrite_rule( '^(ar/)?' . $prefix . '/?$', 'index.php?' . self::QV_VIEW . '=list&' . self::QV_LANG . '=$matches[1]', 'top' );
		add_rewrite_rule( '^(ar/)?' . $prefix . '/([a-z0-9-]+)/?$', 'index.php?' . self::QV_VIEW . '=car&' . self::QV_SLUG . '=$matches[2]&' . self::QV_LANG . '=$matches[1]', 'top' );
		WRC_Seo::sitemap_rule();

		// Flush once whenever the prefix (or this plugin's rules) changed.
		$version = WRC_VERSION . '|' . WRC_Settings::prefix();
		if ( get_option( self::RULES_VERSION_OPTION ) !== $version ) {
			flush_rewrite_rules( false );
			update_option( self::RULES_VERSION_OPTION, $version, true );
		}
	}

	public static function query_vars( $vars ) {
		return array_merge( $vars, array( self::QV_VIEW, self::QV_SLUG, self::QV_LANG ) );
	}

	/** Our page: no posts, no 404, no "home". */
	public static function parse_request( WP $wp ) {
		if ( empty( $wp->query_vars[ self::QV_VIEW ] ) ) {
			return;
		}
		$lang = ! empty( $wp->query_vars[ self::QV_LANG ] ) ? 'ar' : 'en';
		if ( 'ar' === $lang && ! WRC_Settings::serves_arabic() ) {
			$wp->query_vars = array( 'error' => '404' );

			return;
		}
		self::$page = array(
			'view'      => 'car' === $wp->query_vars[ self::QV_VIEW ] ? 'car' : 'list',
			'lang'      => $lang,
			'slug'      => isset( $wp->query_vars[ self::QV_SLUG ] ) ? (string) $wp->query_vars[ self::QV_SLUG ] : '',
			'car'       => null,
			'catalogue' => array(),
		);
	}

	/** The main query runs no SQL on our pages. */
	public static function no_posts( $posts, $query ) {
		if ( null !== self::$page && $query instanceof WP_Query && $query->is_main_query() ) {
			$query->found_posts   = 0;
			$query->max_num_pages = 0;

			return array();
		}

		return $posts;
	}

	public static function current() {
		return self::$page;
	}

	/**
	 * Once we own /rent/: an old car address goes (301) to the car that
	 * replaces it; anything else under /rent/ that is not one of ours goes to
	 * the list.
	 */
	public static function redirect_old_addresses() {
		if ( ! WRC_Settings::get( 'takeover' ) || is_admin() ) {
			return;
		}
		$path  = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$under = 1 === preg_match( '#^/(ar/)?rent(/|$)#i', $path );
		// Only our own addresses and pages that do not exist: an existing page is never taken.
		if ( ! $under && ! is_404() ) {
			return;
		}
		$catalogue = WRC_Client::catalogue();
		$target    = WRC_View::redirect_for( $catalogue, $path, WRC_Settings::LIVE_PREFIX );
		if ( null !== $target ) {
			wp_safe_redirect( home_url( $target ), 301, 'Wanaan Rent Cars' );
			exit;
		}
		// The old plugin's category pages, which no longer exist.
		$category = WRC_View::old_category_target( $path, WRC_Settings::LIVE_PREFIX );
		if ( null !== $category ) {
			wp_safe_redirect( home_url( $category ), 301, 'Wanaan Rent Cars' );
			exit;
		}
		// An old /rent/<slug>/ we no longer have.
		$asked = WRC_View::normalise_path( $path );
		if ( null !== $asked && 1 === preg_match( '#^/(ar/)?rent/([^/]+)/$#', $asked, $m ) && null === WRC_View::find_car( $catalogue, $m[2] ) ) {
			wp_safe_redirect( home_url( WRC_View::path( WRC_Settings::LIVE_PREFIX, '' !== $m[1] ? 'ar' : 'en' ) ), 301, 'Wanaan Rent Cars' );
			exit;
		}
	}

	/** Loads the catalogue, answers 404 for an unknown car, sets the status and head. */
	public static function prepare() {
		if ( null === self::$page ) {
			return;
		}
		global $wp_query;
		self::$page['catalogue'] = WRC_Client::catalogue();
		if ( 'car' === self::$page['view'] ) {
			self::$page['car'] = WRC_View::find_car( self::$page['catalogue'], self::$page['slug'] );
			if ( null === self::$page['car'] ) {
				self::$page = null;
				$wp_query->set_404();
				status_header( 404 );
				nocache_headers();

				return;
			}
		}
		$wp_query->is_404     = false;
		$wp_query->is_home    = false;
		$wp_query->is_page    = true;
		$wp_query->is_singular = true;
		status_header( 200 );

		WRC_Seo::take_over_head( self::$page );
	}

	public static function template( $template ) {
		if ( null === self::$page ) {
			return $template;
		}

		return WRC_DIR . 'templates/' . ( 'car' === self::$page['view'] ? 'car.php' : 'list.php' );
	}

	/** Full URL of the list or a car, in a language. */
	public static function url( $lang, $slug = null ) {
		return home_url( WRC_View::path( WRC_Settings::prefix(), $lang, $slug ) );
	}
}
