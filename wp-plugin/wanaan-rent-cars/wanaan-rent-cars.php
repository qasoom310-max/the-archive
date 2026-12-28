<?php
/**
 * Plugin Name:       Wanaan Rent Cars
 * Plugin URI:        https://www.wanaan-bh.com
 * Description:       The rental car list and car pages, run entirely from the Wanaan ERP (Rent Car Fares): cars, pictures, prices with VAT, extras, delivery places, SEO and FAQ. Live price and availability per car; booking on WhatsApp (online requests come with the ERP's booking step). Replaces the Booking & Rental Manager car pages on switch-over day.
 * Version:           1.1.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Wanaan
 * License:           GPL-2.0-or-later
 * Text Domain:       wanaan-rent-cars
 *
 * Contract with the ERP (see the ERP's CLAUDE.md, "Rent Car Fares — website API"):
 *   GET  {ERP}/api/v1/workspaces/{ws}/rent-cars            (ETag / 304)
 *   POST {ERP}/api/v1/workspaces/{ws}/rent-cars/{slug}/quote
 *   signed: X-Wanaan-Timestamp + X-Wanaan-Signature =
 *   hash_hmac('sha256', "<METHOD>\n<path?query>\n<timestamp>.<body>", catalogue secret)
 *   The ERP pings POST /wp-json/wanaan/v1/rent-cars/refresh, signed the same way.
 */

defined( 'ABSPATH' ) || exit;

define( 'WRC_VERSION', '1.1.2' );
define( 'WRC_FILE', __FILE__ );
define( 'WRC_DIR', plugin_dir_path( __FILE__ ) );
define( 'WRC_URL', plugin_dir_url( __FILE__ ) );

require_once WRC_DIR . 'includes/class-wrc-signature.php';
require_once WRC_DIR . 'includes/class-wrc-strings.php';
require_once WRC_DIR . 'includes/class-wrc-view.php';
require_once WRC_DIR . 'includes/class-wrc-booking.php';
require_once WRC_DIR . 'includes/class-wrc-form-tokens.php';
require_once WRC_DIR . 'includes/class-wrc-settings.php';
require_once WRC_DIR . 'includes/class-wrc-client.php';
require_once WRC_DIR . 'includes/class-wrc-seo.php';
require_once WRC_DIR . 'includes/class-wrc-router.php';
require_once WRC_DIR . 'includes/class-wrc-rest.php';
require_once WRC_DIR . 'includes/class-wrc-admin.php';

add_action( 'plugins_loaded', 'wrc_boot' );

function wrc_boot() {
	WRC_Router::init();
	WRC_Seo::init();
	WRC_Rest::init();
	add_action( 'wp_enqueue_scripts', 'wrc_assets' );

	if ( is_admin() ) {
		WRC_Admin::init();
	}
}

/** The stylesheet and script, on our pages only. */
function wrc_assets() {
	$page = WRC_Router::current();
	if ( null === $page ) {
		return;
	}
	wp_enqueue_style( 'wanaan-rent-cars', WRC_URL . 'assets/wrc.css', array(), WRC_VERSION );
	wp_enqueue_script( 'wanaan-rent-cars', WRC_URL . 'assets/wrc.js', array(), WRC_VERSION, true );
	$turnstile = WRC_Settings::turnstile_site_key();
	if ( 'car' === $page['view'] && '' !== $turnstile ) {
		// Explicit render: the widget is drawn when the visitor opens the request form.
		wp_enqueue_script( 'cf-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
	}
	wp_localize_script(
		'wanaan-rent-cars',
		'WRC',
		array(
			'view'     => $page['view'],
			'lang'     => $page['lang'],
			'slug'     => 'car' === $page['view'] ? $page['slug'] : '',
			'quoteUrl' => esc_url_raw( rest_url( 'wanaan/v1/rent-cars/quote' ) ),
			'requestUrl' => esc_url_raw( rest_url( 'wanaan/v1/rent-cars/request' ) ),
			'nonceUrl' => esc_url_raw( rest_url( 'wanaan/v1/rent-cars/nonce' ) ),
			'formTokenUrl' => esc_url_raw( rest_url( 'wanaan/v1/rent-cars/form-token' ) ),
			'turnstile' => $turnstile,
			'honeypot' => WRC_Booking::HONEYPOT,
			'turnstileAction' => WRC_Booking::TURNSTILE_ACTION,
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'whatsapp' => WRC_Settings::whatsapp(),
			// Only the car page sends a request, so only it gets the Google Ads address.
			'adsSendTo' => 'car' === $page['view'] ? WRC_Settings::ads_send_to() : '',
			'carName'  => 'car' === $page['view'] && is_array( $page['car'] ) ? WRC_View::name( $page['car'], $page['lang'] ) : '',
			'strings'  => WRC_Strings::all( $page['lang'] ),
		)
	);
}

register_activation_hook( __FILE__, 'wrc_activate' );
register_deactivation_hook( __FILE__, 'wrc_deactivate' );

/** Rules are flushed on the next page load (WRC_Router::rules notices the version). */
function wrc_activate() {
	delete_option( 'wrc_rules_version' );
}

/**
 * Our rules were added on init in this same request, so flush_rewrite_rules()
 * here would save them again. Deleting the stored rules makes WordPress build
 * them afresh on the next page load, without this plugin.
 */
function wrc_deactivate() {
	delete_option( 'wrc_rules_version' );
	delete_option( 'rewrite_rules' );
}
