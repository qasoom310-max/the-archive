<?php
/**
 * The plugin's REST routes:
 *
 *  POST /wp-json/wanaan/v1/rent-cars/refresh  — the ERP says the catalogue changed.
 *       Server to server; the ERP's HMAC signature is the only credential.
 *  POST /wp-json/wanaan/v1/rent-cars/quote    — the car page asks for a price.
 *       Public: checked input, a WordPress nonce, 30 a minute per visitor; the
 *       secret never leaves this server and only figures and labels go back.
 *  POST /wp-json/wanaan/v1/rent-cars/request  — "Request booking".
 *       TODO (Step 4): send the request to the ERP's booking endpoint (with an
 *       idempotency key). Until then it books nothing and says so honestly.
 */

defined( 'ABSPATH' ) || exit;

final class WRC_Rest {

	const NS             = 'wanaan/v1';
	const QUOTES_PER_MIN = 30;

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

		$answer = WRC_Client::quote( $slug, $body );
		if ( 422 === $answer['status'] ) {
			return self::reply( array( 'error' => WRC_Strings::get( 'error_dates', $lang ) ), 422 );
		}
		$public = 200 === $answer['status'] ? WRC_View::public_quote( $answer['json'], $lang ) : null;
		if ( null === $public ) {
			return self::reply( array( 'error' => WRC_Strings::get( 'error_generic', $lang ) ), 502 );
		}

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
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key = 'wrc_q_' . md5( $ip . '|' . gmdate( 'YmdHi' ) );
		$n   = (int) get_transient( $key );
		if ( $n >= self::QUOTES_PER_MIN ) {
			return true;
		}
		set_transient( $key, $n + 1, 70 );

		return false;
	}

	private static function reply( array $body, $status ) {
		$response = new WP_REST_Response( $body, $status );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}
}
