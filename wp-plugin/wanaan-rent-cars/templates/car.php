<?php
/**
 * /rent/{slug}/ — one car: pictures, prices with VAT, details, FAQ, and the
 * live price/availability check. Texts are printed as plain text (escaped).
 */

defined( 'ABSPATH' ) || exit;

$wrc_page = WRC_Router::current();
$lang     = $wrc_page['lang'];
$car      = $wrc_page['car'];
$places   = (array) ( $wrc_page['catalogue']['delivery_places'] ?? array() );
$t        = static function ( $key ) use ( $lang ) { return WRC_Strings::get( $key, $lang ); };

$name     = WRC_View::name( $car, $lang );
$gallery  = WRC_View::gallery( $car );
$rows     = WRC_View::price_rows( $car, $lang );
$summary  = WRC_View::text( $car['geo']['summary'] ?? null, $lang );
$long     = WRC_View::text( $car['seo']['long_description'] ?? null, $lang );
$faq      = WRC_View::faq( $car, $lang );
$areas    = WRC_View::areas( $car );
$extras   = isset( $car['extras'] ) && is_array( $car['extras'] ) ? $car['extras'] : array();
$prices   = isset( $car['prices'] ) && is_array( $car['prices'] ) ? $car['prices'] : array();
$km       = isset( $car['km'] ) && is_array( $car['km'] ) ? $car['km'] : array();
$rules    = isset( $car['rules'] ) && is_array( $car['rules'] ) ? $car['rules'] : array();
$updated  = WRC_View::date_label( $car['updated_at'] ?? '' );
$wa_link  = WRC_View::whatsapp_link( WRC_Settings::whatsapp(), WRC_View::whatsapp_message( $name, $lang ) );
$label    = (string) WRC_Settings::get( 'ar' === $lang ? 'booking_label_ar' : 'booking_label_en' );
$label    = '' !== $label ? $label : $t( 'request_booking' );

get_header();
?>
<main id="wrc-main" class="wrc wrc-car" dir="<?php echo 'ar' === $lang ? 'rtl' : 'ltr'; ?>" lang="<?php echo esc_attr( $lang ); ?>">
	<nav class="wrc-crumbs" aria-label="breadcrumb">
		<a href="<?php echo esc_url( home_url( 'ar' === $lang ? '/ar/' : '/' ) ); ?>"><?php echo esc_html( $t( 'home' ) ); ?></a> ›
		<a href="<?php echo esc_url( WRC_Router::url( $lang ) ); ?>"><?php echo esc_html( $t( 'list_title' ) ); ?></a> ›
		<span aria-current="page"><?php echo esc_html( $name ); ?></span>
	</nav>

	<div class="wrc-car-top">
		<section class="wrc-gallery" aria-label="<?php echo esc_attr( $name ); ?>">
			<?php foreach ( $gallery as $i => $image ) : ?>
				<?php if ( WRC_View::is_https( $image['large'] ?? '' ) ) : ?>
					<figure class="<?php echo 0 === $i ? 'wrc-main-img' : 'wrc-thumb'; ?>">
						<img src="<?php echo esc_url( 0 === $i ? $image['large'] : ( $image['medium'] ?? $image['large'] ) ); ?>"
							srcset="<?php echo esc_attr( WRC_View::srcset( $image ) ); ?>"
							sizes="<?php echo 0 === $i ? '(max-width: 900px) 100vw, 60vw' : '150px'; ?>"
							width="<?php echo 0 === $i ? '1600' : '600'; ?>" height="<?php echo 0 === $i ? '1200' : '450'; ?>"
							<?php echo 0 === $i ? 'fetchpriority="high"' : 'loading="lazy"'; ?> decoding="async"
							alt="<?php echo esc_attr( WRC_View::alt( $car, $image, $lang ) ); ?>">
					</figure>
				<?php endif; ?>
			<?php endforeach; ?>
		</section>

		<section class="wrc-summary">
			<h1><?php echo esc_html( $name ); ?><?php if ( ! empty( $car['or_similar'] ) ) : ?> <small><?php echo esc_html( $t( 'or_similar' ) ); ?></small><?php endif; ?></h1>
			<?php if ( ! empty( $car['on_request'] ) ) : ?><span class="wrc-badge"><?php echo esc_html( $t( 'on_request' ) ); ?></span><?php endif; ?>
			<p class="wrc-specs"><?php echo esc_html( implode( ' · ', WRC_View::spec_chips( $car, $lang ) ) ); ?></p>
			<?php if ( '' !== $summary ) : ?><p class="wrc-lead"><?php echo esc_html( $summary ); ?></p><?php endif; ?>

			<?php if ( $rows ) : ?>
				<h2><?php echo esc_html( $t( 'prices' ) ); ?> <small class="wrc-muted"><?php echo esc_html( $t( 'incl_vat' ) ); ?></small></h2>
				<table class="wrc-prices">
					<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr><th scope="row"><?php echo esc_html( $row['label'] ); ?></th><td><?php echo esc_html( $row['amount'] ); ?> <span class="wrc-muted"><?php echo esc_html( $row['unit'] ); ?></span></td></tr>
					<?php endforeach; ?>
					<?php if ( isset( $prices['deposit'] ) && is_numeric( $prices['deposit'] ) && (float) $prices['deposit'] > 0 ) : ?>
						<tr><th scope="row"><?php echo esc_html( $t( 'deposit' ) ); ?></th><td><?php echo esc_html( WRC_View::money( $prices['deposit'], $lang ) ); ?></td></tr>
					<?php endif; ?>
					</tbody>
				</table>
				<p class="wrc-muted wrc-deposit-note"><?php echo esc_html( $t( 'deposit_note' ) ); ?></p>
			<?php endif; ?>

			<form class="wrc-quote" data-quote novalidate>
				<h2><?php echo esc_html( $t( 'check_price' ) ); ?></h2>
				<div class="wrc-row">
					<label><?php echo esc_html( $t( 'pickup' ) ); ?><input type="datetime-local" name="pickup" required step="1800"></label>
					<label><?php echo esc_html( $t( 'return' ) ); ?><input type="datetime-local" name="return" required step="1800"></label>
				</div>
				<?php if ( $places ) : ?>
					<div class="wrc-row">
						<?php foreach ( array( 'drop_off_place_id' => 'drop_off', 'collection_place_id' => 'collection' ) as $field => $key ) : ?>
							<label><?php echo esc_html( $t( $key ) ); ?>
								<select name="<?php echo esc_attr( $field ); ?>">
									<option value=""><?php echo esc_html( $t( 'at_branch' ) ); ?></option>
									<?php foreach ( $places as $place ) : ?>
										<option value="<?php echo esc_attr( (string) (int) $place['id'] ); ?>"><?php echo esc_html( WRC_View::text( $place['name'] ?? null, $lang ) . ' (+' . WRC_View::money( $place['fee_incl_vat'] ?? 0, $lang ) . ')' ); ?></option>
									<?php endforeach; ?>
								</select>
							</label>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
				<?php if ( $extras ) : ?>
					<fieldset class="wrc-extras"><legend><?php echo esc_html( $t( 'extras' ) ); ?></legend>
						<?php foreach ( $extras as $extra ) : ?>
							<label><input type="checkbox" name="extra" value="<?php echo esc_attr( (string) (int) ( $extra['id'] ?? 0 ) ); ?>">
								<?php echo esc_html( WRC_View::text( $extra['name'] ?? null, $lang ) ); ?>
								<span class="wrc-muted">+<?php echo esc_html( WRC_View::money( $extra['price_incl_vat'] ?? 0, $lang ) . ' ' . $t( 'day' === ( $extra['per'] ?? '' ) ? 'per_day' : 'per_booking' ) ); ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
				<?php endif; ?>
				<button type="submit" class="wrc-btn"><?php echo esc_html( $t( 'calculate' ) ); ?></button>
				<div class="wrc-result" data-result aria-live="polite"></div>
			</form>

			<div class="wrc-actions">
				<?php if ( '' !== $wa_link ) : ?>
					<a class="wrc-btn wrc-wa" data-whatsapp href="<?php echo esc_url( $wa_link ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $t( 'whatsapp' ) ); ?></a>
				<?php endif; ?>
				<button type="button" class="wrc-btn wrc-ghost" data-open-request><?php echo esc_html( $label ); ?></button>
			</div>

			<form class="wrc-request" data-request hidden novalidate>
				<h2><?php echo esc_html( $t( 'request_title' ) ); ?></h2>
				<p class="wrc-muted"><?php echo esc_html( $t( 'request_intro' ) ); ?> <?php echo esc_html( $t( 'trip_from_check' ) ); ?></p>
				<label><?php echo esc_html( $t( 'name' ) ); ?><input name="name" autocomplete="name" required maxlength="120"><span class="wrc-field-error" data-field-error="name"></span></label>
				<label><?php echo esc_html( $t( 'phone' ) ); ?><input name="phone" type="tel" inputmode="tel" autocomplete="tel" required maxlength="30" dir="ltr" placeholder="3XXXXXXX"><small class="wrc-muted"><?php echo esc_html( $t( 'phone_hint' ) ); ?></small><span class="wrc-field-error" data-field-error="phone"></span></label>
				<label><?php echo esc_html( $t( 'email' ) ); ?><input name="email" type="email" autocomplete="email" maxlength="160" dir="ltr"><span class="wrc-field-error" data-field-error="email"></span></label>
				<label><?php echo esc_html( $t( 'notes' ) ); ?><textarea name="notes" rows="2" maxlength="1000"></textarea><span class="wrc-field-error" data-field-error="notes"></span></label>
				<?php // A field people never see; a bot that fills every field gives itself away. ?>
				<div class="wrc-hp" aria-hidden="true"><label>Leave this empty<input name="<?php echo esc_attr( WRC_Booking::HONEYPOT ); ?>" type="text" tabindex="-1" autocomplete="off" value=""></label></div>
				<div data-turnstile></div>
				<span class="wrc-field-error" data-field-error="dates"></span><span class="wrc-field-error" data-field-error="trip"></span>
				<p class="wrc-muted wrc-small"><?php echo esc_html( $t( 'deposit_note' ) ); ?></p>
				<button type="submit" class="wrc-btn"><?php echo esc_html( $t( 'send' ) ); ?></button>
				<div class="wrc-request-result" data-request-result aria-live="polite"></div>
			</form>
		</section>
	</div>

	<section class="wrc-details">
		<h2><?php echo esc_html( $t( 'details' ) ); ?></h2>
		<ul>
			<li><?php echo esc_html( isset( $km['per_day'] ) && is_numeric( $km['per_day'] ) && (int) $km['per_day'] > 0 ? sprintf( $t( 'km_per_day' ), number_format( (int) $km['per_day'] ) ) : $t( 'km_unlimited' ) ); ?>
				<?php if ( isset( $km['extra_fee'] ) && is_numeric( $km['extra_fee'] ) && (float) $km['extra_fee'] > 0 ) : ?> · <?php echo esc_html( sprintf( $t( 'extra_km' ), WRC_View::money( $km['extra_fee'], $lang ) ) ); ?><?php endif; ?></li>
			<?php $included = WRC_View::text( $car['insurance']['included'] ?? null, $lang ); ?>
			<?php if ( '' !== $included ) : ?>
				<li><?php echo esc_html( $t( 'insurance' ) . ': ' . $included ); ?>
					<?php if ( isset( $car['insurance']['excess'] ) && is_numeric( $car['insurance']['excess'] ) && (float) $car['insurance']['excess'] > 0 ) : ?> · <?php echo esc_html( sprintf( $t( 'excess' ), WRC_View::money( $car['insurance']['excess'], $lang ) ) ); ?><?php endif; ?></li>
			<?php endif; ?>
			<li><?php echo esc_html( ! empty( $rules['saudi_allowed'] ) ? $t( 'saudi_yes' ) : $t( 'saudi_no' ) ); ?></li>
			<?php if ( isset( $rules['min_driver_age'] ) && is_numeric( $rules['min_driver_age'] ) && (int) $rules['min_driver_age'] > 0 ) : ?>
				<li><?php echo esc_html( sprintf( $t( 'min_age' ), (int) $rules['min_driver_age'] ) ); ?></li>
			<?php endif; ?>
		</ul>
		<?php if ( '' !== $long ) : ?>
			<div class="wrc-long"><?php echo wpautop( esc_html( $long ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped, then paragraphs. ?></div>
		<?php endif; ?>
	</section>

	<?php if ( $faq ) : ?>
		<section class="wrc-faq">
			<h2><?php echo esc_html( $t( 'faq' ) ); ?></h2>
			<?php foreach ( $faq as $row ) : ?>
				<details><summary><?php echo esc_html( $row['q'] ); ?></summary><p><?php echo esc_html( $row['a'] ); ?></p></details>
			<?php endforeach; ?>
		</section>
	<?php endif; ?>

	<?php if ( $areas ) : ?>
		<section class="wrc-areas">
			<h2><?php echo esc_html( $t( 'areas' ) ); ?></h2>
			<p><?php echo esc_html( implode( ' · ', $areas ) ); ?></p>
		</section>
	<?php endif; ?>

	<?php if ( '' !== $updated ) : ?>
		<p class="wrc-muted wrc-updated"><?php echo esc_html( sprintf( $t( 'updated' ), $updated ) ); ?></p>
	<?php endif; ?>
</main>
<?php
get_footer();
