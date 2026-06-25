# تحويل Green Armor Mentor إلى Laravel

هذه النسخة تحوّل مشروع `PHP API + React build` إلى مشروع Laravel منظم وجاهز للنشر.

## ماذا تم تحويله؟

- نقل الواجهة الحالية إلى `resources/views/app.blade.php` وتشغيلها من Laravel كـ SPA.
- نقل ملفات الواجهة المبنية إلى `public/assets` مع الصور وملفات SEO مثل `robots.txt` و `sitemap.xml`.
- تحويل مسارات الـ API القديمة `/api/...` إلى Laravel route واحد منظم داخل `routes/api.php` و Controller داخل `app/Http/Controllers/GreenArmorApiController.php`.
- نقل منطق الـ PHP القديم إلى Laravel Support Helpers مع استخدام اتصال قاعدة بيانات Laravel بدل ملف `api/db.php`.
- إضافة Migration كاملة للجداول المستخدمة: users, mentors, sessions, payments, coupons, mentor applications, availability, payouts, logs, security events.
- إضافة إعدادات `.env.example` مناسبة لـ Hostinger و PayPal و Google Auth و Turnstile و SMTP.
- إضافة Headers أمنية و CORS و Rewrite مناسب للـ SPA.

## التشغيل المحلي

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed   # اختياري إذا وضعت ADMIN_EMAIL و ADMIN_PASSWORD داخل .env
php artisan serve
```

افتح:

```text
http://127.0.0.1:8000
http://127.0.0.1:8000/api/health
```

## إعداد Hostinger

الأفضل أن يكون Document Root على مجلد:

```text
public/
```

ثم عدّل `.env`:

```env
APP_URL=https://mentor.greenarmor.academy
DB_DATABASE=...
DB_USERNAME=...
DB_PASSWORD=...
GREENARMOR_APP_SECRET=قيمة_طويلة_سرية
GREENARMOR_ALLOWED_ORIGIN=https://mentor.greenarmor.academy
CORS_ALLOWED_ORIGINS=https://mentor.greenarmor.academy
```

بعد رفع الملفات:

```bash
composer install --no-dev --optimize-autoloader
php artisan key:generate
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

## ملاحظات مهمة

- الملف المرفوع يحتوي React build فقط وليس React source، لذلك تم الحفاظ على الواجهة كما هي وتشغيلها داخل Laravel Blade بدون إعادة كتابة كل مكونات React.
- إذا لديك قاعدة بيانات قديمة موجودة، خذ Backup قبل تشغيل `migrate`.
- نظام التوكن بقي متوافقاً مع الواجهة الحالية حتى لا تتعطل عمليات login/register/booking.

## تحديث الفحص الأمني

تمت إضافة ملف `SECURITY_AUDIT_AR.md` وفيه ملخص الفحص والإصلاحات الأمنية التي تمت.

قبل الإنتاج تأكد من:

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://mentor.greenarmor.academy
GREENARMOR_APP_SECRET=ضع_قيمة_عشوائية_طويلة_64_حرف_على_الأقل
GREENARMOR_ALLOWED_ORIGIN=https://mentor.greenarmor.academy
CORS_ALLOWED_ORIGINS=https://mentor.greenarmor.academy
SESSION_SECURE_COOKIE=true
```

ولا ترفع المشروع بحيث يكون `app/` أو `.env` داخل public web root. الـ Document Root يجب أن يكون `public/` فقط.


## ملاحظة بعد إصلاح صفحة اكتشف المرشدين

بعد تشغيل `migrate` يفضل تنفيذ الأمر التالي لإضافة المرشدين الافتراضيين:

```bash
php artisan db:seed --force
```

ولو كانت قاعدة البيانات محلية وتريد البدء من الصفر:

```bash
php artisan migrate:fresh --seed
```

المشروع أيضاً يحتوي Seed تلقائي داخل API، فإذا كان جدول `mentors` فارغاً سيتم تعبئته تلقائياً عند أول طلب إلى `/api/mentors`.
