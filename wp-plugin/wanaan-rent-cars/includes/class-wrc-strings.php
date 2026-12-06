<?php
/**
 * Every word the customer sees, in English and Arabic. The car's own texts
 * (name, descriptions, FAQ…) come from the ERP; these are the page's labels.
 *
 * No WordPress calls in this file.
 */

defined( 'ABSPATH' ) || exit;

final class WRC_Strings {

	/** @var array<string, array{en:string, ar:string}> */
	const ALL = array(
		'list_title'        => array( 'en' => 'Rent a car in Bahrain', 'ar' => 'تأجير سيارات في البحرين' ),
		'list_intro'        => array( 'en' => 'Prices include VAT. Delivery to the airport, your hotel or home.', 'ar' => 'الأسعار شاملة ضريبة القيمة المضافة. توصيل إلى المطار أو الفندق أو المنزل.' ),
		'from_per_day'      => array( 'en' => 'From %s / day', 'ar' => 'من %s / يوم' ),
		'per_month'         => array( 'en' => '%s / month', 'ar' => '%s / شهر' ),
		'incl_vat'          => array( 'en' => 'incl. VAT', 'ar' => 'شامل الضريبة' ),
		'on_request'        => array( 'en' => 'On request', 'ar' => 'حسب الطلب' ),
		'or_similar'        => array( 'en' => 'or similar', 'ar' => 'أو ما يماثلها' ),
		'seats'             => array( 'en' => '%d seats', 'ar' => '%d مقاعد' ),
		'doors'             => array( 'en' => '%d doors', 'ar' => '%d أبواب' ),
		'bags'              => array( 'en' => '%d bags', 'ar' => '%d حقائب' ),
		'automatic'         => array( 'en' => 'Automatic', 'ar' => 'أوتوماتيك' ),
		'manual'            => array( 'en' => 'Manual', 'ar' => 'يدوي' ),
		'petrol'            => array( 'en' => 'Petrol', 'ar' => 'بنزين' ),
		'hybrid'            => array( 'en' => 'Hybrid', 'ar' => 'هايبرد' ),
		'electric'          => array( 'en' => 'Electric', 'ar' => 'كهربائية' ),
		'diesel'            => array( 'en' => 'Diesel', 'ar' => 'ديزل' ),
		'all_categories'    => array( 'en' => 'All cars', 'ar' => 'كل السيارات' ),
		'economy'           => array( 'en' => 'Economy', 'ar' => 'اقتصادية' ),
		'sedan'             => array( 'en' => 'Sedan', 'ar' => 'سيدان' ),
		'suv'               => array( 'en' => 'SUV', 'ar' => 'دفع رباعي' ),
		'luxury'            => array( 'en' => 'Luxury', 'ar' => 'فاخرة' ),
		'van'               => array( 'en' => 'Van', 'ar' => 'فان' ),
		'min_seats'         => array( 'en' => 'Seats', 'ar' => 'المقاعد' ),
		'any'               => array( 'en' => 'Any', 'ar' => 'الكل' ),
		'max_price'         => array( 'en' => 'Up to (BD / day)', 'ar' => 'حتى (د.ب / يوم)' ),
		'no_match'          => array( 'en' => 'No car matches these filters.', 'ar' => 'لا توجد سيارة تطابق هذه الخيارات.' ),
		'no_cars'           => array( 'en' => 'Our cars will be listed here shortly. Message us on WhatsApp in the meantime.', 'ar' => 'ستظهر سياراتنا هنا قريباً. راسلنا على واتساب في هذه الأثناء.' ),
		'view'              => array( 'en' => 'View & book', 'ar' => 'عرض وحجز' ),
		'prices'            => array( 'en' => 'Prices', 'ar' => 'الأسعار' ),
		'tier_1'            => array( 'en' => '1–2 days', 'ar' => '1–2 يوم' ),
		'tier_n'            => array( 'en' => '%d+ days', 'ar' => '%d+ أيام' ),
		'per_day'           => array( 'en' => 'per day', 'ar' => 'لليوم' ),
		'month'             => array( 'en' => '30 days', 'ar' => '30 يوماً' ),
		'deposit'           => array( 'en' => 'Refundable deposit', 'ar' => 'تأمين مسترد' ),
		'details'           => array( 'en' => 'Details', 'ar' => 'التفاصيل' ),
		'km_unlimited'      => array( 'en' => 'Unlimited km', 'ar' => 'كيلومترات غير محدودة' ),
		'km_per_day'        => array( 'en' => '%s km per day included', 'ar' => '%s كم يومياً مشمولة' ),
		'extra_km'          => array( 'en' => 'Extra km: %s', 'ar' => 'الكيلومتر الإضافي: %s' ),
		'insurance'         => array( 'en' => 'Insurance', 'ar' => 'التأمين' ),
		'excess'            => array( 'en' => 'Excess: %s', 'ar' => 'نسبة التحمل: %s' ),
		'saudi_yes'         => array( 'en' => 'Can be driven to Saudi Arabia', 'ar' => 'يمكن قيادتها إلى السعودية' ),
		'saudi_no'          => array( 'en' => 'Bahrain only', 'ar' => 'داخل البحرين فقط' ),
		'min_age'           => array( 'en' => 'Driver at least %d years old', 'ar' => 'عمر السائق %d سنة على الأقل' ),
		'extras'            => array( 'en' => 'Extras', 'ar' => 'الإضافات' ),
		'per_booking'       => array( 'en' => 'per booking', 'ar' => 'للحجز' ),
		'faq'               => array( 'en' => 'Questions', 'ar' => 'أسئلة شائعة' ),
		'areas'             => array( 'en' => 'Areas we deliver to', 'ar' => 'مناطق التوصيل' ),
		'updated'           => array( 'en' => 'Updated %s', 'ar' => 'آخر تحديث %s' ),
		'check_price'       => array( 'en' => 'Check price and availability', 'ar' => 'تحقق من السعر والتوفر' ),
		'pickup'            => array( 'en' => 'Pick-up', 'ar' => 'الاستلام' ),
		'return'            => array( 'en' => 'Return', 'ar' => 'الإرجاع' ),
		'drop_off'          => array( 'en' => 'Deliver the car to', 'ar' => 'توصيل السيارة إلى' ),
		'collection'        => array( 'en' => 'Collect the car from', 'ar' => 'استلام السيارة من' ),
		'at_branch'         => array( 'en' => 'Our office (no fee)', 'ar' => 'مكتبنا (بدون رسوم)' ),
		'calculate'         => array( 'en' => 'Check', 'ar' => 'تحقق' ),
		'available'         => array( 'en' => 'Available', 'ar' => 'متوفرة' ),
		'unavailable'       => array( 'en' => 'Not available on these dates', 'ar' => 'غير متوفرة في هذه التواريخ' ),
		'next_free'         => array( 'en' => 'Free from %s', 'ar' => 'متاحة من %s' ),
		'on_request_note'   => array( 'en' => 'Our team confirms this car for your dates.', 'ar' => 'يؤكد فريقنا توفر هذه السيارة لتواريخك.' ),
		'subtotal'          => array( 'en' => 'Subtotal', 'ar' => 'المجموع' ),
		'vat'               => array( 'en' => 'VAT %s%%', 'ar' => 'ضريبة القيمة المضافة %s%%' ),
		'total'             => array( 'en' => 'Total incl. VAT', 'ar' => 'الإجمالي شامل الضريبة' ),
		'plus_deposit'      => array( 'en' => '+ refundable deposit %s', 'ar' => '+ تأمين مسترد %s' ),
		'request_booking'   => array( 'en' => 'Request booking', 'ar' => 'اطلب الحجز' ),
		'name'              => array( 'en' => 'Your name', 'ar' => 'الاسم' ),
		'phone'             => array( 'en' => 'Phone / WhatsApp', 'ar' => 'الهاتف / واتساب' ),
		'email'             => array( 'en' => 'Email', 'ar' => 'البريد الإلكتروني' ),
		'notes'             => array( 'en' => 'Notes', 'ar' => 'ملاحظات' ),
		'send'              => array( 'en' => 'Send request', 'ar' => 'أرسل الطلب' ),
		'coming_soon'       => array( 'en' => 'Online booking requests open soon. Please message us on WhatsApp and we will book it for you.', 'ar' => 'طلبات الحجز عبر الموقع ستفتح قريباً. راسلنا على واتساب وسنحجز لك.' ),
		'whatsapp'          => array( 'en' => 'Book on WhatsApp', 'ar' => 'احجز عبر واتساب' ),
		'wa_message'        => array( 'en' => 'Hello, I would like to rent the %1$s from %2$s to %3$s.', 'ar' => 'مرحباً، أرغب في استئجار %1$s من %2$s إلى %3$s.' ),
		'wa_message_nodate' => array( 'en' => 'Hello, I would like to rent the %s.', 'ar' => 'مرحباً، أرغب في استئجار %s.' ),
		'error_dates'       => array( 'en' => 'Choose a pick-up and a later return.', 'ar' => 'اختر موعد الاستلام وموعد إرجاع بعده.' ),
		'error_busy'        => array( 'en' => 'Too many tries. Wait a minute and try again.', 'ar' => 'محاولات كثيرة. انتظر دقيقة ثم حاول مجدداً.' ),
		'error_generic'     => array( 'en' => 'We could not check this now. Message us on WhatsApp.', 'ar' => 'تعذر التحقق الآن. راسلنا على واتساب.' ),
		'checking'          => array( 'en' => 'Checking…', 'ar' => 'جارٍ التحقق…' ),
		'home'              => array( 'en' => 'Home', 'ar' => 'الرئيسية' ),
		'bd'                => array( 'en' => 'BD', 'ar' => 'د.ب' ),
	);

	public static function get( $key, $lang ) {
		if ( ! is_string( $key ) ) {
			return '';
		}
		$lang = 'ar' === $lang ? 'ar' : 'en';

		return isset( self::ALL[ $key ] ) ? self::ALL[ $key ][ $lang ] : $key;
	}

	/** True for a known label key (safe for any value, arrays included). */
	public static function has( $key ) {
		return is_string( $key ) && isset( self::ALL[ $key ] );
	}

	/** @return array<string,string> every label in one language, for the page's script. */
	public static function all( $lang ) {
		$out = array();
		foreach ( array_keys( self::ALL ) as $key ) {
			$out[ $key ] = self::get( $key, $lang );
		}

		return $out;
	}
}
