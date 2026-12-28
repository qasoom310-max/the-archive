<?php
/**
 * All database access to the service-order table lives here, so escaping and
 * the field list are in one place.
 */

defined( 'ABSPATH' ) || exit;

class WSO_Repository {

	/** Fields the ERP sends that map straight onto columns. */
	private static function payload_columns() {
		return array(
			'confirmation_no',
			'booking_no',
			'customer_name',
			'telephone',
			'service_date',
			'service_time',
			'vehicle',
			'flight_number',
			'pax_name',
			'pax_contact',
			'pickup',
			'dropoff',
			'remark',
		);
	}

	/**
	 * Create the row for a new ERP payment link, or update it in place if the
	 * ERP re-sends the same erp_payment_id. The token + status + payment fields
	 * are preserved on an update so a re-send can't unpay a link or move its URL.
	 *
	 * @param array $data Decoded ERP payload.
	 * @return object|null The stored row (with token), or null on failure.
	 */
	public static function upsert_from_erp( array $data ) {
		global $wpdb;

		$erp_payment_id = isset( $data['erp_payment_id'] ) ? absint( $data['erp_payment_id'] ) : 0;
		if ( $erp_payment_id <= 0 ) {
			return null;
		}

		$existing = self::find_by_erp_payment_id( $erp_payment_id );
		$now      = current_time( 'mysql' );

		$row = array(
			'erp_booking_id' => isset( $data['erp_booking_id'] ) ? absint( $data['erp_booking_id'] ) : null,
			'erp_leg_id'     => isset( $data['erp_leg_id'] ) ? absint( $data['erp_leg_id'] ) : null,
			'ws'             => ( isset( $data['ws'] ) && is_numeric( $data['ws'] ) ) ? (int) $data['ws'] : null,
			// A Rent A Car order or a limousine trip (older ERPs send none).
			'service'        => ( isset( $data['service'] ) && 'rental' === $data['service'] ) ? 'rental' : 'limousine',
			'customer_email' => isset( $data['email'] ) ? sanitize_email( (string) $data['email'] ) : null,
			'so_date'        => isset( $data['date'] ) ? sanitize_text_field( (string) $data['date'] ) : null,
			'amount'         => isset( $data['amount'] ) ? number_format( (float) $data['amount'], 3, '.', '' ) : '0.000',
			'currency'       => isset( $data['currency'] ) ? sanitize_text_field( (string) $data['currency'] ) : 'BHD',
			// The same amount in the currency the trips were priced in (SAR…),
			// shown beside the charge only; the card is charged in `currency`.
			'quoted_currency' => self::quoted_currency( $data ),
			'quoted_amount'   => null !== self::quoted_currency( $data ) ? number_format( (float) $data['quoted_amount'], 3, '.', '' ) : null,
			'updated_at'     => $now,
		);

		foreach ( self::payload_columns() as $col ) {
			$row[ $col ] = isset( $data[ $col ] ) ? sanitize_text_field( (string) $data[ $col ] ) : null;
		}

		// Every trip the link pays for (ERP 2026-11-28+): a booking of several
		// trips is paid with one link.
		$row['trips'] = self::clean_trips( isset( $data['trips'] ) ? $data['trips'] : null );

		if ( $existing ) {
			$wpdb->update( wanaan_so_table(), $row, array( 'id' => $existing->id ) );
			return self::find_by_erp_payment_id( $erp_payment_id );
		}

		$row['erp_payment_id'] = $erp_payment_id;
		$row['token']          = self::unique_token();
		$row['status']         = 'unpaid';
		$row['created_at']     = $now;

		$ok = $wpdb->insert( wanaan_so_table(), $row );
		if ( false === $ok ) {
			return null;
		}

		return self::find_by_erp_payment_id( $erp_payment_id );
	}

	/**
	 * A three-letter currency code sent with a positive amount; null otherwise.
	 *
	 * @param array $data Decoded ERP payload.
	 * @return string|null
	 */
	private static function quoted_currency( array $data ) {
		$code   = isset( $data['quoted_currency'] ) ? strtoupper( (string) $data['quoted_currency'] ) : '';
		$amount = isset( $data['quoted_amount'] ) && is_numeric( $data['quoted_amount'] ) ? (float) $data['quoted_amount'] : 0.0;
		$charge = isset( $data['currency'] ) ? strtoupper( (string) $data['currency'] ) : 'BHD';

		return ( preg_match( '/^[A-Z]{3}$/', $code ) && $amount > 0 && $code !== $charge ) ? $code : null;
	}

	/**
	 * The quoted line for a row, "1,197.00 SAR"; '' when there is none.
	 *
	 * @param object $row
	 * @return string
	 */
	public static function quoted( $row ) {
		if ( empty( $row->quoted_currency ) || ! isset( $row->quoted_amount ) || (float) $row->quoted_amount <= 0 ) {
			return '';
		}

		return number_format( (float) $row->quoted_amount, 2 ) . ' ' . $row->quoted_currency;
	}

	/**
	 * The ERP's trip list, cleaned and stored as JSON; null for one trip or none.
	 *
	 * @param mixed $trips
	 * @return string|null
	 */
	private static function clean_trips( $trips ) {
		if ( ! is_array( $trips ) ) {
			return null;
		}

		$clean = array();
		foreach ( array_slice( $trips, 0, 50 ) as $trip ) {
			if ( ! is_array( $trip ) ) {
				continue;
			}
			$item = array();
			foreach ( array( 'ref', 'date', 'time', 'pickup', 'dropoff', 'vehicle' ) as $key ) {
				$item[ $key ] = isset( $trip[ $key ] ) ? sanitize_text_field( (string) $trip[ $key ] ) : '';
			}
			$clean[] = $item;
		}

		return count( $clean ) > 1 ? wp_json_encode( $clean ) : null;
	}

	/**
	 * The trips stored on a row: a list when the link pays for several trips,
	 * otherwise empty (the single fields describe the one trip).
	 *
	 * @param object $row
	 * @return array<int, array<string, string>>
	 */
	public static function trips( $row ) {
		if ( ! isset( $row->trips ) || '' === (string) $row->trips ) {
			return array();
		}
		$trips = json_decode( (string) $row->trips, true );

		return is_array( $trips ) && count( $trips ) > 1 ? array_values( $trips ) : array();
	}

	/**
	 * A 32-char token, re-rolled on the astronomically-unlikely collision.
	 */
	private static function unique_token() {
		do {
			$token = bin2hex( random_bytes( 16 ) );
		} while ( self::find_by_token( $token ) );

		return $token;
	}

	public static function find_by_erp_payment_id( $erp_payment_id ) {
		global $wpdb;
		$table = wanaan_so_table();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE erp_payment_id = %d", absint( $erp_payment_id ) )
		);
	}

	public static function find_by_token( $token ) {
		global $wpdb;
		$table = wanaan_so_table();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE token = %s", (string) $token )
		);
	}

	public static function find_by_woo_order_id( $woo_order_id ) {
		global $wpdb;
		$table = wanaan_so_table();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE woo_order_id = %d", absint( $woo_order_id ) )
		);
	}

	public static function find( $id ) {
		global $wpdb;
		$table = wanaan_so_table();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $id ) )
		);
	}

	/**
	 * @param array $fields Column => value.
	 */
	public static function update( $id, array $fields ) {
		global $wpdb;
		$fields['updated_at'] = current_time( 'mysql' );
		$wpdb->update( wanaan_so_table(), $fields, array( 'id' => absint( $id ) ) );
	}

	/**
	 * Record the customer's consent once, with a UTC timestamp, IP and user
	 * agent — the audit trail that they accepted the terms before paying.
	 */
	public static function record_consent( $id, $ip, $ua ) {
		self::update(
			$id,
			array(
				'consent_at' => gmdate( 'Y-m-d H:i:s' ),
				'consent_ip' => substr( (string) $ip, 0, 64 ),
				'consent_ua' => substr( (string) $ua, 0, 500 ),
			)
		);
	}

	/**
	 * The most recent rows for the admin list.
	 *
	 * @return array
	 */
	public static function recent( $limit = 100 ) {
		global $wpdb;
		$table = wanaan_so_table();
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", absint( $limit ) )
		);
	}
}
