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
 *  GET  /wp-json/wanaan/v1/rent-cars/form-token — a token for a booking form
 *       opened now (holds its server-made request_key and fill time).
 *  POST /wp-json/wanaan/v1/rent-cars/request  — "Request booking" → the ERP's
 *       booking-request endpoint (step 4), after every check here.
 */

defined( 'ABSPATH' ) || exit;

final class WRC_Rest {

	const NS                  = 'wanaan/v1';
	const QUOTES_PER_MIN      = 30;
	const SITE_QUOTES_PER_MIN = 200;
	const QUOTE_CACHE_SECONDS = 60;
	const MINUTE_TTL            = 70;
	const HOUR_TTL              = 3700;
	const TOKENS_PER_HOUR       = 30;
	const BOOKINGS_PER_HOUR     = 10;
	const SITE_BOOKINGS_PER_MIN = 20;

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
			'/rent-cars/form-token',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'form_token' ),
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

	/** A token for a "Request booking" form opened now (never in the cached page itself). */
	public static function form_token( WP_REST_Request $request ) {
		$slug = (string) $request->get_param( 'slug' );
		if ( 1 !== preg_match( '/^[a-z0-9-]{1,120}$/', $slug ) || self::over( 'wrc_t_' . md5( self::visitor() . '|' . gmdate( 'YmdH' ) ), self::TOKENS_PER_HOUR, self::HOUR_TTL ) ) {
			return self::reply( array( 'error' => 'busy' ), 429 );
		}

		return self::reply( array( 'token' => WRC_Form_Tokens::wordpress()->issue( $slug, time() ) ), 200 );
	}

	/**
	 * "Request booking" → the ERP (step 4). Checked here first: the nonce, the
	 * load limits, the form token (its request_key and fill time), the honeypot,
	 * Turnstile when configured, the visitor's details and the trip. Only then
	 * the signed call. The visitor gets our own words for every answer.
	 */
	public static function booking_request( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		$params = is_array( $params ) ? $params : array();
		$lang   = 'ar' === ( $params['lang'] ?? '' ) ? 'ar' : 'en';
		// $extra wins over the defaults (e.g. kind "expired", which makes the page fetch a new token).
		$fail   = static function ( $key, $status, $extra = array() ) use ( $lang ) {
			return self::reply( array_merge( array( 'kind' => 'error', 'message' => WRC_Strings::get( $key, $lang ) ), $extra ), $status );
		};
		$busy   = static function () use ( $lang ) {
			return self::reply( array( 'kind' => 'busy', 'message' => WRC_Strings::get( 'error_too_many_requests', $lang ) ), 429 );
		};

		if ( ! wp_verify_nonce( (string) $request->get_header( 'x_wp_nonce' ), 'wp_rest' ) ) {
			return $fail( 'error_generic', 403 );
		}
		if ( self::over( 'wrc_b_' . md5( self::visitor() . '|' . gmdate( 'YmdH' ) ), self::BOOKINGS_PER_HOUR, self::HOUR_TTL ) ) {
			return $busy();
		}

		$tokens = WRC_Form_Tokens::wordpress();
		$token  = $params['token'] ?? '';
		$form   = $tokens->find( $token );
		$slug   = (string) ( $params['slug'] ?? '' );
		if ( null === $form || $form['slug'] !== $slug ) {
			return $fail( 'error_expired', 422, array( 'kind' => 'expired' ) );
		}
		// The site-wide cap counts only requests that carry a real form token, so
		// junk posts cannot use it up and lock real customers out.
		if ( self::over( 'wrc_bs_' . gmdate( 'YmdHi' ), self::SITE_BOOKINGS_PER_MIN, self::MINUTE_TTL ) ) {
			return $busy();
		}
		$spam = WRC_Booking::spam_check( $params, $form['issued_at'], time() );
		if ( null !== $spam ) {
			return $fail( $spam, 422, array( 'kind' => 'error_expired' === $spam ? 'expired' : 'error' ) );
		}
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! WRC_Booking::turnstile_ok( WRC_Settings::turnstile_site_key() ? WRC_Settings::turnstile_secret() : '', $params['turnstile'] ?? '', self::visitor(), array( __CLASS__, 'post_form' ), $host ) ) {
			return $fail( 'error_captcha', 422 );
		}
		if ( null === WRC_View::find_car( WRC_Client::catalogue(), $slug ) ) {
			return $fail( 'error_request_refused', 404 );
		}

		$checked = WRC_Booking::customer( is_array( $params['customer'] ?? null ) ? $params['customer'] : array() );
		if ( $checked['errors'] ) {
			$fields = array();
			foreach ( $checked['errors'] as $field ) {
				$fields[ $field ] = WRC_Strings::get( 'field_' . $field, $lang );
			}

			return self::reply( array( 'kind' => 'fields', 'message' => WRC_Strings::get( 'error_fields', $lang ), 'fields' => $fields ), 422 );
		}
		$trip = WRC_View::quote_body( is_array( $params['trip'] ?? null ) ? $params['trip'] : array() );
		if ( ! is_array( $trip ) ) {
			return self::reply( array( 'kind' => 'fields', 'message' => WRC_Strings::get( 'error_fields', $lang ), 'fields' => array( 'dates' => WRC_Strings::get( 'field_dates', $lang ) ) ), 422 );
		}

		$answer  = WRC_Client::booking( $slug, WRC_Booking::erp_body( $trip, $checked['customer'], $form['request_key'], $lang ) );
		$outcome = WRC_Booking::outcome( $answer['status'], $answer['json'], $lang );
		if ( 'received' === $outcome['kind'] ) {
			$tokens->burn( $token );
		} elseif ( ! $outcome['keep_key'] ) {
			$tokens->rotate( $token );
		}
		$status = $outcome['status'];
		unset( $outcome['status'], $outcome['keep_key'] );

		return self::reply( $outcome, $status );
	}

	/**
	 * POSTs a form for the Turnstile check.
	 *
	 * @return array<string,mixed>|null the decoded answer, null when unreachable
	 */
	public static function post_form( $url, array $form ) {
		$response = wp_remote_post( $url, array( 'timeout' => 5, 'redirection' => 0, 'body' => $form ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return is_array( $json ) ? $json : null;
	}

	/** At most QUOTES_PER_MIN quotes a minute from one visitor. */
	private static function too_many() {
		return self::over( 'wrc_q_' . md5( self::visitor() . '|' . gmdate( 'YmdHi' ) ), self::QUOTES_PER_MIN );
	}

	/** At most SITE_QUOTES_PER_MIN fresh quotes a minute for the whole site, however many visitors. */
	private static function site_too_busy() {
		return self::over( 'wrc_qs_' . gmdate( 'YmdHi' ), self::SITE_QUOTES_PER_MIN );
	}

	/**
	 * Counts one more under $key and says whether the limit was already reached.
	 * $ttl must outlive the window the key names: 70 s for a per-minute key
	 * (…YmdHi), 3700 s for a per-hour key (…YmdH).
	 */
	public static function over( $key, $limit, $ttl = self::MINUTE_TTL ) {
		$n = (int) get_transient( $key );
		if ( $n >= $limit ) {
			return true;
		}
		set_transient( $key, $n + 1, (int) $ttl );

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

	public static function reply( array $body, $status ) {
		$response = new WP_REST_Response( $body, $status );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}
}
