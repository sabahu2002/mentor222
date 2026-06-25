# ملف التجهيز النهائي لمشروع GREEN ARMOR Laravel

هذا الملف يوضح بالضبط ما يلزم لتجهيز المشروع بعد التحويل إلى Laravel، مع ملاحظات الفحص النهائي من ناحية التشغيل والأمان.

---

## 1) نتيجة التدقيق النهائي

تمت إعادة فحص النسخة النهائية بعد آخر تعديلات، وتم التحقق من النقاط التالية:

- بنية Laravel الأساسية موجودة.
- ملفات `routes/web.php` و `routes/api.php` مربوطة عبر `RouteServiceProvider`.
- الواجهة الحالية تعمل كـ SPA من خلال `resources/views/app.blade.php`.
- ملفات الواجهة موجودة داخل `public/assets`.
- ملفات SEO والصور موجودة داخل `public`.
- ملف `.env` الحقيقي غير موجود داخل المشروع، الموجود فقط `.env.example`.
- فحص PHP syntax لجميع ملفات PHP ناجح.
- لا يوجد استخدام واضح لدوال خطرة مثل `eval`, `system`, `shell_exec`, `passthru`, `proc_open`, `popen`, `unserialize`.
- تم إصلاح مشكلة إرسال إيميلات الحجز/تأكيد الدفع الناتجة عن استخدام متغير غير موجود.
- تم إضافة ملف `.htaccess` في جذر المشروع كطبقة حماية إضافية في حال تم ضبط Document Root بالخطأ على جذر المشروع بدلاً من `public`.
- تم إضافة/تثبيت حماية `public/.htaccess` لمنع الوصول للملفات الحساسة عند سوء الإعداد.
- تم تشديد الدفع عبر PayPal بحيث يتم التحقق من الجلسة والمستخدم والمبلغ والعملة قبل اعتماد الدفع.
- تم منع المستخدم العادي من تعديل حالة الدفع أو حالة الجلسة يدويًا.
- تم ضبط CORS على دومين محدد وليس wildcard.
- تم إضافة Security Headers مثل CSP و HSTS و X-Frame-Options و nosniff.

ملاحظة مهمة: لم يتم تشغيل `composer install` داخل بيئة الفحص لأن Composer غير مثبت هنا، لذلك يلزم تنفيذ خطوات Composer على السيرفر أو محليًا قبل رفع المشروع للإنتاج.

---

## 2) المتطلبات اللازمة قبل الرفع

يجب توفر التالي على الاستضافة أو بيئة التشغيل:

1. PHP إصدار 8.2 أو أعلى.
2. Composer.
3. MySQL أو MariaDB.
4. صلاحية SSH أو Terminal في Hostinger، أو تجهيز مجلد `vendor` محليًا ثم رفعه.
5. تفعيل SSL على الدومين أو السب دومين.
6. ضبط Document Root على مجلد `public` داخل المشروع.

امتدادات PHP المطلوبة غالبًا:

```text
pdo_mysql
mbstring
openssl
curl
fileinfo
tokenizer
xml
ctype
json
bcmath
zip
```

---

## 3) مكان رفع المشروع الصحيح

الأفضل أن يكون المشروع خارج `public_html` إن أمكن، مثل:

```text
/home/USERNAME/greenarmor_laravel
```

ثم يكون Document Root للدومين أو السب دومين على:

```text
/home/USERNAME/greenarmor_laravel/public
```

إذا لم تستطع وضع المشروع خارج `public_html`، ارفعه مثلًا إلى:

```text
/home/USERNAME/public_html/greenarmor_laravel
```

واجعل Document Root على:

```text
/home/USERNAME/public_html/greenarmor_laravel/public
```

الأهم: لا تجعل Document Root على جذر المشروع نفسه. يجب أن يكون على `public` فقط.

---

## 4) أوامر التجهيز الأساسية

بعد فك الضغط والدخول إلى مجلد المشروع:

```bash
cd /path/to/greenarmor_laravel
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

بعدها افتح ملف `.env` وعدّل القيم المطلوبة كما هو موضح في القسم التالي.

---

## 5) إعداد ملف `.env` المطلوب للإنتاج

هذه أهم القيم التي يجب ضبطها:

```env
APP_NAME="Green Armor Mentor"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://mentor.greenarmor.academy
APP_TIMEZONE=Asia/Jerusalem
APP_LOCALE=ar
APP_FALLBACK_LOCALE=en

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=اسم_قاعدة_البيانات
DB_USERNAME=اسم_مستخدم_قاعدة_البيانات
DB_PASSWORD=كلمة_مرور_قاعدة_البيانات

GREENARMOR_ALLOWED_ORIGIN=https://mentor.greenarmor.academy
CORS_ALLOWED_ORIGINS=https://mentor.greenarmor.academy

SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
```

بعد تنفيذ `php artisan key:generate` سيتم تعبئة `APP_KEY` تلقائيًا.

---

## 6) توليد GREENARMOR_APP_SECRET

هذه قيمة مهمة لتوقيع توكنات الدخول. يجب ألا تبقى على القيمة الافتراضية.

نفّذ الأمر التالي:

```bash
php -r "echo bin2hex(random_bytes(32));"
```

انسخ الناتج وضعه في `.env`:

```env
GREENARMOR_APP_SECRET=ضع_الناتج_هنا
```

يجب أن تكون القيمة طويلة وعشوائية. لا تستخدم كلمة سهلة أو قصيرة.

---

## 7) إعداد قاعدة البيانات

أنشئ قاعدة بيانات MySQL من Hostinger ثم ضع بياناتها في `.env`.

بعد ذلك نفّذ:

```bash
php artisan migrate --force
```

إذا أردت إنشاء حساب أدمن تلقائيًا، ضع هذه القيم في `.env` قبل تشغيل seeder:

```env
ADMIN_EMAIL=admin@greenarmor.academy
ADMIN_PASSWORD=كلمة_مرور_قوية_جداً
ADMIN_NAME="Green Armor Admin"
```

ثم نفّذ:

```bash
php artisan db:seed --force
```

بعد الدخول للأدمن، غيّر كلمة المرور إذا لزم.

---

## 8) إعداد البريد الإلكتروني

لإرسال رسائل تفعيل الحساب واستعادة كلمة المرور وإشعارات الحجز، اضبط البريد:

```env
MAIL_MAILER=smtp
MAIL_HOST=smtp.hostinger.com
MAIL_PORT=587
MAIL_USERNAME=البريد_الرسمي
MAIL_PASSWORD=كلمة_مرور_البريد
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=no-reply@greenarmor.academy
MAIL_FROM_NAME="Green Armor Mentor"
SEND_PASSWORD_RESET_EMAIL=auto
SEND_VERIFICATION_EMAIL=auto
EMAIL_VERIFICATION_MINUTES=30
```

إذا فشل SMTP، يحاول النظام استخدام دالة `mail()` كحل احتياطي، لكن الأفضل ضبط SMTP بشكل صحيح.

---

## 9) إعداد PayPal

للتجربة استخدم:

```env
PAYPAL_MODE=sandbox
PAYPAL_CLIENT_ID=Sandbox_Client_ID
PAYPAL_CLIENT_SECRET=Sandbox_Client_Secret
PAYPAL_CURRENCY=USD
```

للإنتاج بعد التأكد من كل شيء:

```env
PAYPAL_MODE=live
PAYPAL_CLIENT_ID=Live_Client_ID
PAYPAL_CLIENT_SECRET=Live_Client_Secret
PAYPAL_CURRENCY=USD
```

مهم: لا تعتمد الدفع إلا بعد اختبار عملية حجز كاملة من البداية للنهاية.

---

## 10) إعداد Google Login اختياري

إذا ستستخدم تسجيل الدخول عبر Google، ضع:

```env
GOOGLE_CLIENT_ID=Google_OAuth_Client_ID
```

إذا بقي فارغًا، لا تعتمد ميزة Google Login في الإنتاج.

---

## 11) إعداد Cloudflare Turnstile اختياري لكن مستحسن

لتقليل التسجيلات الوهمية ومحاولات brute force:

```env
TURNSTILE_ENABLED=true
TURNSTILE_SITE_KEY=Site_Key
TURNSTILE_SECRET_KEY=Secret_Key
```

إذا لم تجهزه بعد، اتركه:

```env
TURNSTILE_ENABLED=false
```

---

## 12) صلاحيات المجلدات

تأكد أن Laravel يستطيع الكتابة داخل:

```text
storage
bootstrap/cache
```

أوامر شائعة:

```bash
chmod -R 775 storage bootstrap/cache
```

في بعض استضافات Hostinger قد تحتاج 755 بدل 775 حسب إعدادات السيرفر.

---

## 13) أوامر التحسين بعد ضبط `.env`

بعد ضبط الإعدادات وتشغيل migration:

```bash
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan cache:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

إذا عدّلت `.env` لاحقًا، نفّذ:

```bash
php artisan config:clear
php artisan config:cache
```

---

## 14) اختبارات بعد الرفع

افتح هذه الروابط وتأكد من النتائج:

```text
https://mentor.greenarmor.academy/
https://mentor.greenarmor.academy/api/health
https://mentor.greenarmor.academy/api/security/config
```

اختبر يدويًا:

1. فتح الصفحة الرئيسية.
2. إنشاء حساب جديد.
3. وصول إيميل التفعيل.
4. تسجيل الدخول بعد التفعيل.
5. عرض المرشدين.
6. إنشاء حجز.
7. إنشاء PayPal Order في وضع sandbox.
8. إتمام الدفع sandbox.
9. ظهور الجلسة كـ paid/confirmed.
10. دخول الأدمن ومراجعة الحجوزات والمدفوعات.

---

## 15) قائمة أمان نهائية قبل الإنتاج

لا تنشر المشروع قبل التأكد من التالي:

```text
APP_ENV=production
APP_DEBUG=false
APP_URL=https://mentor.greenarmor.academy
GREENARMOR_APP_SECRET عشوائي وقوي
GREENARMOR_ALLOWED_ORIGIN ليس *
CORS_ALLOWED_ORIGINS ليس *
SESSION_SECURE_COOKIE=true
Document Root = public فقط
SSL مفعل
PayPal live مضبوط فقط عند الإطلاق الحقيقي
بيانات قاعدة البيانات ليست داخل أي ملف عام
ملف .env غير قابل للوصول من المتصفح
```

اختبار مهم جدًا:

افتح في المتصفح:

```text
https://mentor.greenarmor.academy/.env
https://mentor.greenarmor.academy/composer.json
https://mentor.greenarmor.academy/routes/web.php
```

يجب أن تظهر 403 أو 404، وليس محتوى الملفات.

---

## 16) ملاحظات مهمة عن النسخة الحالية

- الواجهة React الموجودة في المشروع هي Build جاهز، وليست Source Code كامل. لذلك تم تشغيلها داخل Laravel كما هي.
- أي تعديل عميق على الواجهة لاحقًا يحتاج ملفات React الأصلية قبل البناء، وليس ملفات `assets` فقط.
- النظام يستخدم JWT بسيط موقّع بـ `GREENARMOR_APP_SECRET`، لذلك سر التوقيع مهم جدًا.
- التوكن مخزن في `localStorage` داخل الواجهة الحالية. هذا مقبول كبداية، لكن مستقبلاً الأفضل تحويله إلى HttpOnly Secure Cookie لتقليل أثر XSS.
- لم أجد استخدامًا واضحًا لـ `dangerouslySetInnerHTML` أو `innerHTML` داخل build الحالي، وهذا يقلل خطر XSS من الواجهة، لكن يجب الاستمرار بتجنب عرض مدخلات المستخدم كـ HTML.
- لا يوجد رفع ملفات في النسخة الحالية، لذلك لا يوجد خطر file upload مباشر.
- الدفع لا يعتمد على قيمة قادمة من الواجهة فقط؛ يتم إعادة حساب السعر من السيرفر والتحقق من PayPal capture.

---

## 17) عند ظهور خطأ 500

نفّذ مؤقتًا فقط للفحص:

```env
APP_DEBUG=true
```

ثم:

```bash
php artisan config:clear
```

افتح الصفحة وشاهد الخطأ، ثم بعد إصلاحه أرجع فورًا:

```env
APP_DEBUG=false
```

ثم:

```bash
php artisan config:cache
```

لا تترك `APP_DEBUG=true` في الإنتاج.

---

## 18) ترتيب التنفيذ المختصر

```bash
cd /path/to/greenarmor_laravel
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
php -r "echo bin2hex(random_bytes(32));"
# ضع الناتج في GREENARMOR_APP_SECRET داخل .env
# عدّل بيانات قاعدة البيانات والبريد والدومين وPayPal داخل .env
php artisan migrate --force
php artisan db:seed --force
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan cache:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
chmod -R 775 storage bootstrap/cache
```

ثم اضبط Document Root على:

```text
/path/to/greenarmor_laravel/public
```

---

## 19) الخلاصة

النسخة النهائية جاهزة كبنية Laravel محسّنة ومشددة أمنيًا، لكن يلزم تنفيذ خطوات التجهيز أعلاه على السيرفر، خصوصًا:

1. `composer install`.
2. ضبط `.env`.
3. توليد `APP_KEY` و `GREENARMOR_APP_SECRET`.
4. تشغيل `migrate`.
5. ضبط Document Root على `public`.
6. اختبار التسجيل والبريد والدفع قبل الإطلاق الحقيقي.
