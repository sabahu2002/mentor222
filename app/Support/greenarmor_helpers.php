<?php

use Illuminate\Support\Facades\DB;

if (!function_exists('cfg')) {
function cfg(): array {
    return config('greenarmor', []);
}
}

if (!function_exists('db')) {
function db(): PDO {
    try {
        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        return $pdo;
    } catch (Throwable $e) {
        $debug = (bool) config('app.debug');
        $message = 'تعذر الاتصال بقاعدة البيانات. تأكد من إعدادات .env ثم نفّذ php artisan migrate.';
        if ($debug) $message .= ' التفاصيل: ' . $e->getMessage();
        json_response(['error' => $message], 500);
    }
}
}


function greenarmor_is_production(): bool {
    return (string)config('app.env', 'production') === 'production';
}

function app_signing_secret(): string {
    $secret = (string)(cfg()['app_secret'] ?? '');
    $weak = ['', 'change-this-secret', 'CHANGE_ME', 'CHANGE_THIS_TO_A_LONG_RANDOM_64_CHAR_SECRET'];
    if (in_array($secret, $weak, true) || strlen($secret) < 32) {
        bad_request('GREENARMOR_APP_SECRET غير مضبوط أو ضعيف. أنشئ قيمة عشوائية طويلة داخل .env قبل تفعيل تسجيل الدخول.', 500);
    }
    return $secret;
}

function allowed_cors_origin(): string {
    $origin = request()->headers->get('Origin', '');
    $raw = (string)(cfg()['allowed_origin'] ?? config('app.url', ''));
    $allowed = array_values(array_filter(array_map('trim', explode(',', $raw))));
    $allowed = array_filter($allowed, fn($v) => $v !== '*');
    if ($origin !== '' && in_array($origin, $allowed, true)) return $origin;
    return $allowed[0] ?? (string)config('app.url', '');
}

function json_response($data, int $status = 200): void {
    $origin = allowed_cors_origin();
    throw new \Illuminate\Http\Exceptions\HttpResponseException(
        response()->json($data, $status, [
            'Access-Control-Allow-Origin' => $origin,
            'Vary' => 'Origin',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type, X-Requested-With',
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
}
function bad_request(string $message, int $status = 400): void { json_response(['error' => $message], $status); }
function input_json(): array {
    $request = request();
    $data = $request->json()->all();
    if (is_array($data) && !empty($data)) return $data;
    $raw = $request->getContent();
    if (!$raw) return [];
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}
function uuid(): string {
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}
function b64url(string $data): string { return rtrim(strtr(base64_encode($data), '+/', '-_'), '='); }
function b64url_decode_safe(string $data): string|false { $remainder = strlen($data) % 4; if ($remainder) $data .= str_repeat('=', 4 - $remainder); return base64_decode(strtr($data, '-_', '+/'), true); }
function make_token(array $user): string {
    $secret = app_signing_secret();
    $header = b64url(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $payload = b64url(json_encode([
        'sub' => $user['id'],
        'email' => $user['email'],
        'role' => $user['role'] ?? 'user',
        'iat' => time(),
        'nbf' => time() - 30,
        'exp' => time() + 14 * 24 * 60 * 60,
    ]));
    $sig = b64url(hash_hmac('sha256', "$header.$payload", $secret, true));
    return "$header.$payload.$sig";
}
function verify_token(?string $token): ?array {
    if (!$token) return null;
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    [$header, $payload, $sig] = $parts;
    $decodedHeader = b64url_decode_safe($header);
    $decodedPayload = b64url_decode_safe($payload);
    if ($decodedHeader === false || $decodedPayload === false) return null;
    $headerData = json_decode($decodedHeader, true);
    if (!is_array($headerData) || ($headerData['alg'] ?? '') !== 'HS256') return null;
    $expected = b64url(hash_hmac('sha256', "$header.$payload", app_signing_secret(), true));
    if (!hash_equals($expected, $sig)) return null;
    $data = json_decode($decodedPayload, true);
    if (!$data || ($data['exp'] ?? 0) < time() || (($data['nbf'] ?? 0) > time() + 30)) return null;
    return $data;
}
function current_user(): ?array {
    $auth = request()->headers->get('Authorization', $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/Bearer\s+(.*)$/i', $auth, $m)) {
        $payload = verify_token(trim($m[1]));
        if (!$payload) return null;
        $stmt = db()->prepare('SELECT id,email,name,role,country,cybersecurity_track,learning_goal,linkedin_url,paypal_email,status,email_verified_at,mentor_approval_status,google_id,created_at FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$payload['sub']]);
        return $stmt->fetch() ?: null;
    }
    return null;
}
function require_user(): array {
    $u = current_user();
    if (!$u) bad_request('Unauthorized', 401);
    return $u;
}
function require_verified_user(): array {
    $u = require_user();
    if (($u['role'] ?? '') !== 'admin' && (empty($u['email_verified_at']) || ($u['status'] ?? 'pending') !== 'active')) {
        bad_request('يرجى تفعيل حسابك من الرابط المرسل إلى بريدك الإلكتروني قبل المتابعة.', 403);
    }
    return $u;
}
function public_user(array $u): array {
    return [
        'id' => $u['id'], 'email' => $u['email'], 'name' => $u['name'] ?? '', 'role' => $u['role'] ?? 'user',
        'country' => $u['country'] ?? '', 'cybersecurityTrack' => $u['cybersecurity_track'] ?? '',
        'learningGoal' => $u['learning_goal'] ?? '', 'linkedinUrl' => $u['linkedin_url'] ?? '', 'paypalEmail' => $u['paypal_email'] ?? '', 'googleId' => $u['google_id'] ?? null, 'mentorApprovalStatus' => $u['mentor_approval_status'] ?? '', 'status' => $u['status'] ?? 'active', 'emailVerifiedAt' => $u['email_verified_at'] ?? null, 'created' => $u['created_at'] ?? null,
    ];
}
function decode_json_field($value, $fallback = []) {
    if ($value === null || $value === '') return $fallback;
    $decoded = json_decode($value, true);
    return is_array($decoded) ? $decoded : $fallback;
}
function mentor_out(array $m): array {
    return [
        'id' => $m['id'],
        'nameAr' => $m['name_ar'],
        'nameEn' => $m['name_en'],
        'name' => $m['name_en'] ?: $m['name_ar'],
        'jobTitle' => $m['specialty'],
        'specialty' => $m['specialty'],
        'level' => $m['level'] ?? 'all',
        'experienceYears' => (int)$m['experience_years'],
        'certifications' => decode_json_field($m['certifications'], []),
        'bioAr' => $m['bio_ar'],
        'languages' => decode_json_field($m['languages'], []),
        'hourlyRate' => (float)$m['hourly_rate'],
        'pricePerMonth' => (float)$m['hourly_rate'],
        'rating' => (float)$m['rating'],
        'reviewCount' => (int)$m['review_count'],
        'availability' => decode_json_field($m['availability'], []),
        'companyHistory' => decode_json_field($m['company_history'], []),
        'company' => implode(', ', decode_json_field($m['company_history'], [])),
        'skills' => $m['specialty'],
        'responseTimeAr' => $m['response_time_ar'],
        'image' => $m['image'],
        'sessionPricing' => decode_json_field($m['session_pricing'], new \stdClass()),
        'commissionPercent' => isset($m['commission_percent']) ? (float)$m['commission_percent'] : 70.0,
        // PayPal email is intentionally not exposed in public mentor API responses.
        'created' => $m['created_at'],
        'updated' => $m['updated_at'],
    ];
}
function session_out(array $s): array {
    return [
        'id' => $s['id'], 'userId' => $s['user_id'], 'mentorId' => $s['mentor_id'],
        'sessionDate' => $s['session_date'], 'sessionTime' => $s['session_time'], 'timezone' => $s['timezone'] ?? '', 'notes' => $s['notes'],
        'sessionTypeId' => $s['session_type_id'], 'sessionTitle' => $s['session_title'],
        'durationMinutes' => (int)$s['duration_minutes'], 'amount' => (float)$s['amount'], 'currency' => $s['currency'],
        'paymentStatus' => $s['payment_status'], 'status' => $s['status'],
        'meetingPlatform' => $s['meeting_platform'], 'meetingLink' => $s['meeting_link'],
        'mentorCommissionPercent' => (float)($s['mentor_commission_percent'] ?? 0),
        'mentorEarningAmount' => (float)($s['mentor_earning_amount'] ?? 0),
        'platformFeeAmount' => (float)($s['platform_fee_amount'] ?? 0),
        'payoutStatus' => $s['payout_status'] ?? 'unpaid',
        'payoutPaidAt' => $s['payout_paid_at'] ?? null,
        'created' => $s['created_at'], 'updated' => $s['updated_at'],
    ];
}




function normalize_paypal_email($value): string {
    $email = clean_email($value ?? '');
    if ($email === '') return '';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        bad_request('بريد PayPal غير صالح. أدخل بريداً إلكترونياً صحيحاً.');
    }
    return $email;
}

function normalize_linkedin_url($value): string {
    $url = clean_string($value ?? '', 500);
    if ($url === '') return '';
    if (!preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
    }
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        bad_request('رابط LinkedIn غير صالح. أدخل رابطاً صحيحاً يبدأ بـ https://www.linkedin.com/in/');
    }
    $host = strtolower(parse_url($url, PHP_URL_HOST) ?: '');
    if (!preg_match('/(^|\.)linkedin\.com$/', $host)) {
        bad_request('رابط LinkedIn يجب أن يكون من linkedin.com');
    }
    return $url;
}


function default_greenarmor_mentors(): array {
    $plans = [
        'intro-30' => ['price' => 40, 'currency' => 'USD'],
        'mentor-60' => ['price' => 75, 'currency' => 'USD'],
        'mentor-120' => ['price' => 140, 'currency' => 'USD'],
    ];
    return [
        [
            'id'=>'m1','name_ar'=>'جهاد غبن','name_en'=>'Jehad Ghaben','specialty'=>'Penetration Testing','level'=>'advanced','experience_years'=>12,
            'certifications'=>[['name'=>'OSCP','date'=>'2018'],['name'=>'CISSP','date'=>'2020'],['name'=>'CEH','date'=>'2019']],
            'bio_ar'=>'خبير أمن سيبراني متخصص في اختبار الاختراق وتقييم الثغرات. يقدم إرشاداً عملياً يركز على التطبيق الفعلي والتحضير لمسارات اختبار الاختراق الاحترافية.',
            'languages'=>['Arabic','English'],'hourly_rate'=>120,'rating'=>4.9,'review_count'=>128,
            'availability'=>['Mon 18:00-22:00','Wed 18:00-22:00','Sat 10:00-15:00'],'company_history'=>['GREEN ARMOR Academy'],'response_time_ar'=>'خلال ساعتين','image'=>'/jehad-ghaben.jpg','session_pricing'=>$plans
        ],
        [
            'id'=>'m2','name_ar'=>'سارة القحطاني','name_en'=>'Sarah Al-Qahtani','specialty'=>'Cloud Security','level'=>'intermediate','experience_years'=>8,
            'certifications'=>[['name'=>'AWS Security Specialty','date'=>'2021'],['name'=>'CCSP','date'=>'2022']],
            'bio_ar'=>'مهندسة أمن سحابي تساعد المتدربين على فهم بنية السحابة وتأمينها، مع التركيز على AWS و Azure والممارسات العملية.',
            'languages'=>['Arabic','English'],'hourly_rate'=>90,'rating'=>4.8,'review_count'=>85,
            'availability'=>['Tue 17:00-20:00','Thu 17:00-20:00'],'company_history'=>['Cloud Security Consulting'],'response_time_ar'=>'خلال 4 ساعات','image'=>'https://images.unsplash.com/photo-1573496359142-b8d87734a5a2?q=80&w=256&h=256&auto=format&fit=crop','session_pricing'=>$plans
        ],
        [
            'id'=>'m3','name_ar'=>'أحمد الدوسري','name_en'=>'Ahmed Al-Dawsari','specialty'=>'SOC Analyst','level'=>'beginner','experience_years'=>6,
            'certifications'=>[['name'=>'CySA+','date'=>'2020'],['name'=>'GCIH','date'=>'2021']],
            'bio_ar'=>'قائد فريق عمليات أمنية يركز على تحليل السجلات، الاستجابة للحوادث، واستخدام أدوات SIEM بفعالية.',
            'languages'=>['Arabic'],'hourly_rate'=>75,'rating'=>4.7,'review_count'=>64,
            'availability'=>['Sun 19:00-23:00','Tue 19:00-23:00'],'company_history'=>['SOC Operations'],'response_time_ar'=>'خلال ساعة','image'=>'https://images.unsplash.com/photo-1472099645785-5658abf4ff4e?q=80&w=256&h=256&auto=format&fit=crop','session_pricing'=>$plans
        ],
        [
            'id'=>'m4','name_ar'=>'م. خالد الياسين','name_en'=>'Eng. Khalid Al-Yassin','specialty'=>'GRC','level'=>'all','experience_years'=>15,
            'certifications'=>[['name'=>'CISA','date'=>'2015'],['name'=>'CISM','date'=>'2016'],['name'=>'ISO 27001 Lead Auditor','date'=>'2018']],
            'bio_ar'=>'مستشار حوكمة ومخاطر وامتثال يساعد المتدربين على فهم المعايير الأمنية وبناء مسار إداري واستراتيجي في الأمن السيبراني.',
            'languages'=>['Arabic','English'],'hourly_rate'=>150,'rating'=>5.0,'review_count'=>210,
            'availability'=>['Mon 16:00-19:00','Wed 16:00-19:00'],'company_history'=>['GRC Consulting'],'response_time_ar'=>'خلال 24 ساعة','image'=>'https://images.unsplash.com/photo-1519085360753-af0119f7cbe7?q=80&w=256&h=256&auto=format&fit=crop','session_pricing'=>$plans
        ],
        [
            'id'=>'m5','name_ar'=>'نورة السالم','name_en'=>'Noura Al-Salem','specialty'=>'Malware Analysis','level'=>'advanced','experience_years'=>7,
            'certifications'=>[['name'=>'GREM','date'=>'2021'],['name'=>'FOR610','date'=>'2022']],
            'bio_ar'=>'باحثة في تحليل البرمجيات الخبيثة، تقدم جلسات في الهندسة العكسية وتحليل التهديدات للمستويات المتوسطة والمتقدمة.',
            'languages'=>['Arabic','English'],'hourly_rate'=>110,'rating'=>4.9,'review_count'=>42,
            'availability'=>['Fri 14:00-18:00','Sat 14:00-18:00'],'company_history'=>['Threat Research'],'response_time_ar'=>'خلال 3 ساعات','image'=>'https://images.unsplash.com/photo-1580489944761-15a19d654956?q=80&w=256&h=256&auto=format&fit=crop','session_pricing'=>$plans
        ],
        [
            'id'=>'m6','name_ar'=>'عمر الشمري','name_en'=>'Omar Al-Shammari','specialty'=>'Network Security','level'=>'beginner','experience_years'=>10,
            'certifications'=>[['name'=>'CCNP Security','date'=>'2017'],['name'=>'PCNSE','date'=>'2019']],
            'bio_ar'=>'خبير أمن شبكات يركز على تصميم البنى التحتية الآمنة، الجدران النارية، وبناء أساس قوي قبل التخصص الأمني.',
            'languages'=>['Arabic'],'hourly_rate'=>85,'rating'=>4.6,'review_count'=>93,
            'availability'=>['Sun 18:00-21:00','Thu 18:00-21:00'],'company_history'=>['Network Security'],'response_time_ar'=>'خلال ساعتين','image'=>'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?q=80&w=256&h=256&auto=format&fit=crop','session_pricing'=>$plans
        ],
        [
            'id'=>'m7','name_ar'=>'فاطمة المطيري','name_en'=>'Fatima Al-Mutairi','specialty'=>'Application Security','level'=>'intermediate','experience_years'=>9,
            'certifications'=>[['name'=>'OSWE','date'=>'2022'],['name'=>'CWE','date'=>'2020']],
            'bio_ar'=>'متخصصة في أمن التطبيقات و DevSecOps، تساعد المطورين على كتابة أكواد آمنة ودمج الفحوصات الأمنية في دورة التطوير.',
            'languages'=>['Arabic','English'],'hourly_rate'=>100,'rating'=>4.8,'review_count'=>76,
            'availability'=>['Mon 19:00-22:00','Wed 19:00-22:00'],'company_history'=>['Application Security'],'response_time_ar'=>'خلال 5 ساعات','image'=>'https://images.unsplash.com/photo-1598550874175-4d0ef436c909?q=80&w=256&h=256&auto=format&fit=crop','session_pricing'=>$plans
        ],
        [
            'id'=>'m8','name_ar'=>'ياسر الغامدي','name_en'=>'Yasser Al-Ghamdi','specialty'=>'Digital Forensics','level'=>'advanced','experience_years'=>11,
            'certifications'=>[['name'=>'GCFA','date'=>'2018'],['name'=>'CHFI','date'=>'2019']],
            'bio_ar'=>'محقق جنائي رقمي يقدم تدريباً عملياً على استخراج الأدلة الرقمية وتحليلها وربطها بسيناريوهات الاستجابة للحوادث.',
            'languages'=>['Arabic','English'],'hourly_rate'=>130,'rating'=>4.9,'review_count'=>112,
            'availability'=>['Tue 20:00-23:00','Fri 20:00-23:00'],'company_history'=>['Digital Forensics'],'response_time_ar'=>'خلال ساعة','image'=>'https://images.unsplash.com/photo-1500648767791-00dcc994a43e?q=80&w=256&h=256&auto=format&fit=crop','session_pricing'=>$plans
        ],
        [
            'id'=>'m9','name_ar'=>'ريم العتيبي','name_en'=>'Reem Al-Otaibi','specialty'=>'Identity & Access Management','level'=>'intermediate','experience_years'=>6,
            'certifications'=>[['name'=>'CIAM','date'=>'2021']],
            'bio_ar'=>'متخصصة في إدارة الهوية والوصول IAM، تساعدك على فهم Active Directory و Okta و CyberArk بطريقة عملية.',
            'languages'=>['Arabic'],'hourly_rate'=>80,'rating'=>4.5,'review_count'=>34,
            'availability'=>['Sun 17:00-20:00','Mon 17:00-20:00'],'company_history'=>['IAM Projects'],'response_time_ar'=>'خلال 12 ساعة','image'=>'https://images.unsplash.com/photo-1544005313-94ddf0286df2?q=80&w=256&h=256&auto=format&fit=crop','session_pricing'=>$plans
        ],
        [
            'id'=>'m10','name_ar'=>'عبدالرحمن الزهراني','name_en'=>'Abdulrahman Al-Zahrani','specialty'=>'IoT Security','level'=>'advanced','experience_years'=>8,
            'certifications'=>[['name'=>'IoT Security Foundation','date'=>'2020']],
            'bio_ar'=>'باحث في أمن إنترنت الأشياء والأنظمة المدمجة، يقدم إرشاداً حول تأمين الأجهزة الذكية والأنظمة الصناعية ICS/SCADA.',
            'languages'=>['Arabic','English'],'hourly_rate'=>105,'rating'=>4.7,'review_count'=>58,
            'availability'=>['Wed 18:00-21:00','Sat 16:00-19:00'],'company_history'=>['IoT Security Research'],'response_time_ar'=>'خلال 6 ساعات','image'=>'https://images.unsplash.com/photo-1506794778202-cad84cf45f1d?q=80&w=256&h=256&auto=format&fit=crop','session_pricing'=>$plans
        ],
    ];
}

function default_availability_slots_for_mentor(string $mentorId): array {
    $map = [
        'm1' => [[1,'18:00','22:00'],[3,'18:00','22:00'],[6,'10:00','15:00']],
        'm2' => [[2,'17:00','20:00'],[4,'17:00','20:00']],
        'm3' => [[0,'19:00','23:00'],[2,'19:00','23:00']],
        'm4' => [[1,'16:00','19:00'],[3,'16:00','19:00']],
        'm5' => [[5,'14:00','18:00'],[6,'14:00','18:00']],
        'm6' => [[0,'18:00','21:00'],[4,'18:00','21:00']],
        'm7' => [[1,'19:00','22:00'],[3,'19:00','22:00']],
        'm8' => [[2,'20:00','23:00'],[5,'20:00','23:00']],
        'm9' => [[0,'17:00','20:00'],[1,'17:00','20:00']],
        'm10' => [[3,'18:00','21:00'],[6,'16:00','19:00']],
    ];
    return array_map(fn($s) => ['dayOfWeek'=>$s[0], 'startTime'=>$s[1], 'endTime'=>$s[2], 'timezone'=>'Asia/Jerusalem', 'isActive'=>true], $map[$mentorId] ?? []);
}

function ensure_default_mentors_seeded(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $stmt = db()->query("SELECT COUNT(*) c FROM mentors WHERE status='active'");
        $count = (int)($stmt->fetch()['c'] ?? 0);
        if ($count > 0) return;

        $mentorStmt = db()->prepare('INSERT INTO mentors (id,name_ar,name_en,specialty,level,experience_years,certifications,bio_ar,languages,hourly_rate,rating,review_count,availability,company_history,response_time_ar,image,session_pricing,status,commission_percent,paypal_email,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP) ON DUPLICATE KEY UPDATE status=VALUES(status), updated_at=CURRENT_TIMESTAMP');
        $availabilityStmt = db()->prepare('INSERT INTO mentor_availability (id,mentor_id,day_of_week,start_time,end_time,timezone,is_active,created_at,updated_at) VALUES (?,?,?,?,?,?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)');

        foreach (default_greenarmor_mentors() as $m) {
            $mentorStmt->execute([
                $m['id'], $m['name_ar'], $m['name_en'], $m['specialty'], $m['level'], (int)$m['experience_years'],
                json_encode($m['certifications'], JSON_UNESCAPED_UNICODE), $m['bio_ar'], json_encode($m['languages'], JSON_UNESCAPED_UNICODE),
                (float)$m['hourly_rate'], (float)$m['rating'], (int)$m['review_count'], json_encode($m['availability'], JSON_UNESCAPED_UNICODE),
                json_encode($m['company_history'], JSON_UNESCAPED_UNICODE), $m['response_time_ar'], $m['image'],
                json_encode($m['session_pricing'], JSON_UNESCAPED_UNICODE), 'active', 70.00, ''
            ]);
            foreach (default_availability_slots_for_mentor($m['id']) as $slot) {
                $availabilityStmt->execute([uuid(), $m['id'], $slot['dayOfWeek'], $slot['startTime'] . ':00', $slot['endTime'] . ':00', $slot['timezone'], $slot['isActive'] ? 1 : 0]);
            }
        }
        log_activity('default_mentors_seeded', null, 'mentor', '', ['count'=>count(default_greenarmor_mentors())]);
    } catch (Throwable $e) {
        // Do not block the whole API if the database was not migrated yet. The setup guide covers php artisan migrate.
    }
}

function ensure_user_profile_columns(): void {
    foreach ([
        'ALTER TABLE users ADD COLUMN linkedin_url TEXT NULL',
        "ALTER TABLE users ADD COLUMN paypal_email VARCHAR(190) DEFAULT ''",
        "ALTER TABLE users ADD COLUMN google_id VARCHAR(191) NULL UNIQUE",
        "ALTER TABLE users ADD COLUMN status ENUM('pending','active','suspended') NOT NULL DEFAULT 'pending'",
        'ALTER TABLE users ADD COLUMN email_verified_at DATETIME NULL',
        "ALTER TABLE users ADD COLUMN mentor_approval_status ENUM('not_applicable','pending_review','approved','rejected') NOT NULL DEFAULT 'not_applicable'"
    ] as $sql) { try { db()->exec($sql); } catch (Throwable $e) {} }
}

function ensure_runtime_schema(): void {
    ensure_user_profile_columns();
    foreach ([
        "ALTER TABLE mentors ADD COLUMN level ENUM('beginner','intermediate','advanced','all') DEFAULT 'all'",
        'ALTER TABLE mentors ADD COLUMN commission_percent DECIMAL(5,2) NOT NULL DEFAULT 70.00',
        "ALTER TABLE mentors ADD COLUMN paypal_email VARCHAR(190) DEFAULT ''",
        "ALTER TABLE sessions ADD COLUMN timezone VARCHAR(100) DEFAULT 'Asia/Jerusalem'",
        'ALTER TABLE sessions ADD COLUMN mentor_commission_percent DECIMAL(5,2) NOT NULL DEFAULT 0',
        'ALTER TABLE sessions ADD COLUMN mentor_earning_amount DECIMAL(10,2) NOT NULL DEFAULT 0',
        'ALTER TABLE sessions ADD COLUMN platform_fee_amount DECIMAL(10,2) NOT NULL DEFAULT 0',
        "ALTER TABLE sessions ADD COLUMN payout_status VARCHAR(60) NOT NULL DEFAULT 'unpaid'",
        'ALTER TABLE sessions ADD COLUMN payout_paid_at DATETIME NULL',
        'ALTER TABLE sessions ADD COLUMN payout_note TEXT NULL'
    ] as $sql) { try { db()->exec($sql); } catch (Throwable $e) {} }
    ensure_password_reset_table();
    ensure_email_verification_table();
    ensure_mentor_payouts_table();
    ensure_mentor_applications_table();
    ensure_mentor_availability_table();
    ensure_activity_logs_table();
    ensure_default_mentors_seeded();
    try { db()->exec("UPDATE users SET status='active', email_verified_at=COALESCE(email_verified_at, CURRENT_TIMESTAMP) WHERE role='admin'"); } catch (Throwable $e) {}
}

function clean_string($value, int $max = 500): string {
    $value = trim((string)$value);
    $value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value);
    if (function_exists('mb_substr')) return mb_substr($value, 0, $max, 'UTF-8');
    return substr($value, 0, $max);
}
function clean_email($value): string { return strtolower(clean_string($value, 190)); }
function clean_enum($value, array $allowed, string $fallback): string {
    $v = clean_string($value, 80);
    return in_array($v, $allowed, true) ? $v : $fallback;
}


function normalize_session_time($value): string {
    $raw = clean_string($value ?? '', 50);
    if ($raw === '') return '';
    $normalized = trim(str_ireplace(
        ['صباحاً','صباحا','مساءً','مساء','ص','م'],
        ['AM','AM','PM','PM','AM','PM'],
        $raw
    ));
    $normalized = preg_replace('/\s+/', ' ', $normalized);
    $ts = strtotime('2000-01-01 ' . $normalized);
    if ($ts !== false) return date('H:i', $ts);
    if (preg_match('/^(\d{1,2}):(\d{2})/', $normalized, $m)) {
        $h = max(0, min(23, (int)$m[1]));
        $min = max(0, min(59, (int)$m[2]));
        return sprintf('%02d:%02d', $h, $min);
    }
    return $raw;
}

function session_time_aliases(string $time): array {
    $raw = clean_string($time, 50);
    $norm = normalize_session_time($raw);
    $aliases = array_filter([$raw, $norm]);
    $ts = $norm !== '' ? strtotime('2000-01-01 ' . $norm) : false;
    if ($ts !== false) {
        $aliases[] = date('h:i A', $ts);
        $aliases[] = ltrim(date('h:i A', $ts), '0');
    }
    return array_values(array_unique($aliases));
}

function normalize_session_date($value): ?string {
    $raw = clean_string($value ?? '', 30);
    if ($raw === '') return null;
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) return $raw;
    $ts = strtotime($raw);
    if ($ts === false) bad_request('صيغة تاريخ الجلسة غير صحيحة.', 400);
    return date('Y-m-d', $ts);
}

function frontend_booking_time_is_supported(string $time): bool {
    $hhmm = normalize_session_time($time);
    $supported = ['09:00','10:00','11:00','12:00','13:00','14:00','15:00','16:00','17:00','18:00'];
    return in_array($hhmm, $supported, true);
}

function strict_mentor_availability_enabled(): bool {
    return filter_var(cfg()['strict_availability'] ?? false, FILTER_VALIDATE_BOOLEAN);
}
function client_ip(): string {
    $candidates = [
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
        $_SERVER['REMOTE_ADDR'] ?? '',
    ];
    foreach ($candidates as $ip) {
        $ip = trim(explode(',', (string)$ip)[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    return 'local';
}
function rate_limit(string $bucket, int $limit = 30, int $window = 300): void {
    $key = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $bucket . '_' . client_ip());
    $file = sys_get_temp_dir() . '/ga_rate_' . $key . '.json';
    $now = time();
    $data = ['start' => $now, 'count' => 0];
    if (is_file($file)) {
        $decoded = json_decode((string)file_get_contents($file), true);
        if (is_array($decoded)) $data = $decoded;
    }
    if (($now - (int)($data['start'] ?? 0)) > $window) $data = ['start' => $now, 'count' => 0];
    $data['count'] = (int)($data['count'] ?? 0) + 1;
    @file_put_contents($file, json_encode($data), LOCK_EX);
    if ($data['count'] > $limit) bad_request('تم تجاوز عدد المحاولات المسموح. حاول لاحقاً.', 429);
}
function log_security_event(string $type, array $details = [], ?string $userId = null): void {
    try {
        $stmt = db()->prepare('INSERT INTO security_events (id,user_id,event_type,ip_address,user_agent,details) VALUES (?,?,?,?,?,?)');
        $stmt->execute([uuid(), $userId, clean_string($type, 100), client_ip(), clean_string($_SERVER['HTTP_USER_AGENT'] ?? '', 255), json_encode($details, JSON_UNESCAPED_UNICODE)]);
    } catch (Throwable $e) { /* never break UX for logging */ }
}

function is_admin(array $u): bool { return ($u['role'] ?? '') === 'admin'; }
function require_admin(): array { $u = require_user(); if (!is_admin($u)) bad_request('Admin only', 403); return $u; }
function session_plan_defaults(): array {
    return [
        'intro-30' => ['title' => 'جلسة تعريفية', 'duration' => 30, 'price' => 40.00, 'platform' => 'google_meet'],
        'mentor-60' => ['title' => 'جلسة إرشاد فردية', 'duration' => 60, 'price' => 75.00, 'platform' => 'google_meet'],
        'mentor-120' => ['title' => 'جلسة متقدمة', 'duration' => 120, 'price' => 140.00, 'platform' => 'zoom'],
    ];
}
function get_plan_price(?array $mentor, string $sessionTypeId): array {
    $plans = session_plan_defaults();
    $base = $plans[$sessionTypeId] ?? $plans['mentor-60'];
    if ($mentor && !empty($mentor['session_pricing'])) {
        $pricing = decode_json_field($mentor['session_pricing'], []);
        if (isset($pricing[$sessionTypeId]) && is_array($pricing[$sessionTypeId])) {
            $override = $pricing[$sessionTypeId];
            if (isset($override['price'])) $base['price'] = (float)$override['price'];
            if (isset($override['titleAr'])) $base['title'] = (string)$override['titleAr'];
            if (isset($override['durationMinutes'])) $base['duration'] = (int)$override['durationMinutes'];
            if (isset($override['meetingPlatform'])) $base['platform'] = (string)$override['meetingPlatform'];
        }
    }
    $base['id'] = $sessionTypeId ?: 'mentor-60';
    return $base;
}
function payment_out(array $p): array {
    return [
        'id' => $p['id'], 'sessionId' => $p['session_id'], 'provider' => $p['provider'], 'providerOrderId' => $p['provider_order_id'],
        'providerCaptureId' => $p['provider_capture_id'] ?? '', 'amount' => (float)$p['amount'], 'currency' => $p['currency'],
        'status' => $p['status'], 'couponCode' => $p['coupon_code'] ?? '', 'discountAmount' => (float)($p['discount_amount'] ?? 0),
        'createdAt' => $p['created_at'] ?? null, 'updatedAt' => $p['updated_at'] ?? null,
    ];
}
function coupon_out(array $c): array {
    return [
        'id' => $c['id'], 'code' => $c['code'], 'discountType' => $c['discount_type'], 'discountValue' => (float)$c['discount_value'],
        'maxUses' => $c['max_uses'] === null ? null : (int)$c['max_uses'], 'usedCount' => (int)$c['used_count'],
        'expiresAt' => $c['expires_at'], 'isActive' => (bool)$c['is_active'], 'mentorId' => $c['mentor_id'] ?? '',
        'sessionTypeId' => $c['session_type_id'] ?? '', 'createdAt' => $c['created_at'] ?? null,
    ];
}
function get_session_with_mentor(string $sessionId): ?array {
    $stmt = db()->prepare('SELECT s.*, m.name_ar mentor_name_ar, m.name_en mentor_name_en, m.specialty mentor_specialty, m.image mentor_image, m.session_pricing mentor_session_pricing, m.commission_percent mentor_default_commission_percent, m.paypal_email mentor_paypal_email FROM sessions s LEFT JOIN mentors m ON m.id = s.mentor_id WHERE s.id = ? LIMIT 1');
    $stmt->execute([$sessionId]);
    return $stmt->fetch() ?: null;
}
function find_coupon(?string $code): ?array {
    $code = strtoupper(trim((string)$code));
    if ($code === '') return null;
    $stmt = db()->prepare('SELECT * FROM coupons WHERE code = ? LIMIT 1');
    $stmt->execute([$code]);
    return $stmt->fetch() ?: null;
}
function calculate_quote(array $session, ?string $couponCode = ''): array {
    $original = (float)($session['amount'] ?? 0);
    if ($original <= 0) {
        $original = get_plan_price(['session_pricing' => $session['mentor_session_pricing'] ?? ''], $session['session_type_id'] ?? 'mentor-60')['price'];
    }
    $currency = $session['currency'] ?: (cfg()['paypal_currency'] ?? 'USD');
    $discount = 0.0;
    $coupon = null;
    $code = strtoupper(trim((string)$couponCode));
    if ($code !== '') {
        $coupon = find_coupon($code);
        if (!$coupon) bad_request('الكوبون غير موجود', 404);
        if (!(bool)$coupon['is_active']) bad_request('الكوبون غير فعّال', 400);
        if (!empty($coupon['expires_at']) && strtotime($coupon['expires_at'] . ' 23:59:59') < time()) bad_request('انتهت صلاحية الكوبون', 400);
        if ($coupon['max_uses'] !== null && (int)$coupon['used_count'] >= (int)$coupon['max_uses']) bad_request('تم استهلاك عدد مرات استخدام الكوبون', 400);
        if (!empty($coupon['mentor_id']) && $coupon['mentor_id'] !== $session['mentor_id']) bad_request('هذا الكوبون غير مخصص لهذا المرشد', 400);
        if (!empty($coupon['session_type_id']) && $coupon['session_type_id'] !== $session['session_type_id']) bad_request('هذا الكوبون غير مخصص لهذه الخطة', 400);
        if ($coupon['discount_type'] === 'percentage') {
            $discount = round($original * min(max((float)$coupon['discount_value'], 0), 100) / 100, 2);
        } else {
            $discount = min($original, round(max((float)$coupon['discount_value'], 0), 2));
        }
    }
    $total = max(0, round($original - $discount, 2));
    return [
        'originalAmount' => round($original, 2), 'discountAmount' => round($discount, 2), 'totalAmount' => $total,
        'currency' => $currency, 'couponCode' => $coupon ? $coupon['code'] : '', 'couponId' => $coupon['id'] ?? null,
    ];
}
function paypal_base_url(): string { return (cfg()['paypal_mode'] ?? 'sandbox') === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com'; }
function paypal_enabled(): bool {
    $c = cfg();
    return !empty($c['paypal_client_id']) && !str_starts_with($c['paypal_client_id'], 'CHANGE_ME') && !empty($c['paypal_client_secret']) && !str_starts_with($c['paypal_client_secret'], 'CHANGE_ME');
}
function http_json(string $method, string $url, array $headers = [], $body = null): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE));
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) bad_request('PayPal connection error: ' . $err, 502);
    $data = json_decode($raw, true) ?: [];
    if ($code < 200 || $code >= 300) bad_request($data['message'] ?? 'PayPal API error', 502);
    return $data;
}
function paypal_access_token(): string {
    if (!paypal_enabled()) bad_request('PayPal غير مضبوط في ملف config.php', 500);
    $c = cfg();
    $ch = curl_init(paypal_base_url() . '/v1/oauth2/token');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_USERPWD, $c['paypal_client_id'] . ':' . $c['paypal_client_secret']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, 'grant_type=client_credentials');
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json', 'Accept-Language: en_US']);
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode($raw ?: '', true) ?: [];
    if ($code < 200 || $code >= 300 || empty($data['access_token'])) bad_request('تعذر الحصول على PayPal access token', 502);
    return $data['access_token'];
}

function ensure_password_reset_table(): void {
    static $done = false;
    if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS password_reset_tokens (
      id VARCHAR(36) PRIMARY KEY,
      user_id VARCHAR(36) NOT NULL,
      token_hash VARCHAR(128) NOT NULL,
      expires_at DATETIME NOT NULL,
      used_at DATETIME NULL,
      ip_address VARCHAR(80) DEFAULT '',
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_reset_token_hash (token_hash),
      INDEX idx_reset_user (user_id),
      INDEX idx_reset_expires (expires_at),
      CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

function password_reset_public_response(string $email, ?string $resetUrl = null, ?string $token = null): array {
    $out = [
        'ok' => true,
        'message' => 'إذا كان البريد مسجلاً لدينا، سنرسل لك رابط استعادة كلمة المرور خلال دقائق.',
    ];
    if (!empty(cfg()['debug']) && $resetUrl) {
        $out['debugResetUrl'] = $resetUrl;
        $out['debugToken'] = $token;
        $out['debugNote'] = 'يظهر رابط الاستعادة هنا لأن وضع debug مفعّل. أوقف debug في الإنتاج.';
    }
    return $out;
}

function send_password_reset_email(string $email, string $name, string $resetUrl): bool {
    $c = cfg();
    $mode = strtolower((string)($c['send_password_reset_email'] ?? 'auto'));
    if ($mode === 'false' || $mode === '0' || $mode === 'off') return false;

    $from = clean_email($c['mail_from'] ?? 'no-reply@greenarmor.academy');
    $fromName = clean_string($c['mail_from_name'] ?? 'Green Armor Mentor', 120);
    $subject = 'استعادة كلمة المرور - Green Armor Mentor';
    $safeName = $name !== '' ? $name : 'صديقنا';
    $body = "مرحباً {$safeName},\n\nوصلنا طلباً لاستعادة كلمة المرور لحسابك في Green Armor Mentor.\n\nاضغط الرابط التالي لتعيين كلمة مرور جديدة:\n{$resetUrl}\n\nالرابط صالح لمدة 5 دقائق فقط. إذا لم تطلب استعادة كلمة المرور، تجاهل هذه الرسالة.\n\nGreen Armor Mentor";
    if (smtp_send_mail($email, $subject, $body)) return true;
    $headers = [];
    $headers[] = 'From: ' . mb_encode_mimeheader($fromName, 'UTF-8') . ' <' . $from . '>';
    $headers[] = 'Reply-To: ' . $from;
    $headers[] = 'Content-Type: text/plain; charset=UTF-8';
    $headers[] = 'X-Mailer: PHP/' . phpversion();

    return @mail($email, mb_encode_mimeheader($subject, 'UTF-8'), $body, implode("\r\n", $headers));
}


function ensure_email_verification_table(): void {
    static $done = false;
    if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS email_verification_tokens (
      id VARCHAR(36) PRIMARY KEY,
      user_id VARCHAR(36) NOT NULL,
      token_hash VARCHAR(128) NOT NULL,
      expires_at DATETIME NOT NULL,
      used_at DATETIME NULL,
      ip_address VARCHAR(80) DEFAULT '',
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_verify_token_hash (token_hash),
      INDEX idx_verify_user (user_id),
      INDEX idx_verify_expires (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

function ensure_mentor_payouts_table(): void {
    static $done = false;
    if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS mentor_payouts (
      id VARCHAR(36) PRIMARY KEY,
      mentor_id VARCHAR(36) NOT NULL,
      session_ids JSON NULL,
      amount DECIMAL(10,2) NOT NULL DEFAULT 0,
      currency VARCHAR(10) NOT NULL DEFAULT 'USD',
      method VARCHAR(80) DEFAULT 'manual',
      note TEXT NULL,
      paid_by VARCHAR(36) NULL,
      paid_at DATETIME NOT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_payout_mentor (mentor_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

function create_email_verification(array $user): array {
    ensure_email_verification_table();
    db()->prepare('UPDATE email_verification_tokens SET used_at = CURRENT_TIMESTAMP WHERE user_id = ? AND used_at IS NULL')->execute([$user['id']]);
    $token = b64url(random_bytes(32));
    $minutes = max(5, (int)(cfg()['email_verification_minutes'] ?? 30));
    $expiresAt = gmdate('Y-m-d H:i:s', time() + $minutes * 60);
    db()->prepare('INSERT INTO email_verification_tokens (id,user_id,token_hash,expires_at,ip_address) VALUES (?,?,?,?,?)')
        ->execute([uuid(), $user['id'], hash('sha256', $token), $expiresAt, client_ip()]);
    return ['token' => $token, 'url' => rtrim(cfg()['app_url'] ?? '', '/') . '/verify-email/' . rawurlencode($token), 'expiresAt' => $expiresAt, 'minutes' => $minutes];
}

function send_verification_email(string $email, string $name, string $verifyUrl, int $minutes): bool {
    $c = cfg();
    $mode = strtolower((string)($c['send_verification_email'] ?? 'auto'));
    if ($mode === 'false' || $mode === '0' || $mode === 'off') return false;
    $from = clean_email($c['mail_from'] ?? 'no-reply@greenarmor.academy');
    $fromName = clean_string($c['mail_from_name'] ?? 'Green Armor Mentor', 120);
    $subject = 'تفعيل حسابك - Green Armor Mentor';
    $safeName = $name !== '' ? $name : 'صديقنا';
    $body = "مرحباً {$safeName},\n\nشكراً لتسجيلك في Green Armor Mentor.\n\nفعّل حسابك من الرابط التالي:\n{$verifyUrl}\n\nالرابط صالح لمدة {$minutes} دقيقة. إذا لم تسجل لدينا، تجاهل هذه الرسالة.\n\nGreen Armor Mentor";
    if (smtp_send_mail($email, $subject, $body)) return true;
    $headers = [];
    $headers[] = 'From: ' . mb_encode_mimeheader($fromName, 'UTF-8') . ' <' . $from . '>';
    $headers[] = 'Reply-To: ' . $from;
    $headers[] = 'Content-Type: text/plain; charset=UTF-8';
    return @mail($email, mb_encode_mimeheader($subject, 'UTF-8'), $body, implode("\r\n", $headers));
}

function verify_turnstile(?string $token, string $action = 'form'): void {
    $enabled = filter_var(cfg()['turnstile_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if (!$enabled) return;
    $secret = (string)(cfg()['turnstile_secret_key'] ?? '');
    if ($secret === '' || str_starts_with($secret, 'CHANGE_ME')) bad_request('Turnstile غير مضبوط في config.php', 500);
    $token = clean_string($token ?? '', 3000);
    if ($token === '') bad_request('يرجى إكمال التحقق الأمني.', 400);
    $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(['secret' => $secret, 'response' => $token, 'remoteip' => client_ip()]));
    $raw = curl_exec($ch);
    curl_close($ch);
    $data = json_decode($raw ?: '', true) ?: [];
    if (empty($data['success'])) {
        log_security_event('turnstile_failed', ['action' => $action, 'errors' => $data['error-codes'] ?? []]);
        bad_request('فشل التحقق الأمني. أعد المحاولة.', 400);
    }
}

function mentor_commission_for_session(array $session): array {
    $total = (float)($session['amount'] ?? 0);
    $percent = (float)($session['mentor_commission_percent'] ?? ($session['mentor_commission_percent'] ?? 70));
    if ($percent <= 0 && isset($session['mentor_commission_percent'])) $percent = (float)$session['mentor_commission_percent'];
    if ($percent <= 0 && isset($session['mentor_commission_percent'])) $percent = 70.0;
    $percent = min(max($percent, 0), 100);
    $mentorAmount = round($total * $percent / 100, 2);
    return ['percent' => $percent, 'mentorAmount' => $mentorAmount, 'platformAmount' => round($total - $mentorAmount, 2)];
}


function ensure_mentor_applications_table(): void {
    static $done = false; if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS mentor_applications (
      id VARCHAR(36) PRIMARY KEY,
      user_id VARCHAR(36) NOT NULL,
      name VARCHAR(190) NOT NULL,
      email VARCHAR(190) NOT NULL,
      linkedin_url TEXT NULL,
      specialty VARCHAR(190) DEFAULT '',
      cybersecurity_track VARCHAR(190) DEFAULT '',
      experience_years INT DEFAULT 0,
      certifications JSON NULL,
      bio TEXT NULL,
      languages JSON NULL,
      proposed_hourly_rate DECIMAL(10,2) DEFAULT 0,
      paypal_email VARCHAR(190) DEFAULT '',
      status ENUM('pending_review','approved','rejected') NOT NULL DEFAULT 'pending_review',
      admin_note TEXT NULL,
      reviewed_by VARCHAR(36) NULL,
      reviewed_at DATETIME NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      INDEX idx_app_user (user_id),
      INDEX idx_app_status (status),
      INDEX idx_app_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

function ensure_mentor_availability_table(): void {
    static $done = false; if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS mentor_availability (
      id VARCHAR(36) PRIMARY KEY,
      mentor_id VARCHAR(36) NOT NULL,
      day_of_week TINYINT NOT NULL,
      start_time TIME NOT NULL,
      end_time TIME NOT NULL,
      timezone VARCHAR(80) DEFAULT 'Asia/Jerusalem',
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      INDEX idx_avail_mentor (mentor_id),
      INDEX idx_avail_day (day_of_week)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

function ensure_activity_logs_table(): void {
    static $done = false; if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS activity_logs (
      id VARCHAR(36) PRIMARY KEY,
      user_id VARCHAR(36) NULL,
      actor_role VARCHAR(40) DEFAULT '',
      action VARCHAR(120) NOT NULL,
      entity_type VARCHAR(80) DEFAULT '',
      entity_id VARCHAR(80) DEFAULT '',
      ip_address VARCHAR(80) DEFAULT '',
      details JSON NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_activity_action (action),
      INDEX idx_activity_user (user_id),
      INDEX idx_activity_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

function log_activity(string $action, array $actor = null, string $entityType = '', string $entityId = '', array $details = []): void {
    try {
        ensure_activity_logs_table();
        db()->prepare('INSERT INTO activity_logs (id,user_id,actor_role,action,entity_type,entity_id,ip_address,details) VALUES (?,?,?,?,?,?,?,?)')
          ->execute([uuid(), $actor['id'] ?? null, $actor['role'] ?? '', clean_string($action,120), clean_string($entityType,80), clean_string($entityId,80), client_ip(), json_encode($details, JSON_UNESCAPED_UNICODE)]);
    } catch (Throwable $e) {}
}

function application_out(array $a): array {
    return [
      'id'=>$a['id'], 'userId'=>$a['user_id'], 'name'=>$a['name'], 'email'=>$a['email'], 'linkedinUrl'=>$a['linkedin_url'] ?? '',
      'specialty'=>$a['specialty'] ?? '', 'cybersecurityTrack'=>$a['cybersecurity_track'] ?? '', 'experienceYears'=>(int)($a['experience_years'] ?? 0),
      'certifications'=>decode_json_field($a['certifications'] ?? '', []), 'bio'=>$a['bio'] ?? '', 'languages'=>decode_json_field($a['languages'] ?? '', []),
      'proposedHourlyRate'=>(float)($a['proposed_hourly_rate'] ?? 0), 'paypalEmail'=>$a['paypal_email'] ?? '', 'status'=>$a['status'] ?? 'pending_review',
      'adminNote'=>$a['admin_note'] ?? '', 'reviewedAt'=>$a['reviewed_at'] ?? null, 'createdAt'=>$a['created_at'] ?? null,
    ];
}

function availability_out(array $r): array {
    return [
      'id'=>$r['id'], 'mentorId'=>$r['mentor_id'], 'dayOfWeek'=>(int)$r['day_of_week'],
      'startTime'=>substr((string)$r['start_time'],0,5), 'endTime'=>substr((string)$r['end_time'],0,5),
      'timezone'=>$r['timezone'] ?? 'Asia/Jerusalem', 'isActive'=>(bool)($r['is_active'] ?? 1)
    ];
}

function sanitize_availability_slots(array $slots): array {
    $out = [];
    foreach ($slots as $slot) {
        $day = (int)($slot['dayOfWeek'] ?? -1);
        $start = clean_string($slot['startTime'] ?? '', 20);
        $end = clean_string($slot['endTime'] ?? '', 20);
        $tz = clean_string($slot['timezone'] ?? 'Asia/Jerusalem', 80);
        if ($day < 0 || $day > 6) continue;
        if (!preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end)) continue;
        if ($start >= $end) continue;
        $out[] = ['dayOfWeek'=>$day, 'startTime'=>$start, 'endTime'=>$end, 'timezone'=>$tz, 'isActive'=>!array_key_exists('isActive',$slot) || (bool)$slot['isActive']];
    }
    return $out;
}

function mentor_has_availability(string $mentorId, ?string $date, string $time): bool {
    ensure_mentor_availability_table();
    $time = normalize_session_time($time);
    if (!$date || !$time) return true;

    // The current React build displays fixed booking slots and does not dynamically call
    // /api/mentors/{id}/availability while the user chooses a date. To avoid showing a
    // clickable time in the UI and then rejecting it in the API, strict availability is
    // disabled by default. Enable GREENARMOR_STRICT_AVAILABILITY=true only after updating
    // the frontend to render mentor availability dynamically.
    if (!strict_mentor_availability_enabled() && frontend_booking_time_is_supported($time)) {
        return true;
    }

    $stmt = db()->prepare('SELECT COUNT(*) c FROM mentor_availability WHERE mentor_id = ? AND is_active = 1');
    $stmt->execute([$mentorId]);
    if ((int)$stmt->fetch()['c'] === 0) return true; // if mentor did not configure availability yet, do not block bookings
    $ts = strtotime($date . ' ' . $time);
    if (!$ts) return false;
    $day = (int)date('w', $ts);
    $hhmm = date('H:i', $ts);
    $stmt = db()->prepare('SELECT * FROM mentor_availability WHERE mentor_id = ? AND day_of_week = ? AND is_active = 1');
    $stmt->execute([$mentorId, $day]);
    foreach ($stmt->fetchAll() as $slot) {
        $start = substr($slot['start_time'], 0, 5); $end = substr($slot['end_time'], 0, 5);
        if ($hhmm >= $start && $hhmm < $end) return true;
    }
    return false;
}

function booking_conflicts(string $mentorId, ?string $date, string $time, ?string $ignoreId = null): bool {
    $time = normalize_session_time($time);
    if (!$date || $time === '') return false;
    $aliases = session_time_aliases($time);
    $placeholders = implode(',', array_fill(0, count($aliases), '?'));
    $sql = "SELECT id FROM sessions WHERE mentor_id=? AND session_date=? AND session_time IN ($placeholders) AND status NOT IN ('cancelled','rejected','failed') AND payment_status NOT IN ('failed','refunded')";
    $vals = array_merge([$mentorId, $date], $aliases);
    if ($ignoreId) { $sql .= ' AND id <> ?'; $vals[] = $ignoreId; }
    $sql .= ' LIMIT 1';
    $stmt = db()->prepare($sql); $stmt->execute($vals);
    return (bool)$stmt->fetch();
}

function booking_change_policy_allows(array $session, string $type): void {
    $date = $session['session_date'] ?? null; $time = normalize_session_time($session['session_time'] ?? '');
    if (!$date || !$time) return;
    $ts = strtotime($date . ' ' . $time);
    if (!$ts) return;
    $hours = ($ts - time()) / 3600;
    if ($type === 'reschedule' && $hours < 12) bad_request('لا يمكن إعادة الجدولة قبل أقل من 12 ساعة من موعد الجلسة.', 400);
    if ($type === 'cancel' && $hours < 6) bad_request('لا يمكن الإلغاء قبل أقل من 6 ساعات من موعد الجلسة.', 400);
}



function verify_payment_row_for_capture(string $orderId, string $sessionId, array $user): array {
    $stmt = db()->prepare('SELECT * FROM payments WHERE provider_order_id = ? AND session_id = ? AND user_id = ? AND status IN ("created","pending") ORDER BY created_at DESC LIMIT 1');
    $stmt->execute([$orderId, $sessionId, $user['id']]);
    $payment = $stmt->fetch();
    if (!$payment && is_admin($user)) {
        $stmt = db()->prepare('SELECT * FROM payments WHERE provider_order_id = ? AND session_id = ? AND status IN ("created","pending") ORDER BY created_at DESC LIMIT 1');
        $stmt->execute([$orderId, $sessionId]);
        $payment = $stmt->fetch();
    }
    if (!$payment) bad_request('طلب الدفع غير مرتبط بهذه الجلسة أو سبق استخدامه.', 403);
    return $payment;
}

function verify_paypal_capture_matches(array $capture, string $sessionId, array $quote): void {
    $unit = $capture['purchase_units'][0] ?? [];
    $captureInfo = $unit['payments']['captures'][0] ?? [];
    $referenceId = (string)($unit['reference_id'] ?? '');
    $amount = $captureInfo['amount'] ?? [];
    $paidCurrency = strtoupper((string)($amount['currency_code'] ?? ''));
    $expectedCurrency = strtoupper((string)($quote['currency'] ?? ''));
    $paidValue = round((float)($amount['value'] ?? -1), 2);
    $expectedValue = round((float)($quote['totalAmount'] ?? -2), 2);
    if ($referenceId !== '' && !hash_equals($sessionId, $referenceId)) {
        bad_request('PayPal reference لا يطابق الجلسة.', 403);
    }
    if ($paidCurrency !== $expectedCurrency || abs($paidValue - $expectedValue) > 0.01) {
        bad_request('قيمة الدفع أو العملة لا تطابق قيمة الجلسة.', 403);
    }
}

function normalize_currency($value): string {
    $currency = strtoupper(clean_string($value ?? (cfg()['paypal_currency'] ?? 'USD'), 10));
    return preg_match('/^[A-Z]{3}$/', $currency) ? $currency : 'USD';
}

function normalize_url_or_empty($value, int $max = 1000): string {
    $url = clean_string($value ?? '', $max);
    if ($url === '') return '';
    if (!preg_match('#^https://#i', $url)) bad_request('الرابط يجب أن يبدأ بـ https://');
    if (!filter_var($url, FILTER_VALIDATE_URL)) bad_request('الرابط غير صالح');
    return $url;
}

function google_tokeninfo(string $idToken): array {
    $idToken = trim($idToken);
    if ($idToken === '') bad_request('Google token is required', 400);
    $url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($idToken);
    $ctx = stream_context_create(['http' => ['timeout' => 8, 'ignore_errors' => true]]);
    $raw = @file_get_contents($url, false, $ctx);
    if (!$raw) bad_request('تعذر التحقق من Google token', 401);
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data['email']) || empty($data['sub'])) bad_request('Google token غير صالح', 401);
    $client = cfg()['google_client_id'] ?? '';
    if ($client && !empty($data['aud']) && !hash_equals($client, $data['aud'])) bad_request('Google token لا يطابق هذا التطبيق', 401);
    if (($data['email_verified'] ?? 'false') !== 'true' && ($data['email_verified'] ?? false) !== true) bad_request('بريد Google غير مفعل', 401);
    return $data;
}

function smtp_send_mail(string $to, string $subject, string $body): bool {
    try {
        $mailer = (string) config('mail.default', 'smtp');
        if ($mailer === '' || $mailer === 'array' || $mailer === 'log') return false;
        if ($mailer === 'smtp' && config('mail.mailers.smtp.host') === '127.0.0.1') return false;
        \Illuminate\Support\Facades\Mail::raw($body, function ($message) use ($to, $subject) {
            $message->to($to)->subject($subject);
        });
        return true;
    } catch (Throwable $e) {
        log_security_event('mail_send_failed', ['message' => clean_string($e->getMessage(), 300)]);
        return false;
    }
}

function send_simple_email(string $to, string $subject, string $body): bool {
    $c = cfg();
    $from = clean_email($c['mail_from'] ?? 'no-reply@greenarmor.academy');
    $fromName = clean_string($c['mail_from_name'] ?? 'Green Armor Mentor', 120);
    if (smtp_send_mail($to, $subject, $body)) return true;
    $headers = [
        'From: ' . mb_encode_mimeheader($fromName, 'UTF-8') . ' <' . $from . '>',
        'Reply-To: ' . $from,
        'Content-Type: text/plain; charset=UTF-8',
        'X-Mailer: PHP/' . phpversion()
    ];
    return @mail($to, mb_encode_mimeheader($subject, 'UTF-8'), $body, implode("\r\n", $headers));
}

function send_booking_created_email(array $user, array $session, array $mentor): void {
    try {
        $subject = 'تم إنشاء حجزك - بانتظار الدفع';
        $body = "مرحباً {$user['name']},\n\nتم إنشاء حجزك مع {$mentor['name_ar']} وهو الآن بانتظار الدفع.\nالتاريخ: {$session['session_date']}\nالوقت: {$session['session_time']}\n\nGreen Armor Mentor";
        send_simple_email($user['email'], $subject, $body);
    } catch (Throwable $e) {}
}

function send_payment_confirmed_email(array $user, array $session): void {
    try {
        $subject = 'تم تأكيد الدفع والحجز';
        $body = "مرحباً {$user['name']},\n\nتم تأكيد دفع جلستك بنجاح. ستظهر تفاصيل الجلسة داخل لوحة حسابك.\n\nGreen Armor Mentor";
        send_simple_email($user['email'], $subject, $body);
    } catch (Throwable $e) {}
}
