<?php
/**
 * The plugin's settings, kept in wp_options.
 *
 * The shared secret is the ERP's "Website car catalogue" secret (its own,
 * not WANAAN_PORTAL_SECRET). It is kept in its own non-autoloaded option, or
 * — better — in wp-config.php as WANAAN_RENT_CARS_SECRET, which wins. It is
 * never printed back to any page or script.
 */

defined( 'ABSPATH' ) || exit;

final class WRC_Settings {

	const OPTION        = 'wrc_settings';
	const SECRET_OPTION = 'wrc_secret';
	const CONSTANT      = 'WANAAN_RENT_CARS_SECRET';

	/** The one proxy header an admin may choose to trust for the visitor's address (none by default). */
	const PROXY_HEADERS = array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' );

	/** Test pages live here until the switch-over. */
	const TEST_PREFIX = 'rent-new';
	const LIVE_PREFIX = 'rent';

	/**
	 * Google Ads conversion action "Rental booking request" of the site's own
	 * Ads account. Not a secret: the same id is in every page's tag. Used until
	 * Settings → Rent cars saves another one (or an empty box, which switches
	 * the signal off).
	 */
	const DEFAULT_ADS_SEND_TO = 'AW-431214584/yI__CO_Yu9YdEPifz80B';

	/** @return array{erp_url:string, workspace:int, takeover:bool, whatsapp:string, booking_label_en:string, booking_label_ar:string, business_name:string, languages:string, proxy_header:string, turnstile_site:string, ads_send_to:string} */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$all   = array_merge(
			array(
				'erp_url'          => 'https://erp.wanaan-bh.com',
				'workspace'        => 7,
				'takeover'         => false,
				'whatsapp'         => '',
				'booking_label_en' => '',
				'booking_label_ar' => '',
				'business_name'    => 'Wanaan',
				'languages'        => 'both',
				'proxy_header'     => '',
				'turnstile_site'   => '',
				'ads_send_to'      => self::DEFAULT_ADS_SEND_TO,
			),
			is_array( $saved ) ? $saved : array()
		);
		$all['workspace'] = (int) $all['workspace'];
		$all['takeover']  = (bool) $all['takeover'];

		return $all;
	}

	public static function get( $key ) {
		$all = self::all();

		return $all[ $key ] ?? null;
	}

	public static function secret() {
		if ( defined( self::CONSTANT ) && '' !== (string) constant( self::CONSTANT ) ) {
			return (string) constant( self::CONSTANT );
		}

		return (string) get_option( self::SECRET_OPTION, '' );
	}

	const TURNSTILE_SECRET_OPTION = 'wrc_turnstile_secret';
	const TURNSTILE_CONSTANT      = 'WANAAN_TURNSTILE_SECRET';

	/** Cloudflare Turnstile is on only when both the site key and the secret are set. */
	public static function turnstile_secret() {
		if ( defined( self::TURNSTILE_CONSTANT ) && '' !== (string) constant( self::TURNSTILE_CONSTANT ) ) {
			return (string) constant( self::TURNSTILE_CONSTANT );
		}

		return (string) get_option( self::TURNSTILE_SECRET_OPTION, '' );
	}

	public static function turnstile_site_key() {
		$key = (string) self::get( 'turnstile_site' );

		return '' !== $key && '' !== self::turnstile_secret() ? $key : '';
	}

	/** Where a received booking request is reported to Google Ads; '' = not reported. */
	public static function ads_send_to() {
		return WRC_View::ads_send_to( self::get( 'ads_send_to' ) );
	}

	public static function secret_from_constant() {
		return defined( self::CONSTANT ) && '' !== (string) constant( self::CONSTANT );
	}

	/** "rent" once we have taken over the old pages, "rent-new" before. */
	public static function prefix() {
		return self::get( 'takeover' ) ? self::LIVE_PREFIX : self::TEST_PREFIX;
	}

	/** Arabic pages are served only when the site has them (Polylang) or the setting says so. */
	public static function serves_arabic() {
		$mode = (string) self::get( 'languages' );

		return 'en' !== $mode;
	}

	/** The WhatsApp number: this plugin's, else the site-wide WhatsApp Number plugin's. */
	public static function whatsapp() {
		$typed = WRC_View::whatsapp_digits( self::get( 'whatsapp' ) );
		if ( '' !== $typed ) {
			return $typed;
		}
		if ( class_exists( 'WWN_Number' ) && method_exists( 'WWN_Number', 'current' ) ) {
			return WRC_View::whatsapp_digits( WWN_Number::current() );
		}

		return '';
	}
}
