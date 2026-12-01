<!doctype html>
<html lang="{{ $rtl ? 'ar' : 'en' }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<body style="margin:0;padding:24px;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#18181b">
<div style="max-width:560px;margin:0 auto;background:#fff;border-radius:10px;padding:24px;text-align:{{ $rtl ? 'right' : 'left' }}">
    <p style="margin:0 0 12px;font-size:15px">{{ $rtl ? 'هلا ' . $name . '،' : 'Hello ' . $name . ',' }}</p>
    <p style="margin:0 0 16px;font-size:15px">{{ $rtl ? 'تم تأكيد حجزك ' . $reference . '. ادفع من الرابط تحت عشان نثبت الحجز.' : 'Your booking ' . $reference . ' is approved. Please pay with the link below to secure it.' }}</p>
    <ul style="margin:0 0 16px;padding-{{ $rtl ? 'right' : 'left' }}:20px;font-size:14px">
        @foreach ($trips as $trip)
            <li style="margin-bottom:4px">{{ $trip }}</li>
        @endforeach
    </ul>
    <p style="margin:0 0 20px;font-size:15px"><strong>{{ $rtl ? 'المبلغ:' : 'Total:' }}</strong> {{ $amount }}</p>
    <p style="margin:0 0 20px"><a href="{{ $link }}" style="display:inline-block;background:#f5ef1a;color:#18181b;text-decoration:none;font-weight:bold;padding:12px 18px;border-radius:8px">{{ $rtl ? 'ادفع الآن' : 'Pay now' }}</a></p>
    <p style="margin:0;font-size:13px;color:#71717a">{{ $rtl ? 'الإلغاء مجاني قبل ٢٤ ساعة من الرحلة. أي سؤال؟ كلمنا على واتساب:' : 'Free cancellation up to 24 hours before the trip. Any question? WhatsApp us:' }} <a href="https://wa.me/{{ $whatsapp }}">+{{ $whatsapp }}</a></p>
</div>
</body>
</html>
