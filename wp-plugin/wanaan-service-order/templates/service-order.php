<?php
/**
 * The public Service Order page. Standalone (theme-independent) so it renders
 * the same on any WordPress install, mobile-first, matching the ERP PDF layout.
 *
 * @var object|null $wanaan_so_row     Set by WSO_Page::maybe_render().
 * @var string      $wanaan_so_notice  Error slug from the ?error= param.
 */

defined( 'ABSPATH' ) || exit;

$row    = isset( $GLOBALS['wanaan_so_row'] ) ? $GLOBALS['wanaan_so_row'] : null;
$notice = isset( $GLOBALS['wanaan_so_notice'] ) ? $GLOBALS['wanaan_so_notice'] : '';
$is_rental = $row && WSO_Woo::is_rental( $row );

$messages = array(
	'expired'      => __( 'Your session expired. Please review and submit again.', 'wanaan-service-order' ),
	'already_paid' => __( 'This service order has already been paid.', 'wanaan-service-order' ),
	'woo'          => __( 'We could not start the payment. Please try again or contact us.', 'wanaan-service-order' ),
);

/** Small helper: a labelled detail row, only when the value is present. */
$detail = function ( $label, $value ) {
	if ( '' === (string) $value || null === $value ) {
		return;
	}
	echo '<div class="wso-row"><span class="wso-label">' . esc_html( $label ) . '</span><span class="wso-value">' . esc_html( $value ) . '</span></div>';
};
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title><?php esc_html_e( 'Service Order', 'wanaan-service-order' ); ?> &middot; Wanaan</title>
	<style>
		:root { --ink:#1a1a2e; --muted:#6b7280; --line:#e5e7eb; --brand:#0b1f3a; --gold:#b6862c; --ok:#137333; }
		* { box-sizing: border-box; }
		body { margin:0; background:#f3f4f6; color:var(--ink); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; line-height:1.5; }
		.wso-wrap { max-width:640px; margin:0 auto; padding:16px; }
		.wso-card { background:#fff; border:1px solid var(--line); border-radius:14px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,.06); }
		.wso-head { background:var(--brand); color:#fff; padding:22px 24px; }
		.wso-head h1 { margin:0; font-size:20px; letter-spacing:.02em; }
		.wso-head .wso-sub { opacity:.85; font-size:13px; margin-top:2px; }
		.wso-body { padding:20px 24px; }
		.wso-section-title { font-size:12px; text-transform:uppercase; letter-spacing:.08em; color:var(--muted); margin:18px 0 8px; }
		.wso-row { display:flex; justify-content:space-between; gap:16px; padding:8px 0; border-bottom:1px dashed var(--line); }
		.wso-row:last-child { border-bottom:0; }
		.wso-label { color:var(--muted); font-size:14px; flex:0 0 auto; }
		.wso-value { font-weight:600; text-align:right; word-break:break-word; }
		.wso-amount { display:flex; justify-content:space-between; align-items:center; margin-top:16px; padding:16px; background:#faf6ec; border:1px solid #efe3c2; border-radius:12px; }
		.wso-amount .lbl { font-size:14px; color:var(--muted); }
		.wso-amount .val { font-size:24px; font-weight:800; color:var(--gold); }
		.wso-quoted { margin-top:8px; padding:10px 14px; font-size:14px; line-height:1.6; color:var(--muted); background:#fffbeb; border:1px solid #fde68a; border-radius:10px; }
		.wso-pay { width:100%; border:0; border-radius:12px; padding:15px 18px; font-size:16px; font-weight:700; color:#fff; background:var(--brand); cursor:pointer; margin-top:20px; }
		.wso-pay:disabled { opacity:.45; cursor:not-allowed; }
		.wso-note { background:#fef2f2; color:#991b1b; border:1px solid #fecaca; border-radius:10px; padding:10px 14px; font-size:14px; margin-bottom:14px; }
		.wso-paid { text-align:center; padding:26px 0; }
		.wso-paid .tick { font-size:44px; color:var(--ok); }
		.wso-foot { text-align:center; color:var(--muted); font-size:12px; padding:16px 24px 24px; line-height:1.7; }
		.wso-foot a { color:var(--muted); }
	</style>
</head>
<body>
	<div class="wso-wrap">
	<?php if ( ! $row ) : ?>
		<div class="wso-card">
			<div class="wso-head"><h1>Wanaan</h1><div class="wso-sub"><?php esc_html_e( 'Service Order', 'wanaan-service-order' ); ?></div></div>
			<div class="wso-body">
				<p><?php esc_html_e( 'This payment link is not valid or has expired.', 'wanaan-service-order' ); ?></p>
			</div>
		</div>
	<?php else : ?>
		<div class="wso-card">
			<div class="wso-head">
				<h1>Wanaan</h1>
				<div class="wso-sub"><?php $is_rental ? esc_html_e( 'Car Rental', 'wanaan-service-order' ) : esc_html_e( 'Service Order', 'wanaan-service-order' ); ?></div>
			</div>
			<div class="wso-body">

				<?php if ( $notice && isset( $messages[ $notice ] ) ) : ?>
					<div class="wso-note"><?php echo esc_html( $messages[ $notice ] ); ?></div>
				<?php endif; ?>

				<div class="wso-row">
					<span class="wso-label"><?php $is_rental ? esc_html_e( 'Agreement No', 'wanaan-service-order' ) : esc_html_e( 'Confirmation No', 'wanaan-service-order' ); ?></span>
					<span class="wso-value"><?php echo esc_html( $row->confirmation_no ); ?></span>
				</div>
				<?php
				$detail( __( 'Booking No', 'wanaan-service-order' ), $row->booking_no );
				$detail( __( 'Date', 'wanaan-service-order' ), $row->so_date );
				?>

				<div class="wso-section-title"><?php esc_html_e( 'Customer', 'wanaan-service-order' ); ?></div>
				<?php
				$detail( __( 'Customer', 'wanaan-service-order' ), $row->customer_name );
				$detail( __( 'Telephone', 'wanaan-service-order' ), $row->telephone );
				?>

				<?php if ( $is_rental ) : ?>
				<div class="wso-section-title"><?php esc_html_e( 'Car hire', 'wanaan-service-order' ); ?></div>
				<?php
				$detail( __( 'Pick-up date', 'wanaan-service-order' ), $row->service_date );
				$detail( __( 'Pick-up time', 'wanaan-service-order' ), $row->service_time );
				$detail( __( 'Return date', 'wanaan-service-order' ), $row->dropoff );
				$detail( __( 'Car', 'wanaan-service-order' ), $row->vehicle );
				$detail( __( 'Delivery to', 'wanaan-service-order' ), $row->pickup );
				?>
				<?php elseif ( $trips = WSO_Repository::trips( $row ) ) : ?>
				<?php // One link for a booking of several trips: every trip it pays for. ?>
				<?php foreach ( $trips as $i => $trip ) : ?>
				<div class="wso-section-title">
					<?php
					/* translators: 1: trip position, 2: how many trips. */
					echo esc_html( sprintf( __( 'Trip %1$d of %2$d', 'wanaan-service-order' ), $i + 1, count( $trips ) ) );
					?>
				</div>
				<?php
				$detail( __( 'Confirmation No', 'wanaan-service-order' ), isset( $trip['ref'] ) ? $trip['ref'] : '' );
				$detail( __( 'Service Date', 'wanaan-service-order' ), isset( $trip['date'] ) ? $trip['date'] : '' );
				$detail( __( 'Service Time', 'wanaan-service-order' ), isset( $trip['time'] ) ? $trip['time'] : '' );
				$detail( __( 'Pick up', 'wanaan-service-order' ), isset( $trip['pickup'] ) ? $trip['pickup'] : '' );
				$detail( __( 'Drop off', 'wanaan-service-order' ), isset( $trip['dropoff'] ) ? $trip['dropoff'] : '' );
				$detail( __( 'Vehicle', 'wanaan-service-order' ), isset( $trip['vehicle'] ) ? $trip['vehicle'] : '' );
				?>
				<?php endforeach; ?>
				<div class="wso-section-title"><?php esc_html_e( 'Passenger', 'wanaan-service-order' ); ?></div>
				<?php
				$detail( __( 'Flight Number', 'wanaan-service-order' ), $row->flight_number );
				$detail( __( 'PAX Name', 'wanaan-service-order' ), $row->pax_name );
				$detail( __( 'PAX Contact', 'wanaan-service-order' ), $row->pax_contact );
				$detail( __( 'Remark', 'wanaan-service-order' ), $row->remark );
				?>
				<?php else : ?>
				<div class="wso-section-title"><?php esc_html_e( 'Trip', 'wanaan-service-order' ); ?></div>
				<?php
				$detail( __( 'Service Date', 'wanaan-service-order' ), $row->service_date );
				$detail( __( 'Service Time', 'wanaan-service-order' ), $row->service_time );
				$detail( __( 'Vehicle', 'wanaan-service-order' ), $row->vehicle );
				$detail( __( 'Flight Number', 'wanaan-service-order' ), $row->flight_number );
				$detail( __( 'PAX Name', 'wanaan-service-order' ), $row->pax_name );
				$detail( __( 'PAX Contact', 'wanaan-service-order' ), $row->pax_contact );
				$detail( __( 'Pick up', 'wanaan-service-order' ), $row->pickup );
				$detail( __( 'Drop off', 'wanaan-service-order' ), $row->dropoff );
				$detail( __( 'Remark', 'wanaan-service-order' ), $row->remark );
				?>
				<?php endif; ?>

				<div class="wso-amount">
					<span class="lbl"><?php esc_html_e( 'Amount due', 'wanaan-service-order' ); ?></span>
					<span class="val"><?php echo esc_html( number_format( (float) $row->amount, 2 ) . ' ' . $row->currency ); ?></span>
				</div>
				<?php $wso_quoted = WSO_Repository::quoted( $row ); ?>
				<?php if ( '' !== $wso_quoted ) : ?>
					<div class="wso-quoted" dir="ltr">
						<?php
						/* translators: 1: amount with its currency, e.g. 1,197.00 SAR; 2: the charge currency, e.g. BHD */
						echo esc_html( sprintf( __( 'About %1$s. Your card is charged in %2$s; your bank converts it.', 'wanaan-service-order' ), $wso_quoted, $row->currency ) );
						?>
						<br><span lang="ar" dir="rtl"><?php echo esc_html( 'حوالي ' . $wso_quoted . '. يتم الدفع بالدينار البحريني ويقوم بنكك بالتحويل.' ); ?></span>
					</div>
				<?php endif; ?>

				<?php if ( 'paid' === $row->status ) : ?>
					<div class="wso-paid">
						<div class="tick">&#10003;</div>
						<p><strong><?php esc_html_e( 'This service order has been paid.', 'wanaan-service-order' ); ?></strong></p>
					</div>
				<?php else : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wso-pay-form">
						<input type="hidden" name="action" value="<?php echo esc_attr( WSO_Page::PAY_ACTION ); ?>">
						<input type="hidden" name="token" value="<?php echo esc_attr( $row->token ); ?>">
						<?php wp_nonce_field( WSO_Page::NONCE_ACTION, '_wanaan_nonce' ); ?>

						<button type="submit" class="wso-pay" id="wso-pay-btn">
							<?php esc_html_e( 'Pay now', 'wanaan-service-order' ); ?>
						</button>
					</form>
				<?php endif; ?>

			</div>
			<div class="wso-foot">
				Shop 4, Building 18, Road 4101, Block 341, Juffair, Bahrain<br>
				Tel +973 17474949 &middot; <a href="https://www.wanaan-bh.com" target="_blank" rel="noopener">www.wanaan-bh.com</a>
			</div>
		</div>
	<?php endif; ?>
	</div>
</body>
</html>
<?php
// This page is a full document; nothing else should render after it.
