<?php
/**
 * Signs requests to the Wanaan ERP and checks the ERP's refresh ping.
 *
 * The same scheme as the ERP's PortalSignature::signRequest():
 *   hash_hmac('sha256', "<METHOD>\n<PATH[?RAW QUERY]>\n<timestamp>.<raw body>", $secret)
 * PATH is the URL path plus "?" and the raw query string exactly as sent.
 *
 * No WordPress calls in this file, so the tests can run it on its own.
 */

defined( 'ABSPATH' ) || exit;

final class WRC_Signature {

	const TIMESTAMP_HEADER = 'X-Wanaan-Timestamp';
	const SIGNATURE_HEADER = 'X-Wanaan-Signature';
	const MAX_SKEW_SECONDS = 300;

	/** @return string hex HMAC-SHA256 */
	public static function sign( $method, $path_and_query, $body, $timestamp, $secret ) {
		return hash_hmac( 'sha256', strtoupper( (string) $method ) . "\n" . $path_and_query . "\n" . $timestamp . '.' . $body, (string) $secret );
	}

	/** @return array<string,string> the two headers for a request signed now. */
	public static function headers( $method, $path_and_query, $body, $secret, $now = null ) {
		$timestamp = (string) ( null === $now ? time() : (int) $now );

		return array(
			self::TIMESTAMP_HEADER => $timestamp,
			self::SIGNATURE_HEADER => self::sign( $method, $path_and_query, $body, $timestamp, $secret ),
		);
	}

	/**
	 * Checks a request the ERP signed (the refresh ping): timestamp within
	 * five minutes, constant-time compare, never true for an empty secret.
	 */
	public static function verify( $method, $path_and_query, $body, $timestamp, $signature, $secret, $now = null ) {
		$timestamp = (string) $timestamp;
		$signature = (string) $signature;
		if ( '' === (string) $secret || '' === $signature || '' === $timestamp || ! ctype_digit( $timestamp ) ) {
			return false;
		}
		$now = null === $now ? time() : (int) $now;
		if ( abs( $now - (int) $timestamp ) > self::MAX_SKEW_SECONDS ) {
			return false;
		}

		return hash_equals( self::sign( $method, $path_and_query, $body, $timestamp, $secret ), strtolower( $signature ) );
	}
}
