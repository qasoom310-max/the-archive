<?php
/**
 * The plugin's REST routes:
 *
 *  POST /wp-json/wanaan/v1/rent-cars/refresh  — the ERP says the catalogue changed.
 *       Server to server; the ERP's HMAC signature is the only credential.
 *  POST /wp-json/wanaan/v1/rent-cars/quote    — the car page asks for a price.
 *       Public. The load limits are what protect the ERP: 30 a minute per
 *       visitor, 200 a minute for the whole site, identical questions answered
 *       from a 60-second cache. (The REST nonce is anonymous — the same for every
 *       logged-out visitor — so it only stops other sites' pages, not scripts.)
 *       The secret never leaves this server; only figures and labels go back.
 *  POST /wp-json/wanaan/v1/rent-cars/request  — "Request booking".
 *       TODO (Step 4): send the request to the ERP's booking endpoint (with an
 *       idempotency key). Until then it books nothing and says so honestly.
 */

defined( 'ABSPATH' ) || exit;

final class WRC_Rest {

	const NS                  = 'wanaan/v1';
	const QUOTES_PER_MIN      = 30;
	const SITE_QUOTES_PER_MIN = 200;
	const QUOTE_CACHE_SECONDS = 60;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			self::NS,
			'/rent-cars/refresh',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'refresh' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/rent-cars/quote',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'quote' ),
				'permission_callback' => '__return_true',
			)
		);
		// A fresh nonce for a page served from the page cache with an expired one.
		register_rest_route(
			self::NS,
			'/rent-cars/nonce',
			array(
				'methods'             => 'GET',
				'callback'            => static function () { return self::reply( array( 'nonce' => wp_create_nonce( 'wp_rest' ) ), 200 ); },
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/rent-cars/request',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'booking_request' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/** The ERP's ping. Checked against the exact path it was sent to and the raw body. */
	public static function refresh( WP_REST_Request $request ) {
		$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$ok   = WRC_Signature::verify(
			'POST',
			$path,
			(string) $request->get_body(),
			(string) $request->get_header( 'x_wanaan_timestamp' ),
			(string) $request->get_header( 'x_wanaan_signature' ),
			WRC_Settings::secret()
		);
		if ( ! $ok ) {
			return self::reply( array( 'error' => 'unauthorized' ), 401 );
		}
		$body = json_decode( (string) $request->get_body(), true );
		$ws   = is_array( $body ) && isset( $body['ws'] ) && is_numeric( $body['ws'] ) ? (int) $body['ws'] : null;
		if ( null !== $ws && $ws !== (int) WRC_Settings::get( 'workspace' ) ) {
			return self::reply( array( 'error' => 'other database' ), 409 );
		}

		WRC_Client::forget();

		return self::reply( array( 'ok' => true ), 200 );
	}

	public static function quote( WP_REST_Request $request ) {
		if ( ! wp_verify_nonce( (string) $request->get_header( 'x_wp_nonce' ), 'wp_rest' ) ) {
			return self::reply( array( 'error' => 'error_generic' ), 403 );
		}
		$lang = 'ar' === $request->get_param( 'lang' ) ? 'ar' : 'en';
		if ( self::too_many() ) {
			return self::reply( array( 'error' => WRC_Strings::get( 'error_busy', $lang ) ), 429 );
		}
		$slug = (string) $request->get_param( 'slug' );
		if ( 1 !== preg_match( '/^[a-z0-9-]{1,120}$/', $slug ) || null === WRC_View::find_car( WRC_Client::catalogue(), $slug ) ) {
			return self::reply( array( 'error' => WRC_Strings::get( 'error_generic', $lang ) ), 404 );
		}
		$params = $request->get_json_params();
		$body   = WRC_View::quote_body( is_array( $params ) ? $params : array() );
		if ( ! is_array( $body ) ) {
			return self::reply( array( 'error' => WRC_Strings::get( $body, $lang ) ), 422 );
		}

		// The same question within a minute (many visitors, the same dates) is answered from cache.
		$key    = 'wrc_qc_' . sha1( $slug . '|' . $lang . '|' . wp_json_encode( $body ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return self::reply( $cached, 200 );
		}
		if ( self::site_too_busy() ) {
			return self::reply( array( 'error' => WRC_Strings::get( 'error_busy', $lang ) ), 429 );
		}

		$answer = WRC_Client::quote( $slug, $body );
		if ( 422 === $answer['status'] ) {
			return self::reply( array( 'error' => WRC_Strings::get( 'error_dates', $lang ) ), 422 );
		}
		$public = 200 === $answer['status'] ? WRC_View::public_quote( $answer['json'], $lang ) : null;
		if ( null === $public ) {
			return self::reply( array( 'error' => WRC_Strings::get( 'error_generic', $lang ) ), 502 );
		}
		set_transient( $key, $public, self::QUOTE_CACHE_SECONDS );

		return self::reply( $public, 200 );
	}

	/** TODO (Step 4): forward to the ERP. Today it books nothing and tells the visitor so. */
	public static function booking_request( WP_REST_Request $request ) {
		$lang = 'ar' === $request->get_param( 'lang' ) ? 'ar' : 'en';

		return self::reply(
			array(
				'status'  => 'coming_soon',
				'message' => WRC_Strings::get( 'coming_soon', $lang ),
			),
			501
		);
	}

	/** At most QUOTES_PER_MIN quotes a minute from one visitor. */
	private static function too_many() {
		return self::over( 'wrc_q_' . md5( self::visitor() . '|' . gmdate( 'YmdHi' ) ), self::QUOTES_PER_MIN );
	}

	/** At most SITE_QUOTES_PER_MIN fresh quotes a minute for the whole site, however many visitors. */
	private static function site_too_busy() {
		return self::over( 'wrc_qs_' . gmdate( 'YmdHi' ), self::SITE_QUOTES_PER_MIN );
	}

	private static function over( $key, $limit ) {
		$n = (int) get_transient( $key );
		if ( $n >= $limit ) {
			return true;
		}
		set_transient( $key, $n + 1, 70 );

		return false;
	}

	/**
	 * Who is asking: REMOTE_ADDR, unless the site sits behind ONE proxy named in
	 * the settings (off by default; any other header is ignored, since a visitor
	 * can send whatever headers it likes).
	 */
	private static function visitor() {
		$header = (string) WRC_Settings::get( 'proxy_header' );
		if ( in_array( $header, WRC_Settings::PROXY_HEADERS, true ) && ! empty( $_SERVER[ $header ] ) ) {
			$first = trim( explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) )[0] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( false !== filter_var( $first, FILTER_VALIDATE_IP ) ) {
				return $first;
			}
		}

		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
	}

	private static function reply( array $body, $status ) {
		$response = new WP_REST_Response( $body, $status );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}
}
