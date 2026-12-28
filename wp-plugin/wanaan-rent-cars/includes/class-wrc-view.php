<?php
/**
 * Turns the ERP's catalogue into what the pages show: money, texts in the
 * page's language, pictures, the price table, structured data, redirects,
 * and the checked quote question.
 *
 * No WordPress calls in this file (escaping happens in the templates), so the
 * tests run it on its own.
 */

defined( 'ABSPATH' ) || exit;

final class WRC_View {

	const LARGE  = array( 1600, 1200 );
	const MEDIUM = array( 600, 450 );
	const SMALL  = array( 300, 225 );

	const TIMEZONE = 'Asia/Bahrain';

	// ── Shapes: whatever the ERP sends, the pages get exactly these types ──

	const CATEGORIES = array( 'economy', 'sedan', 'suv', 'luxury', 'van' );

	/**
	 * One car with every field coerced to the type the templates expect, or
	 * null when it has no usable slug. Unknown keys are dropped.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function clean_car( $car ) {
		if ( ! is_array( $car ) || ! isset( $car['slug'] ) || ! is_string( $car['slug'] ) || 1 !== preg_match( '/^[a-z0-9-]{1,120}$/', $car['slug'] ) ) {
			return null;
		}
		$specs    = self::arr( $car['specs'] ?? null );
		$prices   = self::arr( $car['prices'] ?? null );
		$km       = self::arr( $car['km'] ?? null );
		$ins      = self::arr( $car['insurance'] ?? null );
		$rules    = self::arr( $car['rules'] ?? null );
		$seo      = self::arr( $car['seo'] ?? null );
		$geo      = self::arr( $car['geo'] ?? null );
		$category = self::str( $car['category'] ?? '' );

		$tiers = array();
		foreach ( self::arr( $prices['tiers'] ?? null ) as $tier ) {
			$tier = self::arr( $tier );
			if ( null !== self::num( $tier['per_day_incl_vat'] ?? null ) ) {
				$tiers[] = array(
					'from_days'        => max( 1, (int) self::num( $tier['from_days'] ?? 1 ) ),
					'per_day'          => (float) self::num( $tier['per_day'] ?? 0 ),
					'per_day_incl_vat' => (float) self::num( $tier['per_day_incl_vat'] ),
				);
			}
		}
		$extras = array();
		foreach ( self::arr( $car['extras'] ?? null ) as $extra ) {
			$extra = self::arr( $extra );
			$id    = (int) self::num( $extra['id'] ?? 0 );
			if ( $id > 0 && null !== self::num( $extra['price_incl_vat'] ?? null ) ) {
				$extras[] = array(
					'id'             => $id,
					'name'           => self::pair( $extra['name'] ?? null ),
					'price'          => (float) self::num( $extra['price'] ?? 0 ),
					'price_incl_vat' => (float) self::num( $extra['price_incl_vat'] ),
					'per'            => 'day' === ( $extra['per'] ?? '' ) ? 'day' : 'booking',
				);
			}
		}
		$images = array();
		foreach ( self::arr( $car['images'] ?? null ) as $image ) {
			$image = self::arr( $image );
			$one   = array( 'main' => ! empty( $image['main'] ) && true === (bool) $image['main'] );
			foreach ( array( 'large', 'medium', 'small' ) as $size ) {
				$url          = self::str( $image[ $size ] ?? '' );
				$one[ $size ] = self::is_https( $url ) ? $url : '';
			}
			$one['alt'] = self::pair( $image['alt'] ?? null );
			if ( '' !== $one['large'] ) {
				$images[] = $one;
			}
		}
		$faq = array();
		foreach ( self::arr( $geo['faq'] ?? null ) as $row ) {
			$row   = self::arr( $row );
			$faq[] = array(
				'q_en' => self::str( $row['q_en'] ?? '' ),
				'a_en' => self::str( $row['a_en'] ?? '' ),
				'q_ar' => self::str( $row['q_ar'] ?? '' ),
				'a_ar' => self::str( $row['a_ar'] ?? '' ),
			);
		}

		return array(
			'slug'             => $car['slug'],
			'replaces_old_url' => self::str( $car['replaces_old_url'] ?? '' ),
			'name'             => self::pair( $car['name'] ?? null ),
			'category'         => in_array( $category, self::CATEGORIES, true ) ? $category : '',
			'year'             => self::int_or_null( $car['year'] ?? null ),
			'or_similar'       => true === ( $car['or_similar'] ?? false ),
			'on_request'       => true === ( $car['on_request'] ?? false ),
			'specs'            => array(
				'seats'        => self::int_or_null( $specs['seats'] ?? null ),
				'doors'        => self::int_or_null( $specs['doors'] ?? null ),
				'bags'         => self::int_or_null( $specs['bags'] ?? null ),
				'transmission' => self::str( $specs['transmission'] ?? '' ),
				'fuel'         => self::str( $specs['fuel'] ?? '' ),
			),
			'prices'           => array(
				'tiers'                 => $tiers,
				'monthly'               => self::num( $prices['monthly'] ?? null ),
				'monthly_incl_vat'      => self::num( $prices['monthly_incl_vat'] ?? null ),
				'deposit'               => self::num( $prices['deposit'] ?? null ),
				'from_per_day_incl_vat' => self::num( $prices['from_per_day_incl_vat'] ?? null ),
			),
			'km'               => array( 'per_day' => self::int_or_null( $km['per_day'] ?? null ), 'extra_fee' => self::num( $km['extra_fee'] ?? null ) ),
			'insurance'        => array( 'included' => self::pair( $ins['included'] ?? null ), 'excess' => self::num( $ins['excess'] ?? null ) ),
			'rules'            => array( 'saudi_allowed' => true === ( $rules['saudi_allowed'] ?? false ), 'min_driver_age' => self::int_or_null( $rules['min_driver_age'] ?? null ) ),
			'extras'           => $extras,
			'images'           => $images,
			'seo'              => array(
				'title'            => self::pair( $seo['title'] ?? null ),
				'description'      => self::pair( $seo['description'] ?? null ),
				'focus_keyword'    => self::str( $seo['focus_keyword'] ?? '' ),
				'long_description' => self::pair( $seo['long_description'] ?? null ),
				'image_alt'        => self::pair( $seo['image_alt'] ?? null ),
			),
			'geo'              => array(
				'summary'      => self::pair( $geo['summary'] ?? null ),
				'faq'          => $faq,
				'areas_served' => array_values( array_filter( array_map( array( __CLASS__, 'str' ), self::arr( $geo['areas_served'] ?? null ) ), 'strlen' ) ),
			),
			'updated_at'       => self::str( $car['updated_at'] ?? '' ),
		);
	}

	/** @return array{cars:list<array>, delivery_places:list<array>, vat_rate:float, version:int} */
	public static function clean_catalogue( $json ) {
		$json   = self::arr( $json );
		$cars   = array();
		$seen   = array();
		foreach ( self::arr( $json['cars'] ?? null ) as $car ) {
			$car = self::clean_car( $car );
			if ( null !== $car && ! isset( $seen[ $car['slug'] ] ) ) {
				$seen[ $car['slug'] ] = true;
				$cars[]               = $car;
			}
		}
		$places = array();
		foreach ( self::arr( $json['delivery_places'] ?? null ) as $place ) {
			$place = self::clean_place( $place );
			if ( null !== $place ) {
				$places[] = $place;
			}
		}
		$vat = self::num( $json['vat_rate'] ?? null );

		return array(
			'cars'            => $cars,
			'delivery_places' => $places,
			'vat_rate'        => null === $vat ? 10.0 : $vat,
			'version'         => (int) self::num( $json['version'] ?? 0 ),
		);
	}

	/** @return array{id:int, name:array{en:string,ar:string}, fee:float, fee_incl_vat:float}|null */
	public static function clean_place( $place ) {
		$place = self::arr( $place );
		$id    = (int) self::num( $place['id'] ?? 0 );

		return $id > 0 ? array(
			'id'           => $id,
			'name'         => self::pair( $place['name'] ?? null ),
			'fee'          => (float) self::num( $place['fee'] ?? 0 ),
			'fee_incl_vat' => (float) self::num( $place['fee_incl_vat'] ?? 0 ),
		) : null;
	}

	/** @return array<int|string,mixed> */
	private static function arr( $v ) {
		return is_array( $v ) ? $v : array();
	}

	/** A trimmed string from a scalar; anything else is ''. */
	public static function str( $v ) {
		return is_string( $v ) || is_int( $v ) || is_float( $v ) ? trim( (string) $v ) : '';
	}

	/** A finite number from a number or numeric string; anything else is null. */
	private static function num( $v ) {
		if ( is_int( $v ) || is_float( $v ) || ( is_string( $v ) && is_numeric( $v ) ) ) {
			$f = (float) $v;

			return is_finite( $f ) ? $f : null;
		}

		return null;
	}

	private static function int_or_null( $v ) {
		$n = self::num( $v );

		return null === $n ? null : (int) $n;
	}

	/** @return array{en:string, ar:string} */
	private static function pair( $v ) {
		if ( is_array( $v ) ) {
			return array( 'en' => self::str( $v['en'] ?? '' ), 'ar' => self::str( $v['ar'] ?? '' ) );
		}

		return array( 'en' => self::str( $v ), 'ar' => '' );
	}

	/** "22.000 BD" / "22.000 د.ب" — BHD has three decimals. */
	public static function money( $amount, $lang ) {
		return number_format( (float) $amount, 3, '.', ',' ) . ' ' . WRC_Strings::get( 'bd', $lang );
	}

	/** The text in the page's language, falling back to the other one. */
	public static function text( $pair, $lang ) {
		if ( ! is_array( $pair ) ) {
			return is_scalar( $pair ) ? trim( (string) $pair ) : '';
		}
		$first  = 'ar' === $lang ? 'ar' : 'en';
		$second = 'ar' === $lang ? 'en' : 'ar';
		foreach ( array( $first, $second ) as $key ) {
			if ( isset( $pair[ $key ] ) && is_scalar( $pair[ $key ] ) && '' !== trim( (string) $pair[ $key ] ) ) {
				return trim( (string) $pair[ $key ] );
			}
		}

		return '';
	}

	/** @return array<string,mixed>|null the main picture (or the first). */
	public static function main_image( array $car ) {
		$images = isset( $car['images'] ) && is_array( $car['images'] ) ? array_values( $car['images'] ) : array();
		foreach ( $images as $image ) {
			if ( ! empty( $image['main'] ) ) {
				return $image;
			}
		}

		return $images ? $images[0] : null;
	}

	/** @return list<array<string,mixed>> main picture first, then the rest. */
	public static function gallery( array $car ) {
		$main   = self::main_image( $car );
		$images = isset( $car['images'] ) && is_array( $car['images'] ) ? array_values( $car['images'] ) : array();
		$rest   = array_values( array_filter( $images, static function ( $image ) use ( $main ) { return $image !== $main; } ) );

		return null === $main ? array() : array_merge( array( $main ), $rest );
	}

	/** "small 300w, medium 600w, large 1600w" — only the sizes that are real https URLs. */
	public static function srcset( array $image ) {
		$parts = array();
		foreach ( array( 'small' => self::SMALL[0], 'medium' => self::MEDIUM[0], 'large' => self::LARGE[0] ) as $key => $width ) {
			if ( self::is_https( $image[ $key ] ?? '' ) ) {
				$parts[] = $image[ $key ] . ' ' . $width . 'w';
			}
		}

		return implode( ', ', $parts );
	}

	public static function is_https( $url ) {
		return is_string( $url ) && 1 === preg_match( '#^https://[^\s"\'<>]+$#i', $url );
	}

	/** The picture's alt text: the picture's own, else the car's SEO alt, else its name. */
	public static function alt( array $car, $image, $lang ) {
		$alt = is_array( $image ) ? self::text( $image['alt'] ?? null, $lang ) : '';
		if ( '' === $alt ) {
			$alt = self::text( $car['seo']['image_alt'] ?? null, $lang );
		}

		return '' !== $alt ? $alt : self::name( $car, $lang );
	}

	/** The car's name, with its year. */
	public static function name( array $car, $lang ) {
		$name = self::text( $car['name'] ?? null, $lang );
		$year = isset( $car['year'] ) && is_numeric( $car['year'] ) ? (int) $car['year'] : 0;

		return $year > 0 && false === strpos( $name, (string) $year ) ? $name . ' ' . $year : $name;
	}

	/**
	 * The price a card shows: "From 22.000 BD / day" or, for a month-only
	 * card, "660.000 BD / month". Null when the car has no price at all.
	 */
	public static function headline_price( array $car, $lang ) {
		$prices = isset( $car['prices'] ) && is_array( $car['prices'] ) ? $car['prices'] : array();
		if ( isset( $prices['from_per_day_incl_vat'] ) && is_numeric( $prices['from_per_day_incl_vat'] ) ) {
			return sprintf( WRC_Strings::get( 'from_per_day', $lang ), self::money( $prices['from_per_day_incl_vat'], $lang ) );
		}
		if ( isset( $prices['monthly_incl_vat'] ) && is_numeric( $prices['monthly_incl_vat'] ) ) {
			return sprintf( WRC_Strings::get( 'per_month', $lang ), self::money( $prices['monthly_incl_vat'], $lang ) );
		}

		return null;
	}

	/** The per-day number the list filters on (the "from" price, or month ÷ 30). */
	public static function sort_price( array $car ) {
		$prices = isset( $car['prices'] ) && is_array( $car['prices'] ) ? $car['prices'] : array();
		if ( isset( $prices['from_per_day_incl_vat'] ) && is_numeric( $prices['from_per_day_incl_vat'] ) ) {
			return (float) $prices['from_per_day_incl_vat'];
		}
		if ( isset( $prices['monthly_incl_vat'] ) && is_numeric( $prices['monthly_incl_vat'] ) ) {
			return round( (float) $prices['monthly_incl_vat'] / 30, 3 );
		}

		return 0.0;
	}

	/**
	 * The price table rows: each switched-on tier per day, then the month.
	 *
	 * @return list<array{label:string, amount:string, unit:string}>
	 */
	public static function price_rows( array $car, $lang ) {
		$rows   = array();
		$prices = isset( $car['prices'] ) && is_array( $car['prices'] ) ? $car['prices'] : array();
		$tiers  = isset( $prices['tiers'] ) && is_array( $prices['tiers'] ) ? $prices['tiers'] : array();
		usort( $tiers, static function ( $a, $b ) { return (int) ( $a['from_days'] ?? 0 ) <=> (int) ( $b['from_days'] ?? 0 ); } );
		foreach ( $tiers as $tier ) {
			if ( ! isset( $tier['per_day_incl_vat'] ) || ! is_numeric( $tier['per_day_incl_vat'] ) ) {
				continue;
			}
			$days   = (int) ( $tier['from_days'] ?? 1 );
			$rows[] = array(
				'label'  => $days <= 1 ? WRC_Strings::get( 'tier_1', $lang ) : sprintf( WRC_Strings::get( 'tier_n', $lang ), $days ),
				'amount' => self::money( $tier['per_day_incl_vat'], $lang ),
				'unit'   => WRC_Strings::get( 'per_day', $lang ),
			);
		}
		if ( isset( $prices['monthly_incl_vat'] ) && is_numeric( $prices['monthly_incl_vat'] ) ) {
			$rows[] = array(
				'label'  => WRC_Strings::get( 'month', $lang ),
				'amount' => self::money( $prices['monthly_incl_vat'], $lang ),
				'unit'   => '',
			);
		}

		return $rows;
	}

	/** @return list<string> "5 seats", "Automatic"… */
	public static function spec_chips( array $car, $lang ) {
		$specs = isset( $car['specs'] ) && is_array( $car['specs'] ) ? $car['specs'] : array();
		$chips = array();
		foreach ( array( 'seats', 'doors', 'bags' ) as $key ) {
			if ( isset( $specs[ $key ] ) && is_numeric( $specs[ $key ] ) && (int) $specs[ $key ] > 0 ) {
				$chips[] = sprintf( WRC_Strings::get( $key, $lang ), (int) $specs[ $key ] );
			}
		}
		foreach ( array( 'transmission', 'fuel' ) as $key ) {
			$value = isset( $specs[ $key ] ) && is_string( $specs[ $key ] ) ? $specs[ $key ] : '';
			if ( WRC_Strings::has( $value ) ) {
				$chips[] = WRC_Strings::get( $value, $lang );
			}
		}

		return $chips;
	}

	/** @return list<array{q:string,a:string}> questions with both a question and an answer in this language. */
	public static function faq( array $car, $lang ) {
		$rows = isset( $car['geo']['faq'] ) && is_array( $car['geo']['faq'] ) ? $car['geo']['faq'] : array();
		$out  = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$suffix = 'ar' === $lang ? 'ar' : 'en';
			$q      = isset( $row[ 'q_' . $suffix ] ) && is_scalar( $row[ 'q_' . $suffix ] ) ? trim( (string) $row[ 'q_' . $suffix ] ) : '';
			$a      = isset( $row[ 'a_' . $suffix ] ) && is_scalar( $row[ 'a_' . $suffix ] ) ? trim( (string) $row[ 'a_' . $suffix ] ) : '';
			if ( '' !== $q && '' !== $a ) {
				$out[] = array( 'q' => $q, 'a' => $a );
			}
		}

		return $out;
	}

	/** @return list<string> */
	public static function areas( array $car ) {
		$areas = isset( $car['geo']['areas_served'] ) && is_array( $car['geo']['areas_served'] ) ? $car['geo']['areas_served'] : array();

		return array_values( array_filter( array_map( static function ( $a ) { return is_scalar( $a ) ? trim( (string) $a ) : ''; }, $areas ), 'strlen' ) );
	}

	/** "6 Dec 2026" in Bahrain time, or ''. */
	public static function date_label( $iso ) {
		if ( ! is_string( $iso ) || '' === $iso ) {
			return '';
		}
		try {
			$date = new DateTimeImmutable( $iso );
		} catch ( Exception $e ) {
			return '';
		}

		return $date->setTimezone( new DateTimeZone( self::TIMEZONE ) )->format( 'j M Y' );
	}

	/** @return array<string,mixed>|null */
	public static function find_car( array $catalogue, $slug ) {
		foreach ( (array) ( $catalogue['cars'] ?? array() ) as $car ) {
			if ( is_array( $car ) && isset( $car['slug'] ) && $car['slug'] === $slug ) {
				return $car;
			}
		}

		return null;
	}

	// ── Addresses ──

	/** The page path for the list or a car, in a language, under a prefix ("rent" or "rent-new"). */
	public static function path( $prefix, $lang, $slug = null ) {
		$path = ( 'ar' === $lang ? '/ar' : '' ) . '/' . trim( (string) $prefix, '/' ) . '/';
		if ( null !== $slug && '' !== $slug ) {
			$path .= rawurlencode( (string) $slug ) . '/';
		}

		return $path;
	}

	/** "/rent/old-name/" from "https://www.wanaan-bh.com/rent/old-name" or "rent/old-name". Null when unusable. */
	public static function normalise_path( $url ) {
		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			return null;
		}
		$path = parse_url( trim( $url ), PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path ) {
			return null;
		}
		$path = '/' . trim( strtolower( rawurldecode( $path ) ), '/' ) . '/';

		return '//' === $path || '/' === $path ? null : $path;
	}

	/**
	 * The old plugin's category pages ("/rbfw_caregory/suv/", sic) die when
	 * it is switched off; send them to our list in the same language.
	 * Null for anything else.
	 */
	public static function old_category_target( $request_path, $prefix = 'rent' ) {
		$asked = self::normalise_path( $request_path );
		if ( null === $asked || 1 !== preg_match( '#^/(ar/)?rbfw_caregory(/[^/]+)?/$#', $asked, $m ) ) {
			return null;
		}

		return self::path( $prefix, '' !== ( $m[1] ?? '' ) ? 'ar' : 'en' );
	}

	/**
	 * Where an old address goes once we take over /rent/: the car that
	 * replaces it, else the list for anything else under /rent/ (or
	 * /ar/rent/). Null means "not ours, leave it".
	 *
	 * @param string $request_path the requested path, e.g. "/rent/lexus-ls500/"
	 * @return string|null the new path
	 */
	public static function redirect_for( array $catalogue, $request_path, $prefix = 'rent' ) {
		$asked = self::normalise_path( $request_path );
		if ( null === $asked ) {
			return null;
		}
		// Our own live addresses (the list, and every current car, in both
		// languages) are never redirected, whatever a "replaces old page" says.
		$ours = array( self::path( $prefix, 'en' ) => true, self::path( $prefix, 'ar' ) => true );
		foreach ( (array) ( $catalogue['cars'] ?? array() ) as $car ) {
			if ( is_array( $car ) && ! empty( $car['slug'] ) && is_string( $car['slug'] ) ) {
				$ours[ self::path( $prefix, 'en', $car['slug'] ) ] = true;
				$ours[ self::path( $prefix, 'ar', $car['slug'] ) ] = true;
			}
		}
		if ( isset( $ours[ $asked ] ) ) {
			return null;
		}
		foreach ( (array) ( $catalogue['cars'] ?? array() ) as $car ) {
			if ( ! is_array( $car ) || empty( $car['slug'] ) ) {
				continue;
			}
			$old = self::normalise_path( $car['replaces_old_url'] ?? null );
			if ( null !== $old && $old === $asked ) {
				$lang = 0 === strpos( $asked, '/ar/' ) ? 'ar' : 'en';
				$new  = self::path( $prefix, $lang, $car['slug'] );

				return $new === $asked ? null : $new;
			}
		}

		return null;
	}

	// ── Structured data ──

	/**
	 * JSON-LD for a car page: the car with its offer (BHD, VAT included),
	 * the business renting it, the FAQ and the breadcrumb.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function car_json_ld( array $car, $lang, $car_url, $list_url, $home_url, $business_name, $whatsapp ) {
		$name   = self::name( $car, $lang );
		$image  = self::main_image( $car );
		$images = array();
		foreach ( self::gallery( $car ) as $one ) {
			if ( self::is_https( $one['large'] ?? '' ) ) {
				$images[] = $one['large'];
			}
		}
		$business = array(
			'@type' => 'AutoRental',
			'name'  => $business_name,
			'url'   => $home_url,
		);
		if ( '' !== $whatsapp ) {
			$business['telephone'] = '+' . $whatsapp;
		}
		$areas = self::areas( $car );
		if ( $areas ) {
			$business['areaServed'] = array_map( static function ( $a ) { return array( '@type' => 'Place', 'name' => $a ); }, $areas );
		}

		$vehicle = array(
			'@context'    => 'https://schema.org',
			'@type'       => 'Car',
			'name'        => $name,
			'url'         => $car_url,
			'description' => self::text( $car['geo']['summary'] ?? null, $lang ) ?: self::text( $car['seo']['description'] ?? null, $lang ),
		);
		if ( $images ) {
			$vehicle['image'] = $images;
		}
		$specs = isset( $car['specs'] ) && is_array( $car['specs'] ) ? $car['specs'] : array();
		if ( isset( $specs['seats'] ) && is_numeric( $specs['seats'] ) ) {
			$vehicle['seatingCapacity'] = (int) $specs['seats'];
		}
		if ( isset( $specs['doors'] ) && is_numeric( $specs['doors'] ) ) {
			$vehicle['numberOfDoors'] = (int) $specs['doors'];
		}
		if ( isset( $specs['transmission'] ) && in_array( $specs['transmission'], array( 'automatic', 'manual' ), true ) ) {
			$vehicle['vehicleTransmission'] = 'automatic' === $specs['transmission'] ? 'AutomaticTransmission' : 'ManualTransmission';
		}
		if ( isset( $specs['fuel'] ) && is_string( $specs['fuel'] ) && '' !== $specs['fuel'] ) {
			$vehicle['fuelType'] = $specs['fuel'];
		}
		if ( isset( $car['year'] ) && is_numeric( $car['year'] ) ) {
			$vehicle['vehicleModelDate'] = (string) (int) $car['year'];
		}

		$prices = isset( $car['prices'] ) && is_array( $car['prices'] ) ? $car['prices'] : array();
		$price  = null;
		$unit   = 'DAY';
		if ( isset( $prices['from_per_day_incl_vat'] ) && is_numeric( $prices['from_per_day_incl_vat'] ) ) {
			$price = (float) $prices['from_per_day_incl_vat'];
		} elseif ( isset( $prices['monthly_incl_vat'] ) && is_numeric( $prices['monthly_incl_vat'] ) ) {
			$price = (float) $prices['monthly_incl_vat'];
			$unit  = 'MON';
		}
		if ( null !== $price ) {
			$vehicle['offers'] = array(
				'@type'              => 'Offer',
				'url'                => $car_url,
				'priceCurrency'      => 'BHD',
				'price'              => number_format( $price, 3, '.', '' ),
				'availability'       => 'https://schema.org/InStock',
				'businessFunction'   => 'http://purl.org/goodrelations/v1#LeaseOut',
				'priceSpecification' => array(
					'@type'                 => 'UnitPriceSpecification',
					'price'                 => number_format( $price, 3, '.', '' ),
					'priceCurrency'         => 'BHD',
					'valueAddedTaxIncluded' => true,
					'referenceQuantity'     => array( '@type' => 'QuantitativeValue', 'value' => 1, 'unitCode' => $unit ),
				),
				'seller'             => $business,
			);
		}

		$out = array( $vehicle );

		$faq = self::faq( $car, $lang );
		if ( $faq ) {
			$out[] = array(
				'@context'   => 'https://schema.org',
				'@type'      => 'FAQPage',
				'mainEntity' => array_map(
					static function ( $row ) {
						return array(
							'@type'          => 'Question',
							'name'           => $row['q'],
							'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $row['a'] ),
						);
					},
					$faq
				),
			);
		}

		$out[] = array(
			'@context'        => 'https://schema.org',
			'@type'           => 'BreadcrumbList',
			'itemListElement' => array(
				array( '@type' => 'ListItem', 'position' => 1, 'name' => WRC_Strings::get( 'home', $lang ), 'item' => $home_url ),
				array( '@type' => 'ListItem', 'position' => 2, 'name' => WRC_Strings::get( 'list_title', $lang ), 'item' => $list_url ),
				array( '@type' => 'ListItem', 'position' => 3, 'name' => $name, 'item' => $car_url ),
			),
		);

		return $out;
	}

	/** JSON for a <script type="application/ld+json">, safe inside HTML. */
	public static function json_for_script( $data ) {
		return (string) json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
	}

	// ── WhatsApp ──

	/** Digits only, at least 8, or ''. */
	public static function whatsapp_digits( $number ) {
		$digits = preg_replace( '/\D+/', '', (string) $number );

		return strlen( $digits ) >= 8 ? $digits : '';
	}

	/**
	 * A Google Ads conversion address ("AW-<account>/<label>") or '' when it is
	 * not exactly that shape. It is printed into the page's script data, so
	 * nothing else may pass.
	 */
	public static function ads_send_to( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';

		return 1 === preg_match( '#^AW-[0-9]{6,15}/[A-Za-z0-9_-]{6,60}$#', $value ) ? $value : '';
	}

	/** https://wa.me/<digits>?text=<message> or '' without a number. */
	public static function whatsapp_link( $digits, $message ) {
		$digits = self::whatsapp_digits( $digits );

		return '' === $digits ? '' : 'https://wa.me/' . $digits . '?text=' . rawurlencode( (string) $message );
	}

	public static function whatsapp_message( $car_name, $lang, $pickup = '', $return = '' ) {
		if ( '' !== $pickup && '' !== $return ) {
			return sprintf( WRC_Strings::get( 'wa_message', $lang ), $car_name, $pickup, $return );
		}

		return sprintf( WRC_Strings::get( 'wa_message_nodate', $lang ), $car_name );
	}

	// ── The quote question ──

	/**
	 * Checks what a visitor sent before it goes to the ERP. Only the fields
	 * the ERP takes, in its shapes; anything else is dropped.
	 *
	 * @param array<string,mixed> $in
	 * @return array<string,mixed>|string the body for POST quote, or an error key
	 */
	public static function quote_body( array $in, $now = null ) {
		$zone   = new DateTimeZone( self::TIMEZONE );
		$pickup = self::local_datetime( $in['pickup'] ?? null, $zone );
		$return = self::local_datetime( $in['return'] ?? null, $zone );
		if ( null === $pickup || null === $return || $return <= $pickup ) {
			return 'error_dates';
		}
		$now = null === $now ? new DateTimeImmutable( 'now', $zone ) : $now;
		if ( $pickup < $now->modify( '-1 day' ) || $pickup > $now->modify( '+2 years' ) || $pickup->diff( $return )->days > 366 ) {
			return 'error_dates';
		}

		$body = array(
			'pickup' => $pickup->format( 'Y-m-d\TH:i:sP' ),
			'return' => $return->format( 'Y-m-d\TH:i:sP' ),
		);
		foreach ( array( 'drop_off_place_id', 'collection_place_id' ) as $key ) {
			if ( isset( $in[ $key ] ) && is_numeric( $in[ $key ] ) && (int) $in[ $key ] > 0 ) {
				$body[ $key ] = (int) $in[ $key ];
			}
		}
		$extras = array();
		foreach ( (array) ( $in['extras'] ?? array() ) as $extra ) {
			if ( ! is_array( $extra ) || ! isset( $extra['id'] ) || ! is_numeric( $extra['id'] ) || (int) $extra['id'] < 1 ) {
				continue;
			}
			$id = (int) $extra['id'];
			if ( isset( $extras[ $id ] ) || count( $extras ) >= 20 ) {
				continue;
			}
			$qty            = isset( $extra['qty'] ) && is_numeric( $extra['qty'] ) ? (int) $extra['qty'] : 1;
			$extras[ $id ] = array( 'id' => $id, 'qty' => max( 1, min( 10, $qty ) ) );
		}
		if ( $extras ) {
			$body['extras'] = array_values( $extras );
		}

		return $body;
	}

	/** "2026-12-10T10:00" (a datetime-local value) read in Bahrain. */
	private static function local_datetime( $value, DateTimeZone $zone ) {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $value ) ) {
			return null;
		}
		$date = DateTimeImmutable::createFromFormat( strlen( $value ) > 16 ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i', $value, $zone );

		return false === $date ? null : $date;
	}

	/**
	 * What the browser gets back from a quote: the figures and labels in its
	 * language and the availability. Nothing else the ERP sent.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function public_quote( $answer, $lang ) {
		if ( ! is_array( $answer ) || ! isset( $answer['quote'] ) || ! is_array( $answer['quote'] ) ) {
			return null;
		}
		$q     = $answer['quote'];
		$lines = array();
		foreach ( (array) ( $q['lines'] ?? array() ) as $line ) {
			if ( ! is_array( $line ) || ! isset( $line['amount'] ) || ! is_numeric( $line['amount'] ) ) {
				continue;
			}
			$lines[] = array(
				'label'  => self::text( $line['label'] ?? null, $lang ),
				'amount' => self::money( $line['amount'], $lang ),
			);
		}
		$availability = isset( $answer['availability'] ) && is_array( $answer['availability'] ) ? $answer['availability'] : array();
		$status       = isset( $availability['status'] ) && in_array( $availability['status'], array( 'available', 'unavailable', 'on_request' ), true ) ? $availability['status'] : 'on_request';
		$next         = isset( $availability['next_available_pickup'] ) && is_string( $availability['next_available_pickup'] ) ? self::date_label( $availability['next_available_pickup'] ) : '';
		$vat_rate     = isset( $q['vat_rate'] ) && is_numeric( $q['vat_rate'] ) ? rtrim( rtrim( number_format( (float) $q['vat_rate'], 2, '.', '' ), '0' ), '.' ) : '10';

		return array(
			'days'         => isset( $q['days'] ) ? (int) $q['days'] : 0,
			'lines'        => $lines,
			'subtotal'     => self::money( $q['subtotal'] ?? 0, $lang ),
			'vat_label'    => sprintf( WRC_Strings::get( 'vat', $lang ), $vat_rate ),
			'vat'          => self::money( $q['vat_amount'] ?? 0, $lang ),
			'total'        => self::money( $q['total'] ?? 0, $lang ),
			'deposit'      => isset( $q['deposit'] ) && is_numeric( $q['deposit'] ) && (float) $q['deposit'] > 0 ? sprintf( WRC_Strings::get( 'plus_deposit', $lang ), self::money( $q['deposit'], $lang ) ) : '',
			'status'       => $status,
			'next_free'    => '' !== $next ? sprintf( WRC_Strings::get( 'next_free', $lang ), $next ) : '',
		);
	}
}
