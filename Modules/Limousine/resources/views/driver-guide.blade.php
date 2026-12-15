{{-- The drivers' guide to the trip link and the bills link, in Arabic, with
     pictures of the real pages (demo data). Public, linked from both driver
     pages. Pictures live in public/driver-guide-pictures/ (not public/driver-guide: a folder named like the page would shadow its address). Written 2026-12-04. --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Wanaan · دليل السائق</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;600;700&display=swap" rel="stylesheet">
@verbatim
<style>
/* VOICE: plain, kind, step by step, for a driver reading on his phone between trips.
   IDEA: the driver's own trip page, explained screen by screen like a printed card in the glovebox.
   PICTURE: the real phone screens, framed as a phone, beside each step.
   COLOUR and TYPE: Wanaan's charcoal and lemon yellow; green for start, red for end. IBM Plex Sans Arabic.
   LAYOUT: three tabs (trip link, bills link, problems); one column on phones, text beside the phone on wide screens. */
:root{color-scheme:light dark;
 --bg:light-dark(#f3f4f6,#111317);--card:light-dark(#fff,#1b1e24);--ink:light-dark(#1d2025,#eceef2);
 --mute:light-dark(#5b616b,#a3a9b3);--line:light-dark(#e3e5e9,#2b2f37);--char:#22252b;--yel:#f5ef1a;
 --go:#059669;--stop:#dc2626;--warn-bg:light-dark(#fff8db,#2d2a12);--warn-ink:light-dark(#6b4e00,#f3e08a)}
:root[data-theme=light]{color-scheme:light}:root[data-theme=dark]{color-scheme:dark}
*{box-sizing:border-box;min-width:0}
body{margin:0;background:var(--bg);color:var(--ink);font:17px/1.75 "IBM Plex Sans Arabic",Tahoma,sans-serif;overflow-x:clip}
header{background:var(--char);color:#fff;padding:28px max(5vw,18px) 64px}
.brand{color:var(--yel);font-weight:700;letter-spacing:.06em;font-size:14px;direction:ltr;text-align:end}
h1{font-size:clamp(30px,6vw,46px);line-height:1.15;margin:8px 0 10px;text-wrap:balance}
header p{margin:0;max-width:60ch;color:#d4d7dc}
nav{position:sticky;top:0;z-index:5;display:flex;gap:8px;padding:10px max(5vw,14px);margin-top:-40px;overflow-x:auto}
nav a{flex:none;text-decoration:none;font-weight:700;font-size:16px;padding:10px 16px;border-radius:999px;background:var(--card);color:var(--ink);box-shadow:0 2px 8px #0002;min-height:44px}
nav a[aria-current=page]{background:var(--yel);color:#1d2025}
nav a:focus-visible,button:focus-visible{outline:3px solid var(--yel);outline-offset:2px}
main{max-width:1000px;margin:0 auto;padding:12px max(4vw,14px) 60px}
section[hidden]{display:none}
h2{font-size:28px;line-height:1.25;margin:22px 0 6px}
.lead{color:var(--mute);margin:0 0 18px;max-width:62ch}
.step{display:grid;grid-template-columns:minmax(0,1fr) 300px;gap:22px;align-items:start;background:var(--card);border-radius:22px;padding:22px;margin:14px 0;box-shadow:0 1px 3px #0001}
.step.noimg{grid-template-columns:minmax(0,1fr)}
.num{display:inline-flex;align-items:center;justify-content:center;width:40px;height:40px;border-radius:50%;background:var(--char);color:var(--yel);font-weight:700;font-size:19px;margin-inline-end:10px;flex:none}
.step h3{display:flex;align-items:center;font-size:21px;line-height:1.35;margin:0 0 8px}
.step p{margin:6px 0}.step ul{margin:6px 0;padding-inline-start:22px}
.btn{display:inline-block;font-weight:700;padding:1px 10px;border-radius:8px;white-space:nowrap}
.b-go{background:var(--go);color:#fff}.b-stop{background:var(--stop);color:#fff}.b-yel{background:var(--yel);color:#1d2025}.b-plain{border:1.5px solid var(--line)}
.phone{background:#0d0f12;border-radius:34px;padding:10px;box-shadow:0 10px 30px #0003;max-width:300px;margin-inline:auto;width:100%}
.phone img{display:block;width:100%;border-radius:25px}
.phone.small{border-radius:20px;padding:6px}.phone.small img{border-radius:14px}
.rule{background:var(--warn-bg);color:var(--warn-ink);border-radius:18px;padding:18px 20px;margin:16px 0;font-weight:600}
.rule strong{display:block;font-size:20px;margin-bottom:4px}
.quote{display:block;background:var(--card);color:var(--ink);border-radius:10px;padding:8px 12px;margin-top:8px;font-weight:600;border-inline-start:4px solid var(--stop)}
.wa{background:light-dark(#e7f7dc,#16301c);border-radius:18px 4px 18px 18px;padding:14px 16px;font-size:15px;line-height:1.7;direction:ltr;text-align:left;max-width:300px;margin-inline:auto;color:var(--ink)}
.wa b{display:block}.wa .l{color:#0b7a4b;text-decoration:underline;word-break:break-all}
.note{font-size:14px;color:var(--mute);margin-top:6px}
details{background:var(--card);border-radius:18px;margin:10px 0;padding:4px 20px}
summary{cursor:pointer;font-weight:700;font-size:18px;padding:14px 0;min-height:44px;list-style-position:inside}
details p{margin:4px 0 14px}
.call{background:var(--char);color:#fff;border-radius:22px;padding:22px;margin-top:22px}
.call strong{color:var(--yel);font-size:20px}
@media(max-width:700px){.step{grid-template-columns:minmax(0,1fr);padding:18px}.phone{max-width:280px}h2{font-size:24px}}
@media(prefers-reduced-motion:no-preference){section:not([hidden]){animation:in .25s ease-out}@keyframes in{from{opacity:0;transform:translateY(6px)}}}
</style>
@endverbatim
</head>
<body>
<header>
 <div class="brand">WANAAN</div>
 <h1>دليل السائق: رابط الرحلة ورابط الفواتير</h1>
 <p>مع كل رحلة تصلك رسالة فيها رابطان. هذا الدليل يشرح كل شاشة خطوة بخطوة، مع صور من نفس الصفحات التي ستراها على هاتفك.</p>
</header>

<nav aria-label="أقسام الدليل">
 <a href="#trip" data-tab="trip">🚗 الرحلة</a>
 <a href="#bills" data-tab="bills">🧾 الفواتير</a>
 <a href="#help" data-tab="help">❓ مشاكل وحلول</a>
</nav>

<main>
<!-- TRIP -->
<section id="s-trip" data-sec="trip">
 <h2>رابط الرحلة 🚗</h2>
 <p class="lead">تبدأ الرحلة وتنهيها من هذا الرابط: تصوّر لوحة العدادات، تتحقق من الأرقام، ثم تضغط الزر. لا تحتاج حساباً ولا كلمة مرور.</p>

 <div class="rule"><strong>القاعدة الأهم: صوّر ثم اضغط فوراً</strong>
  صورة لوحة العدادات صالحة <b>10 دقائق فقط</b>. صوّر عند الاستلام واضغط «بدء الرحلة» مباشرة، وصوّر عند الوصول واضغط «إنهاء الرحلة» مباشرة. لا تصوّر صورة النهاية في منتصف الطريق.
 </div>

 <div class="step">
  <div><h3><span class="num">1</span>تصلك رسالة على واتساب</h3>
   <p>فيها رقم الرحلة، والتاريخ والوقت، ورابطان:</p>
   <ul><li><b>🚗 Trip</b>: رابط الرحلة، تبدأ وتنهي الرحلة منه.</li><li><b>🧾 Bills</b>: رابط الفواتير، ترسل منه صور الفواتير التي دفعتها.</li></ul>
   <p>احفظ الرسالة، فستحتاج الرابط عند البدء وعند النهاية.</p></div>
  <div class="wa" aria-label="مثال على الرسالة"><b>*Ref. # 99003*</b><br><b>*Fri 04-Dec-26 · 16:00*</b><br>Thank you … for being part of Wanaan<br><br>🚗 Trip: <span class="l">erp.wanaan-bh.com/d/…</span><br><br>🧾 Bills: <span class="l">erp.wanaan-bh.com/b/…</span><br><br>⚠️ Sending a photo here does NOT count the bill…<div class="note" style="direction:rtl;text-align:right">مثال، الأرقام تجريبية</div></div>
 </div>

 <div class="step">
  <div><h3><span class="num">2</span>افتح رابط الرحلة قبل الموعد</h3>
   <p>في الأعلى رقم الرحلة والوقت. وفي الأسفل نوع الرحلة واسم الراكب والدولة والسيارة.</p>
   <p><b>العنوان ورقم هاتف الراكب مخفيان</b> حتى تضغط «بدء الرحلة». هذا مقصود: تظهر التفاصيل كاملة بعد أن تسجّل البداية.</p>
   <div class="phone small" style="max-width:340px;margin:12px 0 0"><img src="{{ asset('driver-guide-pictures/locked.jpg') }}" alt="رسالة: العنوان والهاتف يظهران بعد الضغط على بدء الرحلة" loading="lazy"></div></div>
  <div class="phone"><img src="{{ asset('driver-guide-pictures/start.jpg') }}" alt="صفحة الرحلة قبل البدء مع زر تصوير لوحة العدادات" loading="lazy"></div>
 </div>

 <div class="step">
  <div><h3><span class="num">3</span>عند الوصول للاستلام: صوّر لوحة العدادات</h3>
   <p>اضغط المربع الأصفر <span class="btn b-yel">صوّر لوحة العدادات</span>، فتفتح الكاميرا.</p>
   <ul><li>صوّر العداد ومؤشر الوقود معاً، وبشكل واضح.</li><li>شغّل السيارة حتى تضيء لوحة العدادات.</li><li>انتظر قليلاً: تظهر رسالة «جارٍ قراءة لوحة العدادات…».</li></ul></div>
  <div class="phone"><img src="{{ asset('driver-guide-pictures/start.jpg') }}" alt="زر تصوير لوحة العدادات" loading="lazy"></div>
 </div>

 <div class="step">
  <div><h3><span class="num">4</span>تحقّق من الأرقام ثم اضغط «بدء الرحلة»</h3>
   <p>يقرأ النظام الكيلومترات والوقود من الصورة ويكتبها لك.</p>
   <ul><li>إذا كان رقم الكيلومترات خطأ، صحّحه في المربع.</li><li>حرّك شريط الوقود إذا كان غير صحيح (E فارغ، F ممتلئ).</li><li>إذا قال «لم تتم قراءة العداد» فاكتب الرقم بنفسك.</li></ul>
   <p>ثم اضغط <span class="btn b-go">بدء الرحلة</span>. يسألك الهاتف عن الموقع: اختر <b>سماح</b>.</p>
   <p class="note">المكتب يرى الصورة والرقم الذي حفظته، فإذا غيّرت الرقم يظهر ذلك للمكتب. وعند البدء يصل للعميل إشعار بأنك في الطريق.</p>
   <p class="note">«أعد التصوير» يعني أن تلتقط صورة جديدة إذا كانت الأولى غير واضحة.</p></div>
  <div class="phone"><img src="{{ asset('driver-guide-pictures/startcheck.jpg') }}" alt="شاشة التحقق من الكيلومترات والوقود وزر بدء الرحلة الأخضر" loading="lazy"></div>
 </div>

 <div class="step">
  <div><h3><span class="num">5</span>أثناء الرحلة: كل التفاصيل أمامك</h3>
   <p>بعد البدء تظهر:</p>
   <ul><li>عنوان الاستلام والتوصيل (اضغط عليه لفتح الخريطة إن وُجد رابط).</li><li>هاتف الراكب وزر <span class="btn b-go">Call</span> للاتصال به.</li><li>الملاحظات، مثل رقم الرحلة الجوية.</li><li><b>الدفع</b>: «مدفوع ✅» أو «غير مدفوع ❌» مع المبلغ الذي تحصّله من العميل.</li></ul>
   <p>أبقِ الرابط مفتوحاً أو احفظ الرسالة، ستحتاجه في النهاية.</p></div>
  <div class="phone"><img src="{{ asset('driver-guide-pictures/ontrip-details.jpg') }}" alt="تفاصيل الرحلة بعد البدء: الهاتف والعنوان والملاحظات والدفع" loading="lazy"></div>
 </div>

 <div class="step">
  <div><h3><span class="num">6</span>عند الوصول: صوّر لوحة العدادات مرة أخرى</h3>
   <p>افتح نفس الرابط. ترى «في الرحلة منذ…» وعنوان <b>أنهِ رحلتك</b>.</p>
   <p>بعد أن يصل الراكب فقط، اضغط <span class="btn b-yel">صوّر لوحة العدادات</span> وصوّر العداد والوقود.</p>
   <p class="note">لا تصوّر هذه الصورة قبل الوصول. الصورة القديمة (أكثر من 10 دقائق) لا تُقبل.</p></div>
  <div class="phone"><img src="{{ asset('driver-guide-pictures/end-photo.jpg') }}" alt="صفحة الرحلة أثناء الرحلة مع زر تصوير لوحة العدادات للإنهاء" loading="lazy"></div>
 </div>

 <div class="step">
  <div><h3><span class="num">7</span>تحقّق ثم اضغط «إنهاء الرحلة» فوراً</h3>
   <p>صحّح الأرقام إن لزم، ثم اضغط <span class="btn b-stop">إنهاء الرحلة</span> مباشرة، واسمح بالموقع.</p>
   <ul><li>عداد النهاية لا يمكن أن يكون أقل من عداد البداية.</li><li>إذا انتظرت أكثر من 10 دقائق بعد الصورة تظهر رسالة تطلب إعادة التصوير. صوّر مرة أخرى واضغط فوراً.</li></ul></div>
  <div class="phone"><img src="{{ asset('driver-guide-pictures/endcheck.jpg') }}" alt="شاشة التحقق عند النهاية وزر إنهاء الرحلة الأحمر" loading="lazy"></div>
 </div>

 <div class="step">
  <div><h3><span class="num">8</span>انتهت الرحلة</h3>
   <p>تظهر علامة ✅ و«انتهت الرحلة. شكراً لك!» مع الوقت والمسافة والوقود. الآن يمكنك بدء رحلتك التالية.</p>
   <p>إذا دفعت مصاريف في هذه الرحلة (وقود، مواقف…)، أرسل الفواتير من رابط الفواتير 🧾.</p></div>
  <div class="phone"><img src="{{ asset('driver-guide-pictures/done.jpg') }}" alt="شاشة انتهاء الرحلة" loading="lazy"></div>
 </div>

 <div class="rule"><strong>رحلة واحدة في الوقت نفسه</strong>لا يمكنك بدء رحلة جديدة قبل أن تضغط «إنهاء الرحلة» في الرحلة السابقة.</div>
</section>

<!-- BILLS -->
<section id="s-bills" data-sec="bills" hidden>
 <h2>رابط الفواتير 🧾</h2>
 <p class="lead">ترسل منه صور الفواتير التي دفعتها في هذه الرحلة، مثل الوقود أو المواقف. المكتب يراجعها.</p>

 <div class="rule"><strong>الصورة وحدها لا تكفي</strong>إرسال صورة الفاتورة هنا لا يعني احتسابها من عهدتك. تُحتسب فقط عند تسليم <b>الفاتورة الأصلية</b> لقسم الحسابات. احتفظ بالأصل ولا ترمه.</div>

 <div class="step">
  <div><h3><span class="num">1</span>افتح رابط الفواتير</h3>
   <p>هو الرابط الثاني في رسالة الرحلة (🧾 Bills). ترى اسمك ورقم الرحلة وتاريخها.</p>
   <p>إذا ظهرت الأزرار بالإنجليزية فمعناها:</p>
   <ul><li><span class="btn b-yel">Take a photo</span> = صوّر الفاتورة الآن بالكاميرا.</li><li><span class="btn b-plain">Choose pictures</span> = اختر صوراً من معرض الهاتف، ويمكنك اختيار أكثر من صورة مرة واحدة.</li></ul></div>
  <div class="phone"><img src="{{ asset('driver-guide-pictures/bills.jpg') }}" alt="صفحة إرسال الفواتير" loading="lazy"></div>
 </div>

 <div class="step noimg">
  <div><h3><span class="num">2</span>صوّر كل فاتورة وحدها</h3>
   <ul><li>ضع الفاتورة على سطح مستوٍ، وصوّرها كاملة وواضحة، بحيث يظهر المبلغ والتاريخ.</li><li>فاتورة واحدة في كل صورة.</li><li>أثناء الإرسال تظهر «<bdi dir="ltr">Sending… keep this page open</bdi>»، أي «جارٍ الإرسال، لا تغلق الصفحة».</li><li>عند النجاح تظهر «<bdi dir="ltr">Sent</bdi>» باللون الأخضر، ويزيد العدد في «<bdi dir="ltr">bills sent with this link</bdi>».</li><li>صوّر الفاتورة التالية، أو أغلق الصفحة عند الانتهاء.</li></ul></div>
 </div>

 <div class="step noimg">
  <div><h3><span class="num">3</span>سلّم الأصل لقسم الحسابات</h3>
   <p>بعد الرحلة سلّم كل الفواتير الأصلية لقسم الحسابات. لا تُحتسب الفاتورة من عهدتك قبل ذلك، حتى لو أرسلت صورتها.</p></div>
 </div>

 <div class="rule"><strong>حدود الرابط</strong>رابط الفواتير يعمل <b>بدون مدة محددة</b>، ويقبل حتى <b>20 فاتورة</b>. يتوقف فقط إذا أُلغيت الرحلة أو أُعطيت لسائق آخر. لا ترسل الفاتورة نفسها مرتين: النظام يرفض الصورة المكررة وينبّه المكتب.</div>
</section>

<!-- HELP -->
<section id="s-help" data-sec="help" hidden>
 <h2>مشكلة؟ الحل هنا</h2>
 <p class="lead">اضغط على المشكلة لترى الحل.</p>

 <details><summary>تظهر «أنهِ رحلتك الأخرى أولاً»</summary>
  <p>عندك رحلة سابقة لم تضغط فيها «إنهاء الرحلة». اضغط الزر الأسود «افتح تلك الرحلة»، وأنهِها كما في الخطوتين 6 و7، ثم ارجع لهذه الرحلة.</p>
  <div class="phone" style="margin-bottom:16px"><img src="{{ asset('driver-guide-pictures/blocked.jpg') }}" alt="رسالة أنهِ رحلتك الأخرى أولاً" loading="lazy"></div></details>

 <details><summary>تظهر «صورة لوحة العدادات أقدم من 10 دقائق»</summary>
  <p>مرّ على الصورة أكثر من 10 دقائق. اضغط «أعد التصوير»، صوّر لوحة العدادات الآن، ثم اضغط الزر مباشرة.</p>
  <span class="quote">صورة لوحة العدادات أقدم من 10 دقائق. صوّرها مرة أخرى الآن.</span><p></p></details>

 <details><summary>تظهر «تعذر قراءة موقعك»</summary>
  <p>الهاتف لم يسمح بالموقع. شغّل خدمة الموقع (GPS) في الهاتف، واسمح للمتصفح أو لواتساب باستخدام الموقع، ثم حاول مرة أخرى. إذا لم ينجح يمكنك الضغط «موافق» للمتابعة بدون موقع، لكن المكتب سيرى أن الموقع لم يُسجّل.</p></details>

 <details><summary>«لم تتم قراءة العداد، اكتبه»</summary>
  <p>الصورة غير واضحة أو بها انعكاس ضوء. يمكنك إعادة التصوير، أو كتابة رقم الكيلومترات بنفسك كما يظهر في العداد.</p></details>

 <details><summary>تظهر «هذا الرابط لم يعد يعمل»</summary>
  <p>الرحلة أُعطيت لسائق آخر أو أُلغيت. لا تذهب للرحلة، واتصل بالمكتب.</p></details>

 <details><summary>نسيت أن أضغط «إنهاء الرحلة»</summary>
  <p>افتح رابط الرحلة وأنهِها الآن بصورة جديدة. إذا لم تستطع، اتصل بالمكتب: المكتب يمكنه إنهاء الرحلة عنك، لكنها تُسجّل أنها أُنهيت من المكتب وليس منك. ولن تستطيع بدء رحلة جديدة حتى تُنهى.</p></details>

 <details><summary>كتبت رقم كيلومترات خطأ وضغطت الزر</summary>
  <p>لا يمكنك تعديله من الرابط بعد الضغط. أخبر المكتب بالرقم الصحيح، فالصورة محفوظة عندهم للمراجعة.</p></details>

 <details><summary>صفحة الفواتير تقول «<bdi dir="ltr">This link no longer works</bdi>»</summary>
  <p>الرحلة أُلغيت أو أُعطيت لسائق آخر. اسأل المكتب، أو سلّم الفواتير الأصلية لقسم الحسابات مباشرة.</p></details>

 <div class="call"><strong>أي مشكلة أخرى؟</strong><p style="margin:6px 0 0">اتصل بالمكتب، ولا تبدأ الرحلة أو تنهيها بأرقام لست متأكداً منها.</p></div>
</section>
</main>

@verbatim
<script>
{
 const tabs=['trip','bills','help'];
 const show=()=>{
  const h=location.hash.slice(1);const t=tabs.includes(h)?h:'trip';
  document.querySelectorAll('[data-sec]').forEach(s=>{s.hidden=s.dataset.sec!==t});
  document.querySelectorAll('nav a').forEach(a=>{if(a.dataset.tab===t)a.setAttribute('aria-current','page');else a.removeAttribute('aria-current')});
 };
 window.addEventListener('hashchange',()=>{show();window.scrollTo({top:0})});
 show();
}
</script>
@endverbatim
</body>
</html>
