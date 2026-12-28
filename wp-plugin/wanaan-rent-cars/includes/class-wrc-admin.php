<?php
/**
 * Settings → Rent cars (administrators only).
 *
 * The secret box is write-only: it is never filled back in, and leaving it
 * empty keeps the saved one. When WANAAN_RENT_CARS_SECRET is defined in
 * wp-config.php the box is hidden and the constant is used.
 */

defined( 'ABSPATH' ) || exit;

final class WRC_Admin {

	const PAGE = 'wanaan-rent-cars';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_wrc_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_wrc_test', array( __CLASS__, 'test' ) );
		add_action( 'admin_post_wrc_clear', array( __CLASS__, 'clear' ) );
	}

	public static function menu() {
		add_options_page( 'Rent cars', 'Rent cars', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s       = WRC_Settings::all();
		$notice  = isset( $_GET['wrc_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['wrc_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$ok      = isset( $_GET['wrc_ok'] ) && '1' === $_GET['wrc_ok']; // phpcs:ignore WordPress.Security.NonceVerification
		$error   = (string) get_option( WRC_Client::LAST_ERROR, '' );
		$last    = get_option( WRC_Client::LAST_GOOD, array() );
		$cars    = is_array( $last ) && isset( $last['data']['cars'] ) ? count( (array) $last['data']['cars'] ) : 0;
		$fetched = is_array( $last ) && ! empty( $last['at'] ) ? wp_date( 'j M Y H:i', (int) $last['at'] ) : '—';
		?>
		<div class="wrap">
			<h1>Rent cars</h1>
			<p>The cars, prices, pictures and texts come from the Wanaan ERP (Rent Car Fares). Nothing is edited here.</p>
			<?php if ( '' !== $notice ) : ?>
				<div class="notice <?php echo $ok ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>
			<?php if ( '' !== $error ) : ?>
				<div class="notice notice-warning"><p><strong>Last problem:</strong> <?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'wrc_save' ); ?>
				<input type="hidden" name="action" value="wrc_save">
				<table class="form-table" role="presentation">
					<tr><th scope="row"><label for="wrc-erp">ERP address</label></th>
						<td><input id="wrc-erp" class="regular-text" type="url" name="erp_url" value="<?php echo esc_attr( $s['erp_url'] ); ?>" required pattern="https://.*"></td></tr>
					<tr><th scope="row"><label for="wrc-ws">Database number</label></th>
						<td><input id="wrc-ws" type="number" min="1" name="workspace" value="<?php echo esc_attr( (string) $s['workspace'] ); ?>" required>
						<p class="description">Shown on the ERP's Rent Car Fares → Website settings page.</p></td></tr>
					<tr><th scope="row"><label for="wrc-secret">Shared secret</label></th>
						<td>
						<?php if ( WRC_Settings::secret_from_constant() ) : ?>
							<p>Set in wp-config.php (<code><?php echo esc_html( WRC_Settings::CONSTANT ); ?></code>).</p>
						<?php else : ?>
							<input id="wrc-secret" class="regular-text" type="password" name="secret" value="" autocomplete="new-password" placeholder="<?php echo '' !== WRC_Settings::secret() ? esc_attr( 'Saved — leave empty to keep it' ) : esc_attr( 'Paste the secret from the ERP' ); ?>">
							<p class="description">The ERP's Website settings secret (not the portal secret). It is never shown again.</p>
						<?php endif; ?>
						</td></tr>
					<tr><th scope="row"><label for="wrc-wa">WhatsApp number</label></th>
						<td><input id="wrc-wa" type="text" name="whatsapp" value="<?php echo esc_attr( $s['whatsapp'] ); ?>" placeholder="973XXXXXXXX">
						<p class="description">Empty: the site's WhatsApp Number plugin is used.</p></td></tr>
					<tr><th scope="row"><label for="wrc-biz">Business name</label></th>
						<td><input id="wrc-biz" type="text" name="business_name" value="<?php echo esc_attr( $s['business_name'] ); ?>"></td></tr>
					<tr><th scope="row">Booking button</th>
						<td><input type="text" name="booking_label_en" value="<?php echo esc_attr( $s['booking_label_en'] ); ?>" placeholder="Request booking">
						<input type="text" name="booking_label_ar" value="<?php echo esc_attr( $s['booking_label_ar'] ); ?>" placeholder="اطلب الحجز" dir="rtl"></td></tr>
					<tr><th scope="row"><label for="wrc-lang">Languages</label></th>
						<td><select id="wrc-lang" name="languages">
							<option value="both" <?php selected( $s['languages'], 'both' ); ?>>English and Arabic (/ar/…)</option>
							<option value="en" <?php selected( $s['languages'], 'en' ); ?>>English only</option>
						</select></td></tr>
					<tr><th scope="row"><label for="wrc-ts-site">Cloudflare Turnstile (optional)</label></th>
						<td><input id="wrc-ts-site" class="regular-text" type="text" name="turnstile_site" value="<?php echo esc_attr( $s['turnstile_site'] ); ?>" placeholder="Site key" autocomplete="off">
						<?php if ( defined( WRC_Settings::TURNSTILE_CONSTANT ) ) : ?>
							<p>Secret key set in wp-config.php (<code><?php echo esc_html( WRC_Settings::TURNSTILE_CONSTANT ); ?></code>).</p>
						<?php else : ?>
							<br><input class="regular-text" type="password" name="turnstile_secret" value="" autocomplete="new-password" placeholder="<?php echo '' !== WRC_Settings::turnstile_secret() ? esc_attr( 'Secret saved — leave empty to keep it' ) : esc_attr( 'Secret key' ); ?>">
						<?php endif; ?>
						<p class="description">With both keys, every booking request must pass Turnstile (checked on this server). Without them, the honeypot and the minimum fill time still apply. Leave the site key empty to switch it off.</p></td></tr>
					<tr><th scope="row"><label for="wrc-ads">Google Ads: booking request</label></th>
						<td><input id="wrc-ads" class="regular-text" type="text" name="ads_send_to" value="<?php echo esc_attr( WRC_Settings::ads_send_to() ); ?>" placeholder="AW-123456789/AbCdEfGhIjKl" autocomplete="off">
						<p class="description">When a visitor's booking request is received, the page tells Google Ads once (conversion action "Rental booking request"). No name, phone or email is sent. Empty: nothing is sent.</p></td></tr>
					<tr><th scope="row"><label for="wrc-proxy">Visitor address</label></th>
						<td><select id="wrc-proxy" name="proxy_header">
							<option value="" <?php selected( $s['proxy_header'], '' ); ?>>The connection's own address (REMOTE_ADDR)</option>
							<?php foreach ( WRC_Settings::PROXY_HEADERS as $header ) : ?>
								<option value="<?php echo esc_attr( $header ); ?>" <?php selected( $s['proxy_header'], $header ); ?>><?php echo esc_html( $header ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">Used only to limit price checks per visitor. Choose a header ONLY if the site sits behind that one proxy (e.g. Cloudflare); otherwise a visitor could fake it.</p></td></tr>
					<tr><th scope="row">Take over /rent/ URLs</th>
						<td><label><input type="checkbox" name="takeover" value="1" <?php checked( $s['takeover'] ); ?>>
						Serve the cars at /rent/ (and /ar/rent/), redirect the old car pages, and add them to the sitemap.</label>
						<p class="description"><strong>Only on switch-over day</strong>, after the old Booking &amp; Rental Manager plugin is switched off. Until then the pages are at
						<a href="<?php echo esc_url( home_url( '/' . WRC_Settings::TEST_PREFIX . '/' ) ); ?>" target="_blank" rel="noopener">/<?php echo esc_html( WRC_Settings::TEST_PREFIX ); ?>/</a>, hidden from Google.</p></td></tr>
				</table>
				<?php submit_button( 'Save' ); ?>
			</form>

			<h2>Connection</h2>
			<p>Cars last fetched: <?php echo esc_html( (string) $cars ); ?> · <?php echo esc_html( $fetched ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-inline-end:8px">
				<?php wp_nonce_field( 'wrc_test' ); ?>
				<input type="hidden" name="action" value="wrc_test">
				<?php submit_button( 'Test connection', 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
				<?php wp_nonce_field( 'wrc_clear' ); ?>
				<input type="hidden" name="action" value="wrc_clear">
				<?php submit_button( 'Fetch the cars again now', 'secondary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	public static function save() {
		self::guard( 'wrc_save' );
		$old = WRC_Settings::all();
		$url = isset( $_POST['erp_url'] ) ? esc_url_raw( wp_unslash( $_POST['erp_url'] ), array( 'https' ) ) : '';
		$new = array(
			'erp_url'          => '' !== $url ? untrailingslashit( $url ) : $old['erp_url'],
			'workspace'        => isset( $_POST['workspace'] ) ? max( 1, absint( $_POST['workspace'] ) ) : $old['workspace'],
			'whatsapp'         => isset( $_POST['whatsapp'] ) ? preg_replace( '/\D+/', '', sanitize_text_field( wp_unslash( $_POST['whatsapp'] ) ) ) : '',
			'business_name'    => isset( $_POST['business_name'] ) ? sanitize_text_field( wp_unslash( $_POST['business_name'] ) ) : $old['business_name'],
			'booking_label_en' => isset( $_POST['booking_label_en'] ) ? sanitize_text_field( wp_unslash( $_POST['booking_label_en'] ) ) : '',
			'booking_label_ar' => isset( $_POST['booking_label_ar'] ) ? sanitize_text_field( wp_unslash( $_POST['booking_label_ar'] ) ) : '',
			'languages'        => isset( $_POST['languages'] ) && 'en' === $_POST['languages'] ? 'en' : 'both',
			'takeover'         => ! empty( $_POST['takeover'] ),
			'proxy_header'     => isset( $_POST['proxy_header'] ) && in_array( $_POST['proxy_header'], WRC_Settings::PROXY_HEADERS, true ) ? (string) $_POST['proxy_header'] : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- checked against a fixed list.
			'turnstile_site'   => isset( $_POST['turnstile_site'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_POST['turnstile_site'] ) ) ) : '',
			// A box that is not in the form keeps what was saved; an empty or malformed one switches the signal off.
			'ads_send_to'      => isset( $_POST['ads_send_to'] ) ? WRC_View::ads_send_to( sanitize_text_field( wp_unslash( $_POST['ads_send_to'] ) ) ) : $old['ads_send_to'],
		);
		$ts_secret = isset( $_POST['turnstile_secret'] ) ? trim( (string) wp_unslash( $_POST['turnstile_secret'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- a secret, stored as typed.
		if ( '' !== $ts_secret && ! defined( WRC_Settings::TURNSTILE_CONSTANT ) ) {
			update_option( WRC_Settings::TURNSTILE_SECRET_OPTION, $ts_secret, false );
		}
		update_option( WRC_Settings::OPTION, $new, true );

		$secret = isset( $_POST['secret'] ) ? trim( (string) wp_unslash( $_POST['secret'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- a secret, stored as typed.
		if ( '' !== $secret && ! WRC_Settings::secret_from_constant() ) {
			update_option( WRC_Settings::SECRET_OPTION, $secret, false );
		}
		WRC_Client::forget();
		self::back( 'Saved.', true );
	}

	public static function test() {
		self::guard( 'wrc_test' );
		$result = WRC_Client::test();
		self::back( $result['message'], $result['ok'] );
	}

	public static function clear() {
		self::guard( 'wrc_clear' );
		WRC_Client::forget();
		WRC_Client::catalogue();
		self::back( 'Fetched again.', true );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.', 403 );
		}
		check_admin_referer( $action );
	}

	private static function back( $message, $ok ) {
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'wrc_notice' => rawurlencode( $message ), 'wrc_ok' => $ok ? '1' : '0' ), admin_url( 'options-general.php' ) ) );
		exit;
	}
}
