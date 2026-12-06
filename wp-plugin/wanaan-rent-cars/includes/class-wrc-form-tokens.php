<?php
/**
 * One token per opened "Request booking" form, holding its request_key.
 *
 * The token is fetched when the visitor opens the form (never printed into a
 * page that a cache could serve to someone else). The request_key it holds:
 *  - is made on the server, once;
 *  - is resent unchanged when the ERP's answer was unknown (unreachable, 5xx),
 *    so a retry can never make a second request (the ERP answers a repeated
 *    key with the first request);
 *  - is replaced after a definite "no" (fields, not available), because the
 *    corrected form is a different body and the ERP refuses a reused key;
 *  - is burnt on success.
 *
 * The store is passed in (WordPress transients in the plugin, an array in tests).
 */

defined( 'ABSPATH' ) || exit;

final class WRC_Form_Tokens {

	const TTL = 7200;

	/** @var callable(string): mixed */
	private $get;

	/** @var callable(string, mixed, int): void */
	private $set;

	/** @var callable(string): void */
	private $delete;

	public function __construct( callable $get, callable $set, callable $delete ) {
		$this->get    = $get;
		$this->set    = $set;
		$this->delete = $delete;
	}

	/** WordPress transients. */
	public static function wordpress() {
		return new self(
			static function ( $k ) { return get_transient( $k ); },
			static function ( $k, $v, $ttl ) { set_transient( $k, $v, $ttl ); },
			static function ( $k ) { delete_transient( $k ); }
		);
	}

	public static function valid_token( $token ) {
		return is_string( $token ) && 1 === preg_match( '/^[a-f0-9]{40}$/', $token );
	}

	/** @return string a new token for a form opened now, for one car. */
	public function issue( $slug, $now ) {
		$token = bin2hex( random_bytes( 20 ) );
		( $this->set )( self::key( $token ), array( 'request_key' => WRC_Booking::new_request_key(), 'issued_at' => (int) $now, 'slug' => (string) $slug ), self::TTL );

		return $token;
	}

	/** @return array{request_key:string, issued_at:int, slug:string}|null */
	public function find( $token ) {
		if ( ! self::valid_token( $token ) ) {
			return null;
		}
		$data = ( $this->get )( self::key( $token ) );
		if ( ! is_array( $data ) || ! WRC_Booking::valid_request_key( $data['request_key'] ?? null ) ) {
			return null;
		}

		return array( 'request_key' => (string) $data['request_key'], 'issued_at' => (int) ( $data['issued_at'] ?? 0 ), 'slug' => (string) ( $data['slug'] ?? '' ) );
	}

	/** After a definite "no": the next submit of this form gets a new key (same token and fill time). */
	public function rotate( $token ) {
		$data = $this->find( $token );
		if ( null !== $data ) {
			$data['request_key'] = WRC_Booking::new_request_key();
			( $this->set )( self::key( $token ), $data, self::TTL );
		}
	}

	/** After success: the token cannot be used again. */
	public function burn( $token ) {
		if ( self::valid_token( $token ) ) {
			( $this->delete )( self::key( $token ) );
		}
	}

	private static function key( $token ) {
		return 'wrc_form_' . $token;
	}
}
