# تجهيز المشروع للرفع على GitHub و Hostinger

هذه النسخة جاهزة للرفع على GitHub كـ Laravel Project.

## 1) ما الذي يُرفع على GitHub؟
ارفع كل ملفات المشروع ما عدا الملفات التي يمنعها `.gitignore` مثل:

- `.env`
- `vendor/`
- `node_modules/`
- ملفات logs
- ملفات cache المؤقتة

تمت إضافة ملفات `.gitkeep` داخل مجلدات Laravel الفارغة حتى تظهر على GitHub، خصوصًا:

```text
storage/app/public/.gitkeep
storage/framework/cache/data/.gitkeep
storage/framework/sessions/.gitkeep
storage/framework/views/.gitkeep
storage/framework/testing/.gitkeep
storage/logs/.gitkeep
bootstrap/cache/.gitkeep
```

## 2) أوامر Git المحلية

```bash
git init
git add .
git commit -m "Initial Laravel deployment-ready version"
git branch -M main
git remote add origin YOUR_GITHUB_REPO_URL
git push -u origin main
```

## 3) النشر على سب دومين في Hostinger

أنشئ سب دومين من hPanel، مثال:

```text
mentor.greenarmor.academy
```

ثم اربط GitHub deployment بمجلد السب دومين، وغالبًا يكون مثل:

```text
public_html/mentor
```

لكن مهم جدًا أن يكون Document Root الفعلي للموقع على مجلد Laravel:

```text
public/
```

إذا لم يسمح Hostinger بتغيير Document Root للسب دومين إلى `public/`، استخدم طريقة رفع المشروع خارج public_html أو انقل محتويات `public/` إلى فولدر السب دومين مع تعديل مسارات `index.php`. الأفضل أمنيًا دائمًا أن يكون الجذر العام هو `public/` فقط.

## 4) بعد أول Deploy على Hostinger

ادخل SSH داخل مجلد المشروع وشغّل:

```bash
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
php artisan migrate --force
php artisan db:seed --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
```

## 5) إعدادات `.env` الأساسية للإنتاج

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://mentor.greenarmor.academy

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=YOUR_DB_NAME
DB_USERNAME=YOUR_DB_USER
DB_PASSWORD=YOUR_DB_PASSWORD

GREENARMOR_APP_SECRET=ضع_قيمة_عشوائية_قوية_64_حرف_على_الأقل
GREENARMOR_ALLOWED_ORIGIN=https://mentor.greenarmor.academy
CORS_ALLOWED_ORIGINS=https://mentor.greenarmor.academy
GREENARMOR_STRICT_AVAILABILITY=false

SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
```

## 6) الصلاحيات المطلوبة

```bash
chmod -R 775 storage bootstrap/cache
```

إذا ظهر خطأ صلاحيات على Hostinger، اجعل الصلاحيات حسب المستخدم الذي يعمل عليه PHP/Apache في حسابك.

## 7) ملاحظات مهمة

- لا ترفع `.env` إلى GitHub.
- لا ترفع `vendor/` إلى GitHub.
- بعد كل Deploy جديد، قد تحتاج تشغيل:

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
```

- الووردبريس لا يتأثر إذا كان Laravel على سب دومين وفولدر وقاعدة بيانات مستقلين.
