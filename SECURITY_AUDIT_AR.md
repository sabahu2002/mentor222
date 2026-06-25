# تقرير فحص أمني مختصر - Green Armor Laravel

## ما تم تدقيقه
- بنية Laravel والمسارات.
- Authentication/JWT.
- صلاحيات المستخدم/الأدمن.
- PayPal capture flow.
- CORS و Security Headers.
- Password reset و Email verification.
- SQL Injection و prepared statements.
- تسريب الأسرار داخل الملفات العامة.

## إصلاحات تمت في هذه النسخة
1. إصلاح Bug إرسال البريد في روابط التفعيل واستعادة كلمة المرور.
2. إصلاح `stdClass` داخل Controller namespaced حتى لا يحدث Runtime Error.
3. منع المستخدم العادي من تعديل `paymentStatus` أو `status` أو `meetingLink` مباشرة على الجلسة. هذه الحقول أصبحت للأدمن/السيرفر فقط.
4. جعل عملة الحجز من إعدادات السيرفر فقط، وليس من طلب العميل.
5. إضافة تحقق أن PayPal order مرتبط بنفس الجلسة والمستخدم قبل اعتماد الدفع.
6. التحقق من قيمة PayPal المدفوعة والعملة و `reference_id` قبل تحويل الجلسة إلى paid.
7. تشديد JWT: مدة صحيحة 14 يوم، فحص `alg=HS256`، وفحص `nbf/exp`.
8. منع استخدام `GREENARMOR_APP_SECRET` ضعيف أو افتراضي لتوقيع التوكنات.
9. إزالة CORS wildcard من JSON API والاعتماد على Origin مسموح من `.env`.
10. إضافة CSP و HSTS و X-Frame-Options و Permissions-Policy و nosniff.
11. تقليل خطر spoofing عبر عدم الاعتماد على `X-Forwarded-For` مباشرة داخل `client_ip`.
12. إضافة Laravel API throttle على مستوى المسارات.

## ملاحظات قبل الإنتاج
- اجعل `APP_DEBUG=false` دائماً.
- غيّر `GREENARMOR_APP_SECRET` إلى قيمة عشوائية قوية بطول 64 حرف أو أكثر.
- فعّل Turnstile في الإنتاج للنماذج الحساسة: register/login/forgot/reset.
- اضبط `GREENARMOR_ALLOWED_ORIGIN` و `CORS_ALLOWED_ORIGINS` على دومينك فقط.
- Document Root يجب أن يكون `public/` فقط.
- نفّذ `composer install --no-dev --optimize-autoloader` ثم `php artisan migrate --force`.
- خذ Backup قبل أي migration على قاعدة بيانات قديمة.

## حدود الفحص
تم فحص الكود Static/Syntax داخل البيئة المتاحة. لم يتم تشغيل Laravel فعلياً مع Composer و MySQL لأن Composer غير مثبت داخل بيئة الفحص.
