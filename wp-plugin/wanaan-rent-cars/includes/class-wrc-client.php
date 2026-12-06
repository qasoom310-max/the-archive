<?php
/**
 * Talks to the Wanaan ERP's Rent Car Fares API, server to server.
 *
 * The catalogue (every car + the delivery places) is fetched once and kept:
 *  - fresh copy: a transient for FRESH_SECONDS, so a page view makes no ERP call;
 *  - last good copy: an option with its ETag. When the fresh copy runs out the
 *    ERP is asked with If-None-Match (304 = still the same); when the ERP
 *    cannot be reached, the last good copy keeps the pages up.
 * The ERP pings /wp-json/wanaan/v1/rent-cars/refresh on every change, which
 * drops the fresh copy, so changes show within seconds.
 */

defined( 'ABSPATH' ) || exit;

final class WRC_Client {

	const FRESH_TRANSIENT = 'wrc_catalogue_fresh';
	const LAST_GOOD       = 'wrc_catalogue_last_good';
	const LAST_ERROR      = 'wrc_last_error';
	const FRESH_SECONDS   = 600;
	const RETRY_SECONDS   = 60;
	const TIMEOUT         = 6;

	/** @return array<string,mixed> the catalogue ({cars:[], delivery_places:[]}), possibly empty. */
	public static function catalogue() {
		$fresh = get_transient( self::FRESH_TRANSIENT );
		if ( is_array( $fresh ) && isset( $fresh['cars'] ) ) {
			return $fresh;
		}

		$last  = get_option( self::LAST_GOOD, array() );
		$last  = is_array( $last ) ? $last : array();
		$etag  = isset( $last['etag'] ) ? (string) $last['etag'] : '';
		$data  = isset( $last['data'] ) && is_array( $last['data'] ) ? $last['data'] : null;
		$reply = self::request( 'GET', self::base_path(), '', '' !== $etag && null !== $data ? array( 'If-None-Match' => $etag ) : array() );

		if ( 304 === $reply['status'] && null !== $data ) {
			set_transient( self::FRESH_TRANSIENT, $data, self::FRESH_SECONDS );

			return $data;
		}
		if ( 200 === $reply['status'] && is_array( $reply['json'] ) && isset( $reply['json']['cars'] ) && is_array( $reply['json']['cars'] ) ) {
			$data = self::clean_catalogue( $reply['json'] );
			update_option( self::LAST_GOOD, array( 'etag' => (string) $reply['etag'], 'data' => $data, 'at' => time() ), false );
			set_transient( self::FRESH_TRANSIENT, $data, self::FRESH_SECONDS );
			delete_option( self::LAST_ERROR );

			return $data;
		}

		// The ERP could not be asked: keep showing what we had, and try again in a minute.
		$fallback = null !== $data ? $data : array( 'cars' => array(), 'delivery_places' => array() );
		set_transient( self::FRESH_TRANSIENT, $fallback, self::RETRY_SECONDS );

		return $fallback;
	}

	/** Drops the fresh copy (the ERP said something changed). The last good copy stays. */
	public static function forget() {
		delete_transient( self::FRESH_TRANSIENT );
	}

	/**
	 * @param array<string,mixed> $body a checked WRC_View::quote_body()
	 * @return array{status:int, json:mixed}
	 */
	public static function quote( $slug, array $body ) {
		$reply = self::request( 'POST', self::base_path() . '/' . rawurlencode( (string) $slug ) . '/quote', (string) wp_json_encode( $body ) );

		return array( 'status' => $reply['status'], 'json' => $reply['json'] );
	}

	/** @return array{ok:bool, message:string} for the settings page's "Test connection". */
	public static function test() {
		$reply = self::request( 'GET', self::base_path(), '' );
		if ( 200 === $reply['status'] && is_array( $reply['json'] ) && isset( $reply['json']['cars'] ) ) {
			self::forget();

			return array( 'ok' => true, 'message' => sprintf( 'Connected. The ERP lists %d car(s) for the website.', count( (array) $reply['json']['cars'] ) ) );
		}
		$error = get_option( self::LAST_ERROR, '' );

		return array( 'ok' => false, 'message' => '' !== $error ? (string) $error : 'The ERP answered ' . $reply['status'] . '.' );
	}

	private static function base_path() {
		return '/api/v1/workspaces/' . (int) WRC_Settings::get( 'workspace' ) . '/rent-cars';
	}

	/**
	 * One signed request. The path signed is exactly the path sent.
	 *
	 * @return array{status:int, json:mixed, etag:string}
	 */
	private static function request( $method, $path, $body, array $extra_headers = array() ) {
		$none   = array( 'status' => 0, 'json' => null, 'etag' => '' );
		$secret = WRC_Settings::secret();
		$base   = rtrim( (string) WRC_Settings::get( 'erp_url' ), '/' );
		if ( '' === $secret ) {
			update_option( self::LAST_ERROR, 'No shared secret is set (Settings → Rent cars, or WANAAN_RENT_CARS_SECRET in wp-config.php).', false );

			return $none;
		}
		if ( ! WRC_View::is_https( $base ) || (int) WRC_Settings::get( 'workspace' ) < 1 ) {
			update_option( self::LAST_ERROR, 'The ERP address (https) or the database number is missing.', false );

			return $none;
		}

		$response = wp_remote_request(
			$base . $path,
			array(
				'method'      => $method,
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				) + $extra_headers + WRC_Signature::headers( $method, $path, $body, $secret ),
				'body'        => 'GET' === $method ? null : $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			update_option( self::LAST_ERROR, 'Could not reach the ERP: ' . $response->get_error_message(), false );

			return $none;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) {
			update_option( self::LAST_ERROR, 'The ERP refused the request (401): check the shared secret, the database number, and that the catalogue is switched on in the ERP.', false );
		} elseif ( $status >= 500 ) {
			update_option( self::LAST_ERROR, 'The ERP answered ' . $status . '.', false );
		}

		return array(
			'status' => $status,
			'json'   => json_decode( (string) wp_remote_retrieve_body( $response ), true ),
			'etag'   => (string) wp_remote_retrieve_header( $response, 'etag' ),
		);
	}

	/** Keeps only what the pages use, in the shapes they expect. */
	private static function clean_catalogue( array $json ) {
		$cars = array();
		foreach ( (array) $json['cars'] as $car ) {
			if ( is_array( $car ) && isset( $car['slug'] ) && is_string( $car['slug'] ) && 1 === preg_match( '/^[a-z0-9-]+$/', $car['slug'] ) ) {
				$cars[] = $car;
			}
		}
		$places = array();
		foreach ( (array) ( $json['delivery_places'] ?? array() ) as $place ) {
			if ( is_array( $place ) && isset( $place['id'] ) && is_numeric( $place['id'] ) ) {
				$places[] = $place;
			}
		}

		return array(
			'cars'            => $cars,
			'delivery_places' => $places,
			'vat_rate'        => isset( $json['vat_rate'] ) && is_numeric( $json['vat_rate'] ) ? (float) $json['vat_rate'] : 10.0,
			'version'         => isset( $json['version'] ) ? (int) $json['version'] : 0,
		);
	}
}
