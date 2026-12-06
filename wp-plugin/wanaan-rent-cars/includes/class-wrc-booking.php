<?php
/**
 * "Request booking": everything that needs no WordPress, so the tests can run it.
 *
 *  - the visitor's details, checked the way the ERP checks them (the ERP checks again);
 *  - anti-spam: a honeypot field and a minimum fill time;
 *  - Cloudflare Turnstile verification (the HTTP call is passed in);
 *  - the ERP body (step 4 contract, "booking-request" in the ERP's CLAUDE.md);
 *  - what the visitor is told for each ERP answer — never the ERP's raw words.
 */

defined( 'ABSPATH' ) || exit;

final class WRC_Booking {

	/** A real person takes at least this long to fill the form in. */
	const MIN_FILL_SECONDS = 4;

	/** A form token older than this is refused (the visitor gets a new one). */
	const MAX_FORM_SECONDS = 7200;

	/** A nonsense field name no browser autofill or password manager will ever fill. */
	const HONEYPOT = 'wrc_zq7_fax';

	/** The Turnstile action the widget is rendered with; Cloudflare echoes it back. */
	const TURNSTILE_ACTION = 'wrc_booking';

	const TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

	/** Bahrain / GCC mobile numbers as the ERP accepts them: country code => allowed national lengths. */
	const PHONE_COUNTRIES = array(
		'973' => array( 8 ),
		'966' => array( 9 ),
		'971' => array( 8, 9 ),
		'965' => array( 8 ),
		'974' => array( 8 ),
		'968' => array( 8 ),
	);

	/** "+97336123456" from what a visitor typed, or null. 8 digits alone are taken as Bahrain. */
	public static function normalise_phone( $typed ) {
		if ( ! is_string( $typed ) ) {
			return null;
		}
		$s = preg_replace( '/[\s\-().]/u', '', $typed );
		if ( 0 === strpos( $s, '+' ) ) {
			$s = substr( $s, 1 );
		} elseif ( 0 === strpos( $s, '00' ) ) {
			$s = substr( $s, 2 );
		}
		if ( '' === $s || ! ctype_digit( $s ) ) {
			return null;
		}
		if ( 8 === strlen( $s ) ) {
			$s = '973' . $s;
		}
		foreach ( self::PHONE_COUNTRIES as $code => $lengths ) {
			if ( 0 === strpos( $s, (string) $code ) && in_array( strlen( $s ) - strlen( (string) $code ), $lengths, true ) ) {
				return '+' . $s;
			}
		}

		return null;
	}

	/** Text without control, bidi and zero-width characters, trimmed. */
	public static function clean_text( $value, $max, $multiline = false ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = preg_replace( '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $value );
		$value = $multiline
			? preg_replace( '/[^\P{C}\n]/u', '', str_replace( "\r", '', (string) $value ) )
			: preg_replace( '/\p{C}/u', ' ', (string) $value );
		$value = trim( preg_replace( $multiline ? '/[ \t]+/' : '/\s+/u', ' ', (string) $value ) );

		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	/**
	 * @param array<string,mixed> $in name, phone, email, notes
	 * @return array{customer: array<string,mixed>, errors: list<string>} errors are field keys: name, phone, email, notes
	 */
	public static function customer( array $in ) {
		$errors = array();
		$name   = self::clean_text( $in['name'] ?? '', 120 );
		if ( '' === $name ) {
			$errors[] = 'name';
		}
		$phone = self::normalise_phone( $in['phone'] ?? '' );
		if ( null === $phone ) {
			$errors[] = 'phone';
		}
		$email = self::clean_text( $in['email'] ?? '', 160 );
		if ( '' !== $email && false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			$errors[] = 'email';
		}
		$raw_notes = is_string( $in['notes'] ?? null ) ? $in['notes'] : '';
		if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $raw_notes ) : strlen( $raw_notes ) ) > 1000 ) {
			$errors[] = 'notes';
		}
		$notes = self::clean_text( $raw_notes, 1000, true );

		return array(
			'customer' => array(
				'name'  => $name,
				'phone' => (string) $phone,
				'email' => '' === $email ? null : $email,
				'notes' => '' === $notes ? null : $notes,
			),
			'errors'   => $errors,
		);
	}

	/**
	 * Honeypot empty, and the form held for at least MIN_FILL_SECONDS (and not ancient).
	 *
	 * @return string|null an error key, or null when it looks like a person
	 */
	public static function spam_check( array $in, $issued_at, $now ) {
		$honeypot = $in[ self::HONEYPOT ] ?? '';
		if ( ! is_string( $honeypot ) || '' !== trim( $honeypot ) ) {
			return 'error_spam';
		}
		$elapsed = (int) $now - (int) $issued_at;
		if ( $elapsed < self::MIN_FILL_SECONDS ) {
			return 'error_spam';
		}
		if ( $elapsed > self::MAX_FORM_SECONDS ) {
			return 'error_expired';
		}

		return null;
	}

	/**
	 * Cloudflare Turnstile, checked on the server before anything goes to the ERP.
	 * Passes only on success === true, for OUR site's hostname and OUR action, so a
	 * token solved on another site (or for another form) is refused.
	 *
	 * @param callable $post function(string $url, array $form): ?array — the decoded JSON answer, or null when unreachable
	 * @param string   $host this site's host name, e.g. www.wanaan-bh.com
	 */
	public static function turnstile_ok( $secret, $token, $ip, callable $post, $host = '' ) {
		if ( '' === (string) $secret ) {
			return true; // not configured: honeypot + timing only
		}
		if ( ! is_string( $token ) || '' === $token || strlen( $token ) > 2048 ) {
			return false;
		}
		$form = array( 'secret' => (string) $secret, 'response' => $token );
		if ( is_string( $ip ) && false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			$form['remoteip'] = $ip;
		}
		$answer = $post( self::TURNSTILE_VERIFY_URL, $form );
		if ( ! is_array( $answer ) || true !== ( $answer['success'] ?? null ) ) {
			return false;
		}
		if ( self::TURNSTILE_ACTION !== ( $answer['action'] ?? null ) ) {
			return false;
		}
		$expected = strtolower( preg_replace( '/^www\./i', '', (string) $host ) );
		$got      = is_string( $answer['hostname'] ?? null ) ? strtolower( preg_replace( '/^www\./i', '', $answer['hostname'] ) ) : '';

		return '' === $expected || $expected === $got;
	}

	/** A request_key the ERP accepts: 32 of A-Za-z0-9. */
	public static function new_request_key() {
		$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
		$key      = '';
		for ( $i = 0; $i < 32; $i++ ) {
			$key .= $alphabet[ random_int( 0, 61 ) ];
		}

		return $key;
	}

	public static function valid_request_key( $key ) {
		return is_string( $key ) && 1 === preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $key );
	}

	/**
	 * The ERP body: the checked trip (WRC_View::quote_body) + the checked customer.
	 *
	 * @param array<string,mixed> $trip
	 * @param array<string,mixed> $customer
	 */
	public static function erp_body( array $trip, array $customer, $request_key, $lang ) {
		$body = array( 'request_key' => (string) $request_key );
		foreach ( array( 'pickup', 'return', 'drop_off_place_id', 'collection_place_id', 'extras' ) as $key ) {
			if ( array_key_exists( $key, $trip ) ) {
				$body[ $key ] = $trip[ $key ];
			}
		}
		$body['customer'] = array(
			'name'  => (string) $customer['name'],
			'phone' => (string) $customer['phone'],
			'email' => $customer['email'],
			'notes' => $customer['notes'],
		);
		$body['language'] = 'ar' === $lang ? 'ar' : 'en';

		return $body;
	}

	/**
	 * What the visitor is told, from the ERP's status and answer. Never the ERP's own words.
	 *
	 * @return array{kind:string, status:int, message:string, reference?:string, fields?:array<string,string>, keep_key:bool}
	 *   kind: received | unavailable | busy | fields | error | down. keep_key: the same request_key may be resent.
	 */
	public static function outcome( $status, $json, $lang ) {
		$status = (int) $status;
		$json   = is_array( $json ) ? $json : array();

		if ( 200 === $status || 201 === $status ) {
			$ref = isset( $json['request']['reference'] ) && is_string( $json['request']['reference'] ) && 1 === preg_match( '#^[A-Za-z0-9/_-]{1,40}$#', $json['request']['reference'] ) ? $json['request']['reference'] : '';
			if ( '' !== $ref ) {
				return array(
					'kind'      => 'received',
					'status'    => 200,
					'reference' => $ref,
					'message'   => sprintf( WRC_Strings::get( 'request_received', $lang ), $ref ),
					'keep_key'  => false,
				);
			}

			return self::down( $lang, true );
		}

		$error = isset( $json['error'] ) && is_string( $json['error'] ) ? strtolower( $json['error'] ) : '';

		// The key was used before with a different body: the ERP already holds a
		// request from this form (e.g. the first send went through but its answer
		// was lost, then the visitor changed a field). Say so; the token is burnt.
		if ( 409 === $status && 'request_key already used' === $error ) {
			return array( 'kind' => 'received', 'status' => 200, 'message' => WRC_Strings::get( 'request_already', $lang ), 'keep_key' => false );
		}
		if ( 409 === $status && 'not available' === $error ) {
			$next    = isset( $json['availability']['next_available_pickup'] ) && is_string( $json['availability']['next_available_pickup'] ) ? WRC_View::date_label( $json['availability']['next_available_pickup'] ) : '';
			$message = WRC_Strings::get( 'unavailable', $lang ) . ( '' !== $next ? ' — ' . sprintf( WRC_Strings::get( 'next_free', $lang ), $next ) : '' );

			return array( 'kind' => 'unavailable', 'status' => 409, 'message' => $message, 'keep_key' => false );
		}
		if ( 429 === $status ) {
			return array( 'kind' => 'busy', 'status' => 429, 'message' => WRC_Strings::get( 'error_too_many_requests', $lang ), 'keep_key' => false );
		}
		if ( 422 === $status ) {
			$fields = array();
			foreach ( (array) ( $json['fields'] ?? array() ) as $field ) {
				$ours = self::field_for( $field );
				if ( null !== $ours ) {
					$fields[ $ours ] = WRC_Strings::get( 'field_' . $ours, $lang );
				}
			}
			if ( $fields ) {
				return array( 'kind' => 'fields', 'status' => 422, 'message' => WRC_Strings::get( 'error_fields', $lang ), 'fields' => $fields, 'keep_key' => false );
			}

			// Not a field problem: bad dates, a place or extra no longer offered, instant mode…
			return array( 'kind' => 'error', 'status' => 422, 'message' => WRC_Strings::get( 'error_request_refused', $lang ), 'keep_key' => false );
		}
		if ( 404 === $status ) {
			return array( 'kind' => 'error', 'status' => 404, 'message' => WRC_Strings::get( 'error_request_refused', $lang ), 'keep_key' => false );
		}

		// 0 (unreachable), 5xx, 401, or anything unexpected: the outcome is unknown, so the
		// same key may be resent — the ERP answers a repeat with the first request.
		return self::down( $lang, 0 === $status || $status >= 500 );
	}

	private static function down( $lang, $keep_key ) {
		return array( 'kind' => 'down', 'status' => 502, 'message' => WRC_Strings::get( 'error_request_down', $lang ), 'keep_key' => (bool) $keep_key );
	}

	/** The ERP's field key ("customer.phone", "pickup", "extras.0.id") → our form field, or null. */
	private static function field_for( $field ) {
		if ( ! is_string( $field ) ) {
			return null;
		}
		$map = array(
			'customer.name'  => 'name',
			'customer.phone' => 'phone',
			'customer.email' => 'email',
			'customer.notes' => 'notes',
			'pickup'         => 'dates',
			'return'         => 'dates',
		);
		if ( isset( $map[ $field ] ) ) {
			return $map[ $field ];
		}

		return 0 === strpos( $field, 'extras' ) || false !== strpos( $field, 'place' ) ? 'trip' : null;
	}
}
