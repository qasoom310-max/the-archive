<?php
/**
 * Search-engine and AI-answer tags for the car pages.
 *
 * On our pages this plugin writes the whole <head> SEO block itself — title,
 * description, canonical, robots, hreflang, Open Graph and JSON-LD — from the
 * car's APPROVED SEO/GEO fields in the ERP. Rank Math (active on the site)
 * would otherwise print the home page's tags for a virtual page, so its head
 * output is switched off on these pages only (everywhere else it is untouched).
 *
 * The car pages are added to the sitemap only once we own /rent/; the hidden
 * test pages (/rent-new/) are always noindex.
 */

defined( 'ABSPATH' ) || exit;

final class WRC_Seo {

	const SITEMAP_SLUG = 'rent-cars-sitemap.xml';

	/** @var array|null */
	private static $page = null;

	public static function init() {
		// The sitemap rule is added by WRC_Router::rules(), before its flush.
		add_filter( 'query_vars', static function ( $vars ) { $vars[] = 'wrc_sitemap'; return $vars; } );
		add_action( 'template_redirect', array( __CLASS__, 'sitemap' ), 0 );
		add_filter( 'rank_math/sitemap/index', array( __CLASS__, 'rank_math_index' ) );
	}

	/** Called by the router once it knows the page is ours. */
	public static function take_over_head( array $page ) {
		self::$page = $page;

		if ( defined( 'RANK_MATH_VERSION' ) ) {
			remove_all_actions( 'rank_math/head' );
		}
		// Polylang would print its own hreflang (pointing at the home pages) next to ours.
		add_filter( 'pll_rel_hreflang_attributes', '__return_empty_array', 99 );
		if ( function_exists( 'PLL' ) && is_object( PLL() ) && isset( PLL()->filters_links ) && is_object( PLL()->filters_links ) ) {
			remove_action( 'wp_head', array( PLL()->filters_links, 'wp_head' ) );
		}
		remove_action( 'wp_head', 'rel_canonical' );
		remove_action( 'wp_head', 'wp_shortlink_wp_head' );
		// The <title> is printed by head() below, never by WordPress here. Rank Math
		// takes WordPress's own <title> off and prints one inside its head block; that
		// block is switched off on these pages, so they came out with NO <title> at all
		// (seen on the live test pages, 2026-12-26). Taking WordPress's off as well means
		// there is exactly one, whatever the theme or another plugin does.
		remove_action( 'wp_head', '_wp_render_title_tag', 1 );
		remove_action( 'wp_head', '_block_template_render_title_tag', 1 );
		add_filter( 'wp_robots', '__return_empty_array', 99 );
		add_filter( 'pre_get_document_title', array( __CLASS__, 'title' ), 99999 );
		add_filter( 'language_attributes', array( __CLASS__, 'language_attributes' ), 99 );
		add_action( 'wp_head', array( __CLASS__, 'head' ), 1 );
	}

	/** WordPress prints the document title unescaped, so it is plain, escaped text here. */
	public static function title() {
		return esc_html( wp_strip_all_tags( self::meta()['title'] ) );
	}

	/** <html lang="ar" dir="rtl"> on the Arabic pages, whatever the site's default. */
	public static function language_attributes( $output ) {
		if ( null === self::$page ) {
			return $output;
		}

		return 'ar' === self::$page['lang'] ? 'lang="ar" dir="rtl"' : 'lang="en-US" dir="ltr"';
	}

	/** @return array{title:string, description:string, canonical:string, alternate:array<string,string>, image:string, noindex:bool} */
	public static function meta() {
		$page   = self::$page;
		$lang   = $page['lang'];
		$site   = get_bloginfo( 'name' );
		$noindex = ! WRC_Settings::get( 'takeover' );

		if ( 'car' === $page['view'] && is_array( $page['car'] ) ) {
			$car   = $page['car'];
			$name  = WRC_View::name( $car, $lang );
			$title = WRC_View::text( $car['seo']['title'] ?? null, $lang );
			$desc  = WRC_View::text( $car['seo']['description'] ?? null, $lang );
			if ( '' === $desc ) {
				$desc = WRC_View::text( $car['geo']['summary'] ?? null, $lang );
			}
			$main  = WRC_View::main_image( $car );

			return array(
				'title'       => '' !== $title ? $title : $name . ' | ' . $site,
				'description' => $desc,
				'canonical'   => WRC_Router::url( $lang, $car['slug'] ),
				'alternate'   => self::alternates( $car['slug'] ),
				'image'       => is_array( $main ) && WRC_View::is_https( $main['large'] ?? '' ) ? $main['large'] : '',
				'noindex'     => $noindex,
			);
		}

		// The list. Filters work in the browser, so a filtered list has no address of its own.
		return array(
			'title'       => WRC_Strings::get( 'list_title', $lang ) . ' | ' . $site,
			'description' => WRC_Strings::get( 'list_intro', $lang ),
			'canonical'   => WRC_Router::url( $lang ),
			'alternate'   => self::alternates( null ),
			'image'       => '',
			'noindex'     => $noindex,
		);
	}

	/** @return array<string,string> hreflang => URL */
	private static function alternates( $slug ) {
		$out = array( 'en' => WRC_Router::url( 'en', $slug ) );
		if ( WRC_Settings::serves_arabic() ) {
			$out['ar'] = WRC_Router::url( 'ar', $slug );
		}
		$out['x-default'] = $out['en'];

		return $out;
	}

	public static function head() {
		if ( null === self::$page ) {
			return;
		}
		$meta = self::meta();
		$lang = self::$page['lang'];

		echo "\n<!-- Wanaan Rent Cars -->\n";
		echo '<title>' . esc_html( wp_strip_all_tags( $meta['title'] ) ) . '</title>' . "\n";
		if ( '' !== $meta['description'] ) {
			echo '<meta name="description" content="' . esc_attr( $meta['description'] ) . '">' . "\n";
		}
		echo '<meta name="robots" content="' . ( $meta['noindex'] ? 'noindex, nofollow' : 'index, follow, max-image-preview:large' ) . '">' . "\n";
		echo '<link rel="canonical" href="' . esc_url( $meta['canonical'] ) . '">' . "\n";
		foreach ( $meta['alternate'] as $hreflang => $url ) {
			echo '<link rel="alternate" hreflang="' . esc_attr( $hreflang ) . '" href="' . esc_url( $url ) . '">' . "\n";
		}
		echo '<meta property="og:type" content="' . ( 'car' === self::$page['view'] ? 'product' : 'website' ) . '">' . "\n";
		echo '<meta property="og:locale" content="' . ( 'ar' === $lang ? 'ar_BH' : 'en_US' ) . '">' . "\n";
		echo '<meta property="og:title" content="' . esc_attr( $meta['title'] ) . '">' . "\n";
		if ( '' !== $meta['description'] ) {
			echo '<meta property="og:description" content="' . esc_attr( $meta['description'] ) . '">' . "\n";
		}
		echo '<meta property="og:url" content="' . esc_url( $meta['canonical'] ) . '">' . "\n";
		echo '<meta property="og:site_name" content="' . esc_attr( get_bloginfo( 'name' ) ) . '">' . "\n";
		if ( '' !== $meta['image'] ) {
			echo '<meta property="og:image" content="' . esc_url( $meta['image'] ) . '">' . "\n";
			echo '<meta property="og:image:width" content="1600"><meta property="og:image:height" content="1200">' . "\n";
			echo '<meta name="twitter:card" content="summary_large_image">' . "\n";
		}

		if ( 'car' === self::$page['view'] && is_array( self::$page['car'] ) ) {
			$blocks = WRC_View::car_json_ld(
				self::$page['car'],
				$lang,
				$meta['canonical'],
				WRC_Router::url( $lang ),
				home_url( 'ar' === $lang ? '/ar/' : '/' ),
				(string) WRC_Settings::get( 'business_name' ),
				WRC_Settings::whatsapp()
			);
			foreach ( $blocks as $block ) {
				echo '<script type="application/ld+json">' . WRC_View::json_for_script( $block ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- JSON with HTML-special characters hex-escaped.
			}
		}
		echo "<!-- /Wanaan Rent Cars -->\n";
	}

	// ── Sitemap ──

	public static function sitemap_rule() {
		add_rewrite_rule( '^' . preg_quote( self::SITEMAP_SLUG, '#' ) . '$', 'index.php?wrc_sitemap=1', 'top' );
	}

	/** /rent-cars-sitemap.xml: the list and every car, both languages. Empty until we own /rent/. */
	public static function sitemap() {
		if ( ! get_query_var( 'wrc_sitemap' ) ) {
			return;
		}
		if ( ! WRC_Settings::get( 'takeover' ) ) {
			status_header( 404 );
			exit;
		}
		$urls = array();
		$langs = WRC_Settings::serves_arabic() ? array( 'en', 'ar' ) : array( 'en' );
		foreach ( $langs as $lang ) {
			$urls[] = array( 'loc' => WRC_Router::url( $lang ), 'lastmod' => '' );
		}
		foreach ( (array) ( WRC_Client::catalogue()['cars'] ?? array() ) as $car ) {
			foreach ( $langs as $lang ) {
				$urls[] = array( 'loc' => WRC_Router::url( $lang, $car['slug'] ), 'lastmod' => is_string( $car['updated_at'] ?? null ) ? (string) $car['updated_at'] : '' );
			}
		}
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
		foreach ( $urls as $url ) {
			echo '<url><loc>' . esc_url( $url['loc'] ) . '</loc>' . ( '' !== $url['lastmod'] ? '<lastmod>' . esc_html( $url['lastmod'] ) . '</lastmod>' : '' ) . "</url>\n";
		}
		echo '</urlset>';
		exit;
	}

	/** Adds our sitemap to Rank Math's sitemap index, once we own /rent/. */
	public static function rank_math_index( $xml ) {
		if ( ! WRC_Settings::get( 'takeover' ) ) {
			return $xml;
		}

		return $xml . '<sitemap><loc>' . esc_url( home_url( '/' . self::SITEMAP_SLUG ) ) . '</loc></sitemap>' . "\n";
	}
}
