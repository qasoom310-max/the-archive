<?php
/**
 * /rent/ — every car the ERP lists, with client-side filters.
 */

defined( 'ABSPATH' ) || exit;

$wrc_page = WRC_Router::current();
$lang     = $wrc_page['lang'];
$cars     = (array) ( $wrc_page['catalogue']['cars'] ?? array() );
$t        = static function ( $key ) use ( $lang ) { return WRC_Strings::get( $key, $lang ); };

$categories = array();
foreach ( $cars as $car ) {
	if ( isset( $car['category'] ) && isset( WRC_Strings::ALL[ $car['category'] ] ) ) {
		$categories[ $car['category'] ] = $t( $car['category'] );
	}
}

get_header();
?>
<main id="wrc-main" class="wrc wrc-list" dir="<?php echo 'ar' === $lang ? 'rtl' : 'ltr'; ?>" lang="<?php echo esc_attr( $lang ); ?>">
	<header class="wrc-head">
		<h1><?php echo esc_html( $t( 'list_title' ) ); ?></h1>
		<p class="wrc-muted"><?php echo esc_html( $t( 'list_intro' ) ); ?></p>
	</header>

	<?php if ( ! $cars ) : ?>
		<p class="wrc-empty"><?php echo esc_html( $t( 'no_cars' ) ); ?></p>
	<?php else : ?>
		<form class="wrc-filters" aria-label="<?php echo esc_attr( $t( 'all_categories' ) ); ?>" onsubmit="return false">
			<div class="wrc-chips" role="group">
				<button type="button" class="wrc-chip is-on" data-category=""><?php echo esc_html( $t( 'all_categories' ) ); ?></button>
				<?php foreach ( $categories as $key => $label ) : ?>
					<button type="button" class="wrc-chip" data-category="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></button>
				<?php endforeach; ?>
			</div>
			<label><?php echo esc_html( $t( 'min_seats' ) ); ?>
				<select data-filter="seats">
					<option value="0"><?php echo esc_html( $t( 'any' ) ); ?></option>
					<option value="4">4+</option><option value="5">5+</option><option value="7">7+</option><option value="8">8+</option>
				</select>
			</label>
			<label><?php echo esc_html( $t( 'max_price' ) ); ?>
				<input type="number" min="0" step="1" inputmode="numeric" data-filter="price" placeholder="—">
			</label>
		</form>

		<ul class="wrc-grid">
			<?php
			foreach ( $cars as $car ) :
				$name  = WRC_View::name( $car, $lang );
				$image = WRC_View::main_image( $car );
				$price = WRC_View::headline_price( $car, $lang );
				$seats = isset( $car['specs']['seats'] ) && is_numeric( $car['specs']['seats'] ) ? (int) $car['specs']['seats'] : 0;
				$url   = WRC_Router::url( $lang, $car['slug'] );
				?>
				<li class="wrc-card" data-category="<?php echo esc_attr( (string) ( $car['category'] ?? '' ) ); ?>" data-seats="<?php echo esc_attr( (string) $seats ); ?>" data-price="<?php echo esc_attr( (string) WRC_View::sort_price( $car ) ); ?>">
					<a href="<?php echo esc_url( $url ); ?>" class="wrc-card-link">
						<span class="wrc-card-img">
							<?php if ( is_array( $image ) && WRC_View::is_https( $image['medium'] ?? '' ) ) : ?>
								<img src="<?php echo esc_url( $image['medium'] ); ?>" srcset="<?php echo esc_attr( WRC_View::srcset( $image ) ); ?>" sizes="(max-width: 600px) 100vw, 360px" width="600" height="450" loading="lazy" decoding="async" alt="<?php echo esc_attr( WRC_View::alt( $car, $image, $lang ) ); ?>">
							<?php endif; ?>
							<?php if ( ! empty( $car['on_request'] ) ) : ?>
								<span class="wrc-badge"><?php echo esc_html( $t( 'on_request' ) ); ?></span>
							<?php endif; ?>
						</span>
						<span class="wrc-card-body">
							<span class="wrc-card-cat"><?php echo esc_html( isset( WRC_Strings::ALL[ $car['category'] ?? '' ] ) ? $t( $car['category'] ) : '' ); ?></span>
							<h2 class="wrc-card-name"><?php echo esc_html( $name ); ?><?php if ( ! empty( $car['or_similar'] ) ) : ?> <small><?php echo esc_html( $t( 'or_similar' ) ); ?></small><?php endif; ?></h2>
							<span class="wrc-specs"><?php echo esc_html( implode( ' · ', WRC_View::spec_chips( $car, $lang ) ) ); ?></span>
							<?php if ( null !== $price ) : ?>
								<span class="wrc-price"><?php echo esc_html( $price ); ?> <small><?php echo esc_html( $t( 'incl_vat' ) ); ?></small></span>
							<?php endif; ?>
							<span class="wrc-cta"><?php echo esc_html( $t( 'view' ) ); ?></span>
						</span>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>
		<p class="wrc-empty" data-no-match hidden><?php echo esc_html( $t( 'no_match' ) ); ?></p>
	<?php endif; ?>
</main>
<?php
get_footer();
