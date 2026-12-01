<?php
/**
 * Plugin Name: Wanaan — Abdullah chat
 * Description: Abdullah, Wanaan's sales assistant, in a chat bubble on the website. Every message is signed and passed to the Wanaan ERP, which answers, prices from the fares page and registers bookings for the team to approve.
 * Version: 1.0.1
 * Author: Wanaan
 * Requires PHP: 7.4
 * Text Domain: wanaan-abdullah-chat
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WAC_VERSION', '1.0.1' );
define( 'WAC_URL', plugin_dir_url( __FILE__ ) );
define( 'WAC_OPT', 'wac_settings' );

/**
 * The settings, with Wanaan's defaults. The secret is NOT stored here: it is
 * the same shared portal secret the other Wanaan plugins read from wp-config.
 */
function wac_settings() {
	$saved = get_option( WAC_OPT, array() );
	return wp_parse_args(
		is_array( $saved ) ? $saved : array(),
		array(
			'enabled'   => '1',
			'erp_url'   => 'https://erp.wanaan-bh.com',
			'workspace' => '7',
			'whatsapp'  => '97339991869',
		)
	);
}

function wac_secret() {
	foreach ( array( 'WANAAN_PORTAL_SECRET', 'WANAAN_ERP_KEY', 'WANAAN_SHARED_SECRET', 'WANAAN_PORTAL_SHARED_SECRET' ) as $name ) {
		if ( defined( $name ) && '' !== (string) constant( $name ) ) {
			return (string) constant( $name );
		}
	}
	return (string) apply_filters( 'wnf_portal_secret', '' );
}

/** The visitor, hashed here so their address never leaves this site. */
function wac_visitor() {
	$ip = '';
	foreach ( array( 'HTTP_CF_CONNECTING_IP', 'REMOTE_ADDR' ) as $key ) {
		if ( ! empty( $_SERVER[ $key ] ) ) {
			$ip = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
			break;
		}
	}
	return hash( 'sha256', $ip . wp_salt( 'auth' ) );
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'wanaan/v1',
			'/abdullah',
			array(
				'methods'             => 'POST',
				'callback'            => 'wac_relay',
				'permission_callback' => '__return_true',
			)
		);
	}
);

/**
 * Pass one chat turn to the ERP, signed. The ERP does all the thinking.
 */
function wac_relay( WP_REST_Request $request ) {
	$s      = wac_settings();
	$secret = wac_secret();
	if ( '1' !== (string) $s['enabled'] || '' === $secret ) {
		return new WP_REST_Response( array( 'status' => 'off', 'messages' => array() ), 200 );
	}

	// Chat answers are personal: never let a page cache or CDN keep them.
	nocache_headers();

	// Only this site's own pages may use the relay. A header can be faked by
	// a script, so this is a fence, not the lock: the ERP's limits are the lock.
	$origin = (string) $request->get_header( 'origin' );
	$referer = (string) $request->get_header( 'referer' );
	$home   = wp_parse_url( home_url(), PHP_URL_HOST );
	$from   = wp_parse_url( '' !== $origin ? $origin : $referer, PHP_URL_HOST );
	if ( ! $home || ! $from || strtolower( (string) $from ) !== strtolower( (string) $home ) ) {
		return new WP_REST_Response( array( 'status' => 'forbidden', 'messages' => array() ), 403 );
	}

	$params  = $request->get_json_params();
	$params  = is_array( $params ) ? $params : array();
	$message = isset( $params['message'] ) && is_string( $params['message'] ) ? mb_substr( trim( $params['message'] ), 0, 1500 ) : '';
	$visitor = wac_visitor();

	// A person types far slower than this; also stops a script at the door.
	if ( '' !== $message ) {
		$key   = 'wac_rate_' . substr( $visitor, 0, 32 );
		$count = (int) get_transient( $key );
		if ( $count >= 20 ) {
			return new WP_REST_Response( array( 'busy' => true, 'status' => 'slow_down', 'messages' => array() ), 429 );
		}
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
	}

	$body = wp_json_encode(
		array(
			'token'   => isset( $params['token'] ) && is_string( $params['token'] ) ? substr( $params['token'], 0, 64 ) : '',
			'message' => $message,
			'after'   => isset( $params['after'] ) ? absint( $params['after'] ) : 0,
			'visitor' => $visitor,
		)
	);

	$path = '/api/v1/workspaces/' . absint( $s['workspace'] ) . '/abdullah/chat';
	$ts   = time();
	$sig  = hash_hmac( 'sha256', "POST\n" . $path . "\n" . $ts . '.' . $body, $secret );

	$response = wp_remote_post(
		untrailingslashit( esc_url_raw( $s['erp_url'] ) ) . $path,
		array(
			'timeout' => 60,
			'headers' => array(
				'Content-Type'       => 'application/json',
				'Accept'             => 'application/json',
				'X-Wanaan-Timestamp' => (string) $ts,
				'X-Wanaan-Signature' => $sig,
			),
			'body'    => $body,
		)
	);

	if ( is_wp_error( $response ) ) {
		return new WP_REST_Response( array( 'status' => 'error', 'messages' => array() ), 502 );
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $data ) || ( $code >= 400 && 429 !== $code ) ) {
		return new WP_REST_Response( array( 'status' => 'error', 'messages' => array() ), 502 );
	}

	$out = new WP_REST_Response( $data, $code );
	$out->header( 'Cache-Control', 'no-store, private' );

	return $out;
}

add_action(
	'wp_enqueue_scripts',
	function () {
		$s = wac_settings();
		if ( '1' !== (string) $s['enabled'] || is_admin() ) {
			return;
		}
		// Not where the customer is paying: the bubble would cover the Pay
		// button on a phone and pull attention away from the payment.
		if ( ( function_exists( 'is_checkout' ) && is_checkout() ) || ( function_exists( 'is_cart' ) && is_cart() ) ) {
			return;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( false !== strpos( $uri, '/service-order/' ) || false !== strpos( $uri, 'order-pay' ) ) {
			return;
		}
		wp_enqueue_style( 'wanaan-abdullah-chat', WAC_URL . 'assets/abdullah-chat.css', array(), WAC_VERSION );
		wp_enqueue_script( 'wanaan-abdullah-chat', WAC_URL . 'assets/abdullah-chat.js', array(), WAC_VERSION, true );
		wp_localize_script(
			'wanaan-abdullah-chat',
			'WanaanAbdullah',
			array(
				'endpoint' => esc_url_raw( rest_url( 'wanaan/v1/abdullah' ) ),
				'whatsapp' => preg_replace( '/\D+/', '', (string) $s['whatsapp'] ),
			)
		);
	}
);

add_action(
	'admin_menu',
	function () {
		add_options_page( 'Abdullah chat', 'Abdullah chat', 'manage_options', 'wanaan-abdullah-chat', 'wac_admin_page' );
	}
);

function wac_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( isset( $_POST['wac_save'] ) && check_admin_referer( 'wac_save' ) ) {
		update_option(
			WAC_OPT,
			array(
				'enabled'   => isset( $_POST['enabled'] ) ? '1' : '0',
				'erp_url'   => esc_url_raw( wp_unslash( $_POST['erp_url'] ?? '' ) ),
				'workspace' => (string) absint( $_POST['workspace'] ?? 7 ),
				'whatsapp'  => preg_replace( '/\D+/', '', sanitize_text_field( wp_unslash( $_POST['whatsapp'] ?? '' ) ) ),
			)
		);
		echo '<div class="updated"><p>Saved.</p></div>';
	}
	$s = wac_settings();
	?>
	<div class="wrap">
		<h1>Abdullah chat</h1>
		<p>Shared secret: <strong><?php echo '' !== wac_secret() ? 'found in wp-config.php' : 'MISSING — define WANAAN_PORTAL_SECRET in wp-config.php'; ?></strong></p>
		<form method="post">
			<?php wp_nonce_field( 'wac_save' ); ?>
			<table class="form-table">
				<tr><th>Show the chat</th><td><label><input type="checkbox" name="enabled" <?php checked( '1', $s['enabled'] ); ?>> On</label></td></tr>
				<tr><th>ERP address</th><td><input type="url" name="erp_url" class="regular-text" value="<?php echo esc_attr( $s['erp_url'] ); ?>"></td></tr>
				<tr><th>Workspace</th><td><input type="number" name="workspace" value="<?php echo esc_attr( $s['workspace'] ); ?>"></td></tr>
				<tr><th>Office WhatsApp</th><td><input type="text" name="whatsapp" value="<?php echo esc_attr( $s['whatsapp'] ); ?>"></td></tr>
			</table>
			<p><button class="button button-primary" name="wac_save" value="1">Save</button></p>
		</form>
	</div>
	<?php
}
