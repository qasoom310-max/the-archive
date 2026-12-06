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
		'whatsapp'          => array( 'en' => 'Book on WhatsApp', 'ar' => 'احجز عبر واتساب' ),
		'wa_message'        => array( 'en' => 'Hello, I would like to rent the %1$s from %2$s to %3$s.', 'ar' => 'مرحباً، أرغب في استئجار %1$s من %2$s إلى %3$s.' ),
		'wa_message_nodate' => array( 'en' => 'Hello, I would like to rent the %s.', 'ar' => 'مرحباً، أرغب في استئجار %s.' ),
		'error_dates'       => array( 'en' => 'Choose a pick-up and a later return.', 'ar' => 'اختر موعد الاستلام وموعد إرجاع بعده.' ),
		'error_busy'        => array( 'en' => 'Too many tries. Wait a minute and try again.', 'ar' => 'محاولات كثيرة. انتظر دقيقة ثم حاول مجدداً.' ),
		'error_generic'     => array( 'en' => 'We could not check this now. Message us on WhatsApp.', 'ar' => 'تعذر التحقق الآن. راسلنا على واتساب.' ),
		'checking'          => array( 'en' => 'Checking…', 'ar' => 'جارٍ التحقق…' ),
		'request_title'           => array( 'en' => 'Request this car', 'ar' => 'اطلب هذه السيارة' ),
		'request_intro'           => array( 'en' => 'Send your request; our team confirms the car and sends you a payment link.', 'ar' => 'أرسل طلبك، ويؤكد فريقنا السيارة ويرسل لك رابط الدفع.' ),
		'deposit_note'            => array( 'en' => 'Prices include VAT. The refundable deposit is paid when you collect the car.', 'ar' => 'الأسعار شاملة الضريبة. يُدفع التأمين المسترد عند استلام السيارة.' ),
		'phone_hint'              => array( 'en' => 'Bahrain or GCC mobile, e.g. 3XXXXXXX or +966…', 'ar' => 'جوال بحريني أو خليجي، مثل 3XXXXXXX أو ‎+966…' ),
		'trip_from_check'         => array( 'en' => 'Your dates, delivery and extras are taken from the price check above.', 'ar' => 'تُؤخذ التواريخ والتوصيل والإضافات من فحص السعر أعلاه.' ),
		'request_received'        => array( 'en' => 'Request received — reference %s. Our team will confirm by WhatsApp or email shortly.', 'ar' => 'تم استلام طلبك — المرجع %s. سيؤكد فريقنا عبر واتساب أو البريد الإلكتروني قريباً.' ),
		'request_already'         => array( 'en' => 'We already have a request from this form. Our team will confirm by WhatsApp or email shortly; for changes, message us on WhatsApp.', 'ar' => 'لدينا طلب من هذا النموذج بالفعل. سيؤكد فريقنا عبر واتساب أو البريد الإلكتروني قريباً، ولأي تعديل راسلنا على واتساب.' ),
		'error_too_many_requests' => array( 'en' => 'Too many requests. Please message us on WhatsApp.', 'ar' => 'طلبات كثيرة. يرجى مراسلتنا على واتساب.' ),
		'error_fields'            => array( 'en' => 'Please check the highlighted fields.', 'ar' => 'يرجى مراجعة الحقول المحددة.' ),
		'error_request_refused'   => array( 'en' => 'We could not take this request for these dates or options. Please check the price again or message us on WhatsApp.', 'ar' => 'تعذر قبول الطلب لهذه التواريخ أو الخيارات. تحقق من السعر مجدداً أو راسلنا على واتساب.' ),
		'error_request_down'      => array( 'en' => 'We could not send your request right now. Please message us on WhatsApp.', 'ar' => 'تعذر إرسال طلبك الآن. يرجى مراسلتنا على واتساب.' ),
		'error_spam'              => array( 'en' => 'Please wait a moment, then send again.', 'ar' => 'يرجى الانتظار لحظة ثم الإرسال مجدداً.' ),
		'error_expired'           => array( 'en' => 'This form has expired. Please send it again.', 'ar' => 'انتهت صلاحية النموذج. يرجى الإرسال مجدداً.' ),
		'error_check_first'       => array( 'en' => 'Choose your dates and press Check first.', 'ar' => 'اختر التواريخ واضغط تحقق أولاً.' ),
		'error_captcha'           => array( 'en' => 'Please complete the check that you are not a robot.', 'ar' => 'يرجى إكمال التحقق بأنك لست روبوتاً.' ),
		'field_name'              => array( 'en' => 'Please enter your name.', 'ar' => 'يرجى إدخال الاسم.' ),
		'field_phone'             => array( 'en' => 'Enter a Bahrain or GCC mobile number.', 'ar' => 'أدخل رقم جوال بحريني أو خليجي.' ),
		'field_email'             => array( 'en' => 'Check the email address.', 'ar' => 'تحقق من البريد الإلكتروني.' ),
		'field_notes'             => array( 'en' => 'Notes are too long (1000 characters at most).', 'ar' => 'الملاحظات طويلة جداً (1000 حرف كحد أقصى).' ),
		'field_dates'             => array( 'en' => 'Check the pick-up and return dates.', 'ar' => 'تحقق من موعدي الاستلام والإرجاع.' ),
		'field_trip'              => array( 'en' => 'A delivery place or extra is no longer offered. Check the price again.', 'ar' => 'مكان توصيل أو إضافة لم تعد متاحة. تحقق من السعر مجدداً.' ),
		'sending'                 => array( 'en' => 'Sending…', 'ar' => 'جارٍ الإرسال…' ),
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
