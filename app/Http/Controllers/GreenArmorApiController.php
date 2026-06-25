<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\HttpResponseException;
use Throwable;

class GreenArmorApiController extends Controller
{
    public function handle(Request $request, ?string $path = '')
    {
        $config = config('greenarmor');
        if (!empty($config['debug'])) {
            error_reporting(E_ALL);
        }

        ensure_runtime_schema();

        $origin = $config['allowed_origin'] ?: '*';
        $method = $request->method();
        $path = $path ?: ($request->query('path') ?? $request->path());
        $path = preg_replace('#^/?api/?#', '', $path);
        $path = trim($path, '/');
        $segments = $path === '' ? [] : explode('/', $path);

        try {
            if ($path === '' || $path === 'health') {
                json_response(['ok' => true, 'service' => 'Green Armor Laravel API', 'time' => gmdate('c')]);
            }

            if ($path === 'security/config' && $method === 'GET') {
                $enabled = filter_var($config['turnstile_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
                json_response(['turnstileEnabled' => $enabled, 'turnstileSiteKey' => $enabled ? ($config['turnstile_site_key'] ?? '') : '']);
            }

            if (($segments[0] ?? '') === 'users' && ($segments[1] ?? '') === 'register' && $method === 'POST') {
                rate_limit('register', 10, 600);
                $data = input_json();
                verify_turnstile($data['turnstileToken'] ?? '', 'register');
                ensure_user_profile_columns();
                $email = clean_email($data['email'] ?? '');
                $password = (string)($data['password'] ?? '');
                $name = clean_string($data['name'] ?? '', 190);
                $role = clean_enum($data['role'] ?? 'user', ['user','mentor'], 'user');
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) bad_request('Invalid email');
                if (strlen($password) < 8) bad_request('Password must be at least 8 characters');
                if ($name === '') bad_request('Name is required');

                $stmt = db()->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
                $stmt->execute([$email]);
                if ($stmt->fetch()) bad_request('Email already exists', 409);

                $id = uuid();
                $linkedinUrl = $role === 'mentor' ? normalize_linkedin_url($data['linkedinUrl'] ?? '') : '';
                $stmt = db()->prepare('INSERT INTO users (id,email,password_hash,name,role,country,cybersecurity_track,learning_goal,linkedin_url,status,email_verified_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
                $stmt->execute([$id, $email, password_hash($password, PASSWORD_DEFAULT), $name, $role, clean_string($data['country'] ?? '', 100), clean_string($data['cybersecurityTrack'] ?? '', 190), clean_string($data['learningGoal'] ?? '', 1000), $linkedinUrl, 'pending', null]);
                if ($role === 'mentor') {
                    ensure_mentor_applications_table();
                    db()->prepare("UPDATE users SET mentor_approval_status='pending_review' WHERE id=?")->execute([$id]);
                    db()->prepare('INSERT INTO mentor_applications (id,user_id,name,email,linkedin_url,specialty,cybersecurity_track,experience_years,certifications,bio,languages,proposed_hourly_rate,paypal_email,status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                      ->execute([uuid(), $id, $name, $email, $linkedinUrl, clean_string($data['specialty'] ?? ($data['cybersecurityTrack'] ?? ''), 190), clean_string($data['cybersecurityTrack'] ?? '', 190), (int)($data['experienceYears'] ?? 0), json_encode($data['certifications'] ?? [], JSON_UNESCAPED_UNICODE), clean_string($data['bio'] ?? ($data['learningGoal'] ?? ''), 2000), json_encode($data['languages'] ?? ['Arabic'], JSON_UNESCAPED_UNICODE), (float)($data['proposedHourlyRate'] ?? 0), normalize_paypal_email($data['paypalEmail'] ?? ''), 'pending_review']);
                }
                $user = ['id'=>$id,'email'=>$email,'name'=>$name,'role'=>$role,'country'=>$data['country'] ?? '', 'cybersecurity_track'=>$data['cybersecurityTrack'] ?? '', 'learning_goal'=>$data['learningGoal'] ?? '', 'linkedin_url'=>$linkedinUrl, 'paypal_email'=>$data['paypalEmail'] ?? '', 'mentor_approval_status'=>$role === 'mentor' ? 'pending_review' : 'not_applicable', 'status'=>'pending', 'email_verified_at'=>null, 'created_at'=>date('Y-m-d H:i:s')];
                $verify = create_email_verification($user);
                $sent = send_verification_email($email, $name, $verify['url'], $verify['minutes']);
                log_security_event('register_success_pending_verification', ['email' => $email, 'role' => $role, 'mail_sent' => $sent], $id);
                $response = ['requiresVerification' => true, 'mailSent' => $sent, 'message' => 'تم إنشاء الحساب. تحقق من بريدك الإلكتروني واضغط رابط التفعيل قبل تسجيل الدخول.', 'record' => public_user($user)];
                if (!empty($config['debug'])) { $response['debugVerificationUrl'] = $verify['url']; $response['debugToken'] = $verify['token']; }
                json_response($response, 201);
            }

            if (($segments[0] ?? '') === 'users' && ($segments[1] ?? '') === 'login' && $method === 'POST') {
                rate_limit('login', 12, 600);
                $data = input_json();
                verify_turnstile($data['turnstileToken'] ?? '', 'login');
                ensure_user_profile_columns();
                $email = clean_email($data['email'] ?? '');
                $password = (string)($data['password'] ?? '');
                $stmt = db()->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
                $stmt->execute([$email]);
                $user = $stmt->fetch();
                if (!$user || !password_verify($password, $user['password_hash'])) { log_security_event('login_failed', ['email' => $email]); bad_request('Invalid login credentials', 401); }
                if (($user['role'] ?? '') !== 'admin' && (empty($user['email_verified_at']) || ($user['status'] ?? 'pending') !== 'active')) {
                    log_security_event('login_blocked_unverified', ['email' => $email], $user['id']);
                    json_response(['error' => 'يرجى تفعيل حسابك من الرابط المرسل إلى بريدك الإلكتروني قبل تسجيل الدخول.', 'needsVerification' => true, 'email' => $email], 403);
                }
                log_security_event('login_success', ['email' => $email], $user['id']);
                json_response(['token' => make_token($user), 'record' => public_user($user)]);
            }

            if (($segments[0] ?? '') === 'users' && ($segments[1] ?? '') === 'google-auth' && $method === 'POST') {
                rate_limit('google_auth', 20, 600);
                ensure_user_profile_columns();
                $data = input_json();
                $info = google_tokeninfo((string)($data['idToken'] ?? ''));
                $email = clean_email($info['email'] ?? '');
                $googleId = clean_string($info['sub'] ?? '', 191);
                $name = clean_string($info['name'] ?? ($email ?: 'Google User'), 190);
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $googleId === '') bad_request('Google account data is incomplete', 401);
                $stmt = db()->prepare('SELECT * FROM users WHERE google_id = ? OR email = ? LIMIT 1');
                $stmt->execute([$googleId, $email]);
                $user = $stmt->fetch();
                if (!$user) {
                    $id = uuid();
                    db()->prepare("INSERT INTO users (id,email,password_hash,name,role,status,email_verified_at,mentor_approval_status,google_id) VALUES (?,?,?,?,?,?,?,?,?)")
                        ->execute([$id, $email, '', $name, 'user', 'active', gmdate('Y-m-d H:i:s'), 'not_applicable', $googleId]);
                    $stmt = db()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1'); $stmt->execute([$id]);
                    $user = $stmt->fetch();
                } else {
                    db()->prepare("UPDATE users SET google_id=?, status='active', email_verified_at=COALESCE(email_verified_at, CURRENT_TIMESTAMP), updated_at=CURRENT_TIMESTAMP WHERE id=?")
                        ->execute([$googleId, $user['id']]);
                    $stmt = db()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1'); $stmt->execute([$user['id']]);
                    $user = $stmt->fetch();
                }
                log_security_event('google_login_success', ['email'=>$email], $user['id']);
                json_response(['token'=>make_token($user), 'record'=>public_user($user)]);
            }

            if (($segments[0] ?? '') === 'users' && ($segments[1] ?? '') === 'me' && $method === 'GET') {
                json_response(['record' => public_user(require_user())]);
            }

            // Private mentor payment settings. This is visible only to the mentor themself and admins through admin endpoints.
            if (($segments[0] ?? '') === 'mentor' && ($segments[1] ?? '') === 'payment-settings') {
                $user = require_verified_user();
                if (($user['role'] ?? '') !== 'mentor' && ($user['role'] ?? '') !== 'admin') bad_request('Forbidden', 403);
                ensure_user_profile_columns();
                if ($method === 'GET') {
                    json_response([
                        'paypalEmail' => $user['paypal_email'] ?? '',
                        'privacyNote' => 'بريد PayPal خاص ولا يظهر للمتدربين أو في الملف العام. يظهر فقط لك وللأدمن لتسهيل الدفع اليدوي.'
                    ]);
                }
                if ($method === 'PATCH' || $method === 'POST') {
                    $data = input_json();
                    $paypalEmail = normalize_paypal_email($data['paypalEmail'] ?? '');
                    db()->prepare('UPDATE users SET paypal_email = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$paypalEmail, $user['id']]);
                    // Compatibility: if a mentor profile row has the same id as the user, keep it in sync for admin payout reports.
                    try { db()->prepare('UPDATE mentors SET paypal_email = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$paypalEmail, $user['id']]); } catch (Throwable $e) {}
                    log_security_event('mentor_paypal_email_updated', ['email_set' => $paypalEmail !== ''], $user['id']);
                    json_response(['ok' => true, 'paypalEmail' => $paypalEmail, 'message' => 'تم حفظ بريد PayPal الخاص بك. لن يظهر للعامة.']);
                }
                bad_request('Method not allowed', 405);
            }

            if (($segments[0] ?? '') === 'users' && ($segments[1] ?? '') === 'forgot-password' && $method === 'POST') {
                rate_limit('forgot_password', 8, 900);
                ensure_password_reset_table();
                $data = input_json();
                verify_turnstile($data['turnstileToken'] ?? '', 'forgot_password');
                ensure_user_profile_columns();
                $email = clean_email($data['email'] ?? '');
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    // Generic response prevents email enumeration.
                    json_response(password_reset_public_response($email));
                }

                $stmt = db()->prepare('SELECT id,email,name FROM users WHERE email = ? LIMIT 1');
                $stmt->execute([$email]);
                $user = $stmt->fetch();
                if (!$user) {
                    log_security_event('password_reset_requested_unknown_email', ['email' => $email]);
                    json_response(password_reset_public_response($email));
                }

                // Keep only the latest active reset link for this user.
                db()->prepare('UPDATE password_reset_tokens SET used_at = CURRENT_TIMESTAMP WHERE user_id = ? AND used_at IS NULL')->execute([$user['id']]);
                $token = b64url(random_bytes(32));
                $tokenHash = hash('sha256', $token);
                $expiresAt = gmdate('Y-m-d H:i:s', time() + 5 * 60);
                db()->prepare('INSERT INTO password_reset_tokens (id,user_id,token_hash,expires_at,ip_address) VALUES (?,?,?,?,?)')
                    ->execute([uuid(), $user['id'], $tokenHash, $expiresAt, client_ip()]);

                $resetUrl = rtrim($config['app_url'] ?? '', '/') . '/reset-password/' . rawurlencode($token);
                $sent = send_password_reset_email($user['email'], $user['name'] ?? '', $resetUrl);
                log_security_event('password_reset_requested', ['email' => $email, 'mail_sent' => $sent], $user['id']);
                $response = password_reset_public_response($email, $resetUrl, $token);
                $response['mailSent'] = $sent;
                json_response($response);
            }

            if (($segments[0] ?? '') === 'users' && ($segments[1] ?? '') === 'reset-password' && $method === 'POST') {
                rate_limit('reset_password', 10, 900);
                ensure_password_reset_table();
                $data = input_json();
                verify_turnstile($data['turnstileToken'] ?? '', 'reset_password');
                $token = clean_string($data['token'] ?? '', 300);
                $password = (string)($data['password'] ?? '');
                if ($token === '') bad_request('رابط الاستعادة غير صالح', 400);
                if (strlen($password) < 8) bad_request('كلمة المرور يجب أن تكون 8 أحرف على الأقل', 400);

                $tokenHash = hash('sha256', $token);
                $stmt = db()->prepare('SELECT prt.*, u.email, u.name FROM password_reset_tokens prt JOIN users u ON u.id = prt.user_id WHERE prt.token_hash = ? LIMIT 1');
                $stmt->execute([$tokenHash]);
                $row = $stmt->fetch();
                if (!$row || !empty($row['used_at']) || strtotime($row['expires_at'] . ' UTC') < time()) {
                    log_security_event('password_reset_invalid_token', ['token_hash' => $tokenHash]);
                    bad_request('رابط الاستعادة منتهي أو غير صالح. اطلب رابطاً جديداً.', 400);
                }

                db()->beginTransaction();
                try {
                    db()->prepare('UPDATE users SET password_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                        ->execute([password_hash($password, PASSWORD_DEFAULT), $row['user_id']]);
                    db()->prepare('UPDATE password_reset_tokens SET used_at = CURRENT_TIMESTAMP WHERE id = ?')
                        ->execute([$row['id']]);
                    db()->prepare('UPDATE password_reset_tokens SET used_at = CURRENT_TIMESTAMP WHERE user_id = ? AND used_at IS NULL')
                        ->execute([$row['user_id']]);
                    db()->commit();
                } catch (Throwable $e) {
                    db()->rollBack();
                    throw $e;
                }
                log_security_event('password_reset_completed', ['email' => $row['email']], $row['user_id']);
                json_response(['ok' => true, 'message' => 'تم تحديث كلمة المرور بنجاح. يمكنك تسجيل الدخول الآن.']);
            }

            if (($segments[0] ?? '') === 'users' && ($segments[1] ?? '') === 'verify-email' && $method === 'POST') {
                rate_limit('verify_email', 20, 900);
                ensure_email_verification_table();
                $data = input_json();
                $token = clean_string($data['token'] ?? '', 300);
                if ($token === '') bad_request('رابط التفعيل غير صالح', 400);
                $tokenHash = hash('sha256', $token);
                $stmt = db()->prepare('SELECT evt.*, u.email, u.name FROM email_verification_tokens evt JOIN users u ON u.id = evt.user_id WHERE evt.token_hash = ? LIMIT 1');
                $stmt->execute([$tokenHash]);
                $row = $stmt->fetch();
                if (!$row || !empty($row['used_at']) || strtotime($row['expires_at'] . ' UTC') < time()) {
                    log_security_event('email_verify_invalid_token', ['token_hash' => $tokenHash]);
                    bad_request('رابط التفعيل منتهي أو غير صالح. اطلب رابط تفعيل جديد.', 400);
                }
                db()->beginTransaction();
                try {
                    db()->prepare("UPDATE users SET status='active', email_verified_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$row['user_id']]);
                    db()->prepare('UPDATE email_verification_tokens SET used_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$row['id']]);
                    db()->prepare('UPDATE email_verification_tokens SET used_at = CURRENT_TIMESTAMP WHERE user_id = ? AND used_at IS NULL')->execute([$row['user_id']]);
                    db()->commit();
                } catch (Throwable $e) { db()->rollBack(); throw $e; }
                log_security_event('email_verified', ['email' => $row['email']], $row['user_id']);
                json_response(['ok' => true, 'message' => 'تم تفعيل الحساب بنجاح. يمكنك تسجيل الدخول الآن.']);
            }

            if (($segments[0] ?? '') === 'users' && ($segments[1] ?? '') === 'resend-verification' && $method === 'POST') {
                rate_limit('resend_verification', 5, 900);
                $data = input_json();
                verify_turnstile($data['turnstileToken'] ?? '', 'resend_verification');
                $email = clean_email($data['email'] ?? '');
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) json_response(['ok'=>true,'message'=>'إذا كان البريد مسجلاً وغير مفعل، سنرسل رابط تفعيل جديد.']);
                $stmt = db()->prepare('SELECT id,email,name,role,status,email_verified_at FROM users WHERE email = ? LIMIT 1');
                $stmt->execute([$email]);
                $user = $stmt->fetch();
                if (!$user || !empty($user['email_verified_at']) || ($user['status'] ?? '') === 'active') json_response(['ok'=>true,'message'=>'إذا كان البريد مسجلاً وغير مفعل، سنرسل رابط تفعيل جديد.']);
                $verify = create_email_verification($user);
                $sent = send_verification_email($user['email'], $user['name'] ?? '', $verify['url'], $verify['minutes']);
                log_security_event('email_verification_resent', ['email'=>$email, 'mail_sent'=>$sent], $user['id']);
                $response = ['ok'=>true,'mailSent'=>$sent,'message'=>'تم إرسال رابط تفعيل جديد إذا كان الحساب بحاجة للتفعيل.'];
                if (!empty($config['debug'])) { $response['debugVerificationUrl'] = $verify['url']; }
                json_response($response);
            }

            if (($segments[0] ?? '') === 'mentors') {
                if ($method === 'GET') {
                    if (!empty($segments[1]) && ($segments[2] ?? '') === 'availability') {
                        ensure_mentor_availability_table();
                        $stmt = db()->prepare('SELECT * FROM mentor_availability WHERE mentor_id = ? AND is_active = 1 ORDER BY day_of_week,start_time');
                        $stmt->execute([$segments[1]]);
                        json_response(['availability' => array_map('availability_out', $stmt->fetchAll())]);
                    }
                    if (!empty($segments[1])) {
                        $stmt = db()->prepare('SELECT * FROM mentors WHERE id = ? AND status = "active" LIMIT 1');
                        $stmt->execute([$segments[1]]);
                        $row = $stmt->fetch();
                        if (!$row) bad_request('Mentor not found', 404);
                        json_response(mentor_out($row));
                    }
                    $where = ['status = "active"'];
                    $vals = [];
                    $specialty = clean_string($_GET['specialty'] ?? ($_GET['track'] ?? ''), 120);
                    $language = clean_string($_GET['language'] ?? '', 80);
                    $level = clean_enum($_GET['level'] ?? '', ['beginner','intermediate','advanced','all'], '');
                    $cert = clean_string($_GET['certification'] ?? ($_GET['cert'] ?? ''), 80);
                    $maxRate = isset($_GET['max_rate']) ? (float)$_GET['max_rate'] : (isset($_GET['price_max']) ? (float)$_GET['price_max'] : 0);
                    $minRate = isset($_GET['min_rate']) ? (float)$_GET['min_rate'] : 0;
                    $q = clean_string($_GET['q'] ?? '', 120);
                    if ($specialty !== '') { $where[] = '(specialty LIKE ? OR bio_ar LIKE ?)'; $vals[] = "%$specialty%"; $vals[] = "%$specialty%"; }
                    if ($language !== '') { $where[] = 'languages LIKE ?'; $vals[] = "%$language%"; }
                    if ($level !== '' && $level !== 'all') { $where[] = '(level = ? OR level = "all")'; $vals[] = $level; }
                    if ($cert !== '') { $where[] = 'certifications LIKE ?'; $vals[] = "%$cert%"; }
                    if ($minRate > 0) { $where[] = 'hourly_rate >= ?'; $vals[] = $minRate; }
                    if ($maxRate > 0) { $where[] = 'hourly_rate <= ?'; $vals[] = $maxRate; }
                    if ($q !== '') { $where[] = '(name_ar LIKE ? OR name_en LIKE ? OR specialty LIKE ? OR bio_ar LIKE ? OR certifications LIKE ?)'; array_push($vals, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%"); }
                    $sql = 'SELECT * FROM mentors WHERE ' . implode(' AND ', $where) . ' ORDER BY rating DESC, created_at DESC';
                    $stmt = db()->prepare($sql); $stmt->execute($vals);
                    json_response(array_map('mentor_out', $stmt->fetchAll()));
                }
                if ($method === 'POST') {
                    $user = require_admin();
                    $data = input_json();
                    $id = $data['id'] ?? uuid();
                    $stmt = db()->prepare('INSERT INTO mentors (id,name_ar,name_en,specialty,experience_years,certifications,bio_ar,languages,hourly_rate,rating,review_count,availability,company_history,response_time_ar,image,session_pricing,status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                    $stmt->execute([
                        $id, $data['nameAr'] ?? '', $data['nameEn'] ?? '', $data['specialty'] ?? '', (int)($data['experienceYears'] ?? 0),
                        json_encode($data['certifications'] ?? [], JSON_UNESCAPED_UNICODE), $data['bioAr'] ?? '', json_encode($data['languages'] ?? [], JSON_UNESCAPED_UNICODE),
                        (float)($data['hourlyRate'] ?? 0), (float)($data['rating'] ?? 5), (int)($data['reviewCount'] ?? 0),
                        json_encode($data['availability'] ?? [], JSON_UNESCAPED_UNICODE), json_encode($data['companyHistory'] ?? [], JSON_UNESCAPED_UNICODE),
                        $data['responseTimeAr'] ?? '', $data['image'] ?? '', json_encode($data['sessionPricing'] ?? new \stdClass(), JSON_UNESCAPED_UNICODE), 'active'
                    ]);
                    $stmt = db()->prepare('SELECT * FROM mentors WHERE id = ?'); $stmt->execute([$id]);
                    json_response(mentor_out($stmt->fetch()), 201);
                }
            }

            if (($segments[0] ?? '') === 'sessions') {
                $user = require_verified_user();
                if ($method === 'GET') {
                    if (($user['role'] ?? '') === 'admin') {
                        $stmt = db()->query('SELECT * FROM sessions ORDER BY created_at DESC');
                    } else {
                        $stmt = db()->prepare('SELECT * FROM sessions WHERE user_id = ? ORDER BY created_at DESC');
                        $stmt->execute([$user['id']]);
                    }
                    json_response(array_map('session_out', $stmt->fetchAll()));
                }
                if ($method === 'POST') {
                    $data = input_json();
                    $mentorId = $data['mentorId'] ?? '';
                    $stmt = db()->prepare('SELECT * FROM mentors WHERE id = ? AND status = "active" LIMIT 1');
                    $stmt->execute([$mentorId]);
                    $mentor = $stmt->fetch();
                    if (!$mentor) bad_request('Mentor not found', 404);
                    $sessionDate = normalize_session_date($data['sessionDate'] ?? '') ?: null;
                    $sessionTime = normalize_session_time($data['sessionTime'] ?? '');
                    if (!$sessionDate || $sessionTime === '') bad_request('حدد تاريخ ووقت الجلسة.', 400);
                    if (!mentor_has_availability($mentorId, $sessionDate, $sessionTime)) bad_request('هذا الوقت خارج أوقات توفر المرشد. اختر وقتاً آخر.', 409);
                    if (booking_conflicts($mentorId, $sessionDate, $sessionTime)) bad_request('هذا الموعد محجوز بالفعل مع هذا المرشد. اختر وقتاً آخر.', 409);
                    $plan = get_plan_price($mentor, $data['sessionTypeId'] ?? 'mentor-60');
                    $id = uuid();
                    $stmt = db()->prepare('INSERT INTO sessions (id,user_id,mentor_id,session_date,session_time,timezone,notes,session_type_id,session_title,duration_minutes,amount,currency,payment_status,status,meeting_platform,meeting_link) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                    $stmt->execute([
                        $id, $user['id'], $mentorId, $sessionDate, $sessionTime, clean_string($data['timezone'] ?? 'Asia/Jerusalem', 100), clean_string($data['notes'] ?? '', 2000),
                        $plan['id'], $plan['title'], (int)$plan['duration'], (float)$plan['price'], normalize_currency($config['paypal_currency'] ?? 'USD'),
                        'pending_payment', 'pending_payment', $plan['platform'], ''
                    ]);
                    $stmt = db()->prepare('SELECT * FROM sessions WHERE id = ?'); $stmt->execute([$id]);
                    $createdSession = $stmt->fetch();
                    send_booking_created_email($user, $createdSession, $mentor);
                    log_activity('booking_created', $user, 'session', $id, ['mentor_id'=>$mentorId]);
                    json_response(session_out($createdSession), 201);
                }
                if (!empty($segments[1]) && in_array(($segments[2] ?? ''), ['cancel','reschedule'], true) && $method === 'POST') {
                    $id = $segments[1];
                    $action = $segments[2];
                    $stmt = db()->prepare('SELECT * FROM sessions WHERE id = ? LIMIT 1'); $stmt->execute([$id]);
                    $existing = $stmt->fetch();
                    if (!$existing) bad_request('Session not found', 404);
                    if (($user['role'] ?? '') !== 'admin' && $existing['user_id'] !== $user['id']) bad_request('Forbidden', 403);
                    if ($action === 'cancel') {
                        if (!in_array($existing['status'], ['paid','confirmed'], true) && !in_array($existing['payment_status'], ['paid'], true)) bad_request('لا يمكن إلغاء جلسة غير مؤكدة.', 400);
                        booking_change_policy_allows($existing, 'cancel');
                        db()->prepare("UPDATE sessions SET status='cancelled', payout_status='refunded', updated_at=CURRENT_TIMESTAMP WHERE id=?")->execute([$id]);
                        log_activity('session_cancelled', $user, 'session', $id, []);
                    } else {
                        $data = input_json();
                        $newDate = normalize_session_date($data['newDate'] ?? $data['sessionDate'] ?? '');
                        $newTime = normalize_session_time($data['newTime'] ?? $data['sessionTime'] ?? '');
                        if (!$newDate || !$newTime) bad_request('حدد التاريخ والوقت الجديدين.', 400);
                        booking_change_policy_allows($existing, 'reschedule');
                        if (!mentor_has_availability($existing['mentor_id'], $newDate, $newTime)) bad_request('هذا الوقت غير متاح لهذا المرشد.', 409);
                        if (booking_conflicts($existing['mentor_id'], $newDate, $newTime, $id)) bad_request('هذا الموعد محجوز بالفعل مع هذا المرشد.', 409);
                        db()->prepare('UPDATE sessions SET session_date=?, session_time=?, timezone=?, updated_at=CURRENT_TIMESTAMP WHERE id=?')
                            ->execute([$newDate, $newTime, clean_string($data['timezone'] ?? ($existing['timezone'] ?? 'Asia/Jerusalem'), 100), $id]);
                        log_activity('session_rescheduled', $user, 'session', $id, ['newDate'=>$newDate, 'newTime'=>$newTime]);
                    }
                    $stmt = db()->prepare('SELECT * FROM sessions WHERE id = ?'); $stmt->execute([$id]);
                    json_response(session_out($stmt->fetch()));
                }
                if (($method === 'PUT' || $method === 'PATCH') && !empty($segments[1])) {
                    $id = $segments[1];
                    $data = input_json();
                    $stmt = db()->prepare('SELECT * FROM sessions WHERE id = ? LIMIT 1'); $stmt->execute([$id]);
                    $existing = $stmt->fetch();
                    if (!$existing) bad_request('Session not found', 404);
                    if (($user['role'] ?? '') !== 'admin' && $existing['user_id'] !== $user['id']) bad_request('Forbidden', 403);
                    if (is_admin($user)) {
                        $allowed = [
                            'status'=>'status','paymentStatus'=>'payment_status','meetingLink'=>'meeting_link','meetingPlatform'=>'meeting_platform','notes'=>'notes',
                            'sessionDate'=>'session_date','sessionTime'=>'session_time'
                        ];
                    } else {
                        // Users may edit notes and request date/time changes only. Payment/status fields are server/admin controlled.
                        $allowed = ['notes'=>'notes','sessionDate'=>'session_date','sessionTime'=>'session_time'];
                    }
                    if (array_key_exists('status', $data) && $data['status'] === 'cancelled') booking_change_policy_allows($existing, 'cancel');
                    if (array_key_exists('sessionDate', $data) || array_key_exists('sessionTime', $data)) {
                        booking_change_policy_allows($existing, 'reschedule');
                        $newDate = normalize_session_date($data['sessionDate'] ?? $existing['session_date']);
                        $newTime = normalize_session_time($data['sessionTime'] ?? $existing['session_time']);
                        if (!mentor_has_availability($existing['mentor_id'], $newDate, $newTime)) bad_request('هذا الوقت خارج أوقات توفر المرشد.', 409);
                        if (booking_conflicts($existing['mentor_id'], $newDate, $newTime, $id)) bad_request('هذا الموعد محجوز بالفعل.', 409);
                    }
                    $sets = []; $vals = [];
                    foreach ($allowed as $k=>$col) if (array_key_exists($k, $data)) {
                        $v = $data[$k];
                        if ($k === 'meetingLink') $v = normalize_url_or_empty($v);
                        elseif (in_array($k, ['notes'], true)) $v = clean_string($v, 2000);
                        elseif ($k === 'sessionDate') $v = normalize_session_date($v);
                        elseif ($k === 'sessionTime') $v = normalize_session_time($v);
                        elseif (in_array($k, ['meetingPlatform','status','paymentStatus'], true)) $v = clean_string($v, 100);
                        $sets[] = "$col = ?"; $vals[] = $v;
                    }
                    if ($sets) {
                        $sets[] = 'updated_at = CURRENT_TIMESTAMP'; $vals[] = $id;
                        db()->prepare('UPDATE sessions SET ' . implode(',', $sets) . ' WHERE id = ?')->execute($vals);
                    }
                    $stmt = db()->prepare('SELECT * FROM sessions WHERE id = ?'); $stmt->execute([$id]);
                    json_response(session_out($stmt->fetch()));
                }
            }

            if (($segments[0] ?? '') === 'checkout') {
                if (($segments[1] ?? '') === 'config' && $method === 'GET') {
                    json_response([
                        'paypalEnabled' => paypal_enabled(),
                        'paypalClientId' => paypal_enabled() ? ($config['paypal_client_id'] ?? '') : '',
                        'paypalMode' => $config['paypal_mode'] ?? 'sandbox',
                        'currency' => $config['paypal_currency'] ?? 'USD',
                    ]);
                }
                if (($segments[1] ?? '') === 'session' && !empty($segments[2]) && $method === 'GET') {
                    $user = require_user();
                    $session = get_session_with_mentor($segments[2]);
                    if (!$session) bad_request('Session not found', 404);
                    if (!is_admin($user) && $session['user_id'] !== $user['id']) bad_request('Forbidden', 403);
                    $out = session_out($session);
                    $out['mentor'] = [
                        'id' => $session['mentor_id'], 'nameAr' => $session['mentor_name_ar'], 'nameEn' => $session['mentor_name_en'],
                        'name' => $session['mentor_name_en'] ?: $session['mentor_name_ar'], 'specialty' => $session['mentor_specialty'], 'image' => $session['mentor_image']
                    ];
                    $out['quote'] = calculate_quote($session, '');
                    json_response($out);
                }
                if (($segments[1] ?? '') === 'create-order' && $method === 'POST') {
                    rate_limit('checkout_create', 20, 300);
                    $user = require_user();
                    $data = input_json();
                    $sessionId = $data['sessionId'] ?? '';
                    $session = get_session_with_mentor($sessionId);
                    if (!$session) bad_request('Session not found', 404);
                    if (!is_admin($user) && $session['user_id'] !== $user['id']) bad_request('Forbidden', 403);
                    if ($session['payment_status'] === 'paid') bad_request('Session already paid', 409);
                    $quote = calculate_quote($session, $data['couponCode'] ?? '');
                    if ($quote['totalAmount'] <= 0) bad_request('Total amount must be greater than zero', 400);
                    $token = paypal_access_token();
                    $order = http_json('POST', paypal_base_url() . '/v2/checkout/orders', [
                        'Content-Type: application/json', 'Authorization: Bearer ' . $token, 'PayPal-Request-Id: ' . uuid()
                    ], [
                        'intent' => 'CAPTURE',
                        'purchase_units' => [[
                            'reference_id' => $sessionId,
                            'description' => $session['session_title'] ?: 'Green Armor Mentor Session',
                            'amount' => ['currency_code' => $quote['currency'], 'value' => number_format($quote['totalAmount'], 2, '.', '')],
                        ]],
                        'application_context' => [
                            'brand_name' => 'Green Armor Mentor',
                            'user_action' => 'PAY_NOW',
                            'return_url' => rtrim($config['app_url'] ?? '', '/') . '/booking-confirmation/' . $sessionId,
                            'cancel_url' => rtrim($config['app_url'] ?? '', '/') . '/checkout/' . $sessionId,
                        ]
                    ]);
                    $paymentId = uuid();
                    db()->prepare('INSERT INTO payments (id,session_id,user_id,provider,provider_order_id,amount,discount_amount,currency,coupon_code,status,raw_response) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                        ->execute([$paymentId, $sessionId, $user['id'], 'paypal', $order['id'] ?? '', $quote['totalAmount'], $quote['discountAmount'], $quote['currency'], $quote['couponCode'], 'created', json_encode($order, JSON_UNESCAPED_UNICODE)]);
                    json_response(['orderId' => $order['id'], 'paymentId' => $paymentId, 'quote' => $quote]);
                }
                if (($segments[1] ?? '') === 'capture-order' && $method === 'POST') {
                    rate_limit('checkout_capture', 20, 300);
                    $user = require_user();
                    $data = input_json();
                    $sessionId = $data['sessionId'] ?? '';
                    $orderId = $data['orderId'] ?? '';
                    $session = get_session_with_mentor($sessionId);
                    if (!$session) bad_request('Session not found', 404);
                    if (!is_admin($user) && $session['user_id'] !== $user['id']) bad_request('Forbidden', 403);
                    if ($orderId === '') bad_request('Missing orderId');
                    $quote = calculate_quote($session, $data['couponCode'] ?? '');
                    verify_payment_row_for_capture($orderId, $sessionId, $user);
                    $token = paypal_access_token();
                    $capture = http_json('POST', paypal_base_url() . '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture', [
                        'Content-Type: application/json', 'Authorization: Bearer ' . $token, 'PayPal-Request-Id: ' . uuid()
                    ], new \stdClass());
                    $status = $capture['status'] ?? '';
                    $captureId = $capture['purchase_units'][0]['payments']['captures'][0]['id'] ?? '';
                    if ($status !== 'COMPLETED') bad_request('Payment not completed', 402);
                    verify_paypal_capture_matches($capture, $sessionId, $quote);
                    $commissionPercent = (float)($session['mentor_default_commission_percent'] ?? $session['mentor_commission_percent'] ?? 70);
                    if ($commissionPercent <= 0) $commissionPercent = 70.0;
                    $commissionPercent = min(max($commissionPercent,0),100);
                    $mentorEarning = round($quote['totalAmount'] * $commissionPercent / 100, 2);
                    $platformFee = round($quote['totalAmount'] - $mentorEarning, 2);
                    db()->prepare('UPDATE sessions SET payment_status = "paid", status = "confirmed", amount = ?, mentor_commission_percent = ?, mentor_earning_amount = ?, platform_fee_amount = ?, payout_status = "unpaid", updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                        ->execute([$quote['totalAmount'], $commissionPercent, $mentorEarning, $platformFee, $sessionId]);
                    db()->prepare('UPDATE payments SET status = "captured", provider_capture_id = ?, raw_response = ?, updated_at = CURRENT_TIMESTAMP WHERE provider_order_id = ? AND session_id = ?')
                        ->execute([$captureId, json_encode($capture, JSON_UNESCAPED_UNICODE), $orderId, $sessionId]);
                    if (!empty($quote['couponId'])) {
                        db()->prepare('UPDATE coupons SET used_count = used_count + 1 WHERE id = ?')->execute([$quote['couponId']]);
                        db()->prepare('INSERT INTO coupon_redemptions (id,coupon_id,session_id,user_id,discount_amount) VALUES (?,?,?,?,?)')
                            ->execute([uuid(), $quote['couponId'], $sessionId, $user['id'], $quote['discountAmount']]);
                    }
                    $stmt = db()->prepare('SELECT * FROM sessions WHERE id = ?'); $stmt->execute([$sessionId]);
                    $paidSession = $stmt->fetch();
                    send_payment_confirmed_email($user, $paidSession ?: $session);
                    log_activity('payment_confirmed', $user, 'session', $sessionId, ['order_id'=>$orderId, 'capture_id'=>$captureId, 'mentor_earning'=>$mentorEarning, 'platform_fee'=>$platformFee]);
                    json_response(['ok' => true, 'session' => session_out($paidSession ?: $session)]);
                }
            }

            if (($segments[0] ?? '') === 'coupons' && in_array(($segments[1] ?? ''), ['validate','apply'], true) && $method === 'POST') {
                rate_limit('coupon', 30, 300);
                $user = require_user();
                $data = input_json();
                $session = get_session_with_mentor($data['sessionId'] ?? '');
                if (!$session) bad_request('Session not found', 404);
                if (!is_admin($user) && $session['user_id'] !== $user['id']) bad_request('Forbidden', 403);
                json_response(['quote' => calculate_quote($session, $data['couponCode'] ?? '')]);
            }


            if (($segments[0] ?? '') === 'paypal' && in_array(($segments[1] ?? ''), ['create-order','capture-order'], true) && $method === 'POST') {
                // Compatibility aliases. The main implementation lives under /checkout/*.
                $_GET['path'] = 'checkout/' . $segments[1];
                $segments = ['checkout', $segments[1]];
                // Intentionally fall through is not possible in this single-file router, so duplicate via local request body handling.
                $user = require_user();
                $data = input_json();
                if (($segments[1] ?? '') === 'create-order') {
                    rate_limit('checkout_create', 20, 300);
                    $sessionId = $data['sessionId'] ?? '';
                    $session = get_session_with_mentor($sessionId);
                    if (!$session) bad_request('Session not found', 404);
                    if (!is_admin($user) && $session['user_id'] !== $user['id']) bad_request('Forbidden', 403);
                    if ($session['payment_status'] === 'paid') bad_request('Session already paid', 409);
                    $quote = calculate_quote($session, $data['couponCode'] ?? '');
                    if ($quote['totalAmount'] <= 0) bad_request('Total amount must be greater than zero', 400);
                    $token = paypal_access_token();
                    $order = http_json('POST', paypal_base_url() . '/v2/checkout/orders', [
                        'Content-Type: application/json', 'Authorization: Bearer ' . $token, 'PayPal-Request-Id: ' . uuid()
                    ], [
                        'intent' => 'CAPTURE',
                        'purchase_units' => [[
                            'reference_id' => $sessionId,
                            'description' => $session['session_title'] ?: 'Green Armor Mentor Session',
                            'amount' => ['currency_code' => $quote['currency'], 'value' => number_format($quote['totalAmount'], 2, '.', '')],
                        ]],
                        'application_context' => [
                            'brand_name' => 'Green Armor Mentor',
                            'user_action' => 'PAY_NOW',
                            'return_url' => rtrim($config['app_url'] ?? '', '/') . '/booking-confirmation/' . $sessionId,
                            'cancel_url' => rtrim($config['app_url'] ?? '', '/') . '/checkout/' . $sessionId,
                        ]
                    ]);
                    $paymentId = uuid();
                    db()->prepare('INSERT INTO payments (id,session_id,user_id,provider,provider_order_id,amount,discount_amount,currency,coupon_code,status,raw_response) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                        ->execute([$paymentId, $sessionId, $user['id'], 'paypal', $order['id'] ?? '', $quote['totalAmount'], $quote['discountAmount'], $quote['currency'], $quote['couponCode'], 'created', json_encode($order, JSON_UNESCAPED_UNICODE)]);
                    json_response(['orderId' => $order['id'], 'paymentId' => $paymentId, 'quote' => $quote]);
                }
                if (($segments[1] ?? '') === 'capture-order') {
                    rate_limit('checkout_capture', 20, 300);
                    $sessionId = $data['sessionId'] ?? '';
                    $orderId = $data['orderId'] ?? '';
                    $session = get_session_with_mentor($sessionId);
                    if (!$session) bad_request('Session not found', 404);
                    if (!is_admin($user) && $session['user_id'] !== $user['id']) bad_request('Forbidden', 403);
                    if ($orderId === '') bad_request('Missing orderId');
                    $quote = calculate_quote($session, $data['couponCode'] ?? '');
                    verify_payment_row_for_capture($orderId, $sessionId, $user);
                    $token = paypal_access_token();
                    $capture = http_json('POST', paypal_base_url() . '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture', [
                        'Content-Type: application/json', 'Authorization: Bearer ' . $token, 'PayPal-Request-Id: ' . uuid()
                    ], new \stdClass());
                    $status = $capture['status'] ?? '';
                    $captureId = $capture['purchase_units'][0]['payments']['captures'][0]['id'] ?? '';
                    if ($status !== 'COMPLETED') bad_request('Payment not completed', 402);
                    verify_paypal_capture_matches($capture, $sessionId, $quote);
                    $commissionPercent = (float)($session['mentor_default_commission_percent'] ?? $session['mentor_commission_percent'] ?? 70);
                    if ($commissionPercent <= 0) $commissionPercent = 70.0;
                    $commissionPercent = min(max($commissionPercent,0),100);
                    $mentorEarning = round($quote['totalAmount'] * $commissionPercent / 100, 2);
                    $platformFee = round($quote['totalAmount'] - $mentorEarning, 2);
                    db()->prepare('UPDATE sessions SET payment_status = "paid", status = "confirmed", amount = ?, mentor_commission_percent = ?, mentor_earning_amount = ?, platform_fee_amount = ?, payout_status = "unpaid", updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                        ->execute([$quote['totalAmount'], $commissionPercent, $mentorEarning, $platformFee, $sessionId]);
                    db()->prepare('UPDATE payments SET status = "captured", provider_capture_id = ?, raw_response = ?, updated_at = CURRENT_TIMESTAMP WHERE provider_order_id = ? AND session_id = ?')
                        ->execute([$captureId, json_encode($capture, JSON_UNESCAPED_UNICODE), $orderId, $sessionId]);
                    if (!empty($quote['couponId'])) {
                        db()->prepare('UPDATE coupons SET used_count = used_count + 1 WHERE id = ?')->execute([$quote['couponId']]);
                        db()->prepare('INSERT INTO coupon_redemptions (id,coupon_id,session_id,user_id,discount_amount) VALUES (?,?,?,?,?)')
                            ->execute([uuid(), $quote['couponId'], $sessionId, $user['id'], $quote['discountAmount']]);
                    }
                    $stmt = db()->prepare('SELECT * FROM sessions WHERE id = ?'); $stmt->execute([$sessionId]);
                    $paidSession = $stmt->fetch();
                    send_payment_confirmed_email($user, $paidSession ?: $session);
                    log_activity('payment_confirmed', $user, 'session', $sessionId, ['order_id'=>$orderId, 'capture_id'=>$captureId, 'mentor_earning'=>$mentorEarning, 'platform_fee'=>$platformFee]);
                    json_response(['ok' => true, 'session' => session_out($paidSession ?: $session)]);
                }
            }


            if (($segments[0] ?? '') === 'mentor' && ($segments[1] ?? '') === 'availability') {
                $user = require_verified_user();
                if (($user['role'] ?? '') !== 'mentor' && ($user['role'] ?? '') !== 'admin') bad_request('Forbidden', 403);
                ensure_mentor_availability_table();
                $mentorId = $user['id'];
                if (($user['role'] ?? '') === 'admin' && !empty($segments[2])) $mentorId = $segments[2];
                if ($method === 'GET') {
                    $stmt = db()->prepare('SELECT * FROM mentor_availability WHERE mentor_id = ? ORDER BY day_of_week,start_time');
                    $stmt->execute([$mentorId]);
                    json_response(['availability' => array_map('availability_out', $stmt->fetchAll())]);
                }
                if ($method === 'PATCH' || $method === 'POST') {
                    $data = input_json();
                    $slots = sanitize_availability_slots($data['availability'] ?? []);
                    db()->beginTransaction();
                    try {
                        db()->prepare('DELETE FROM mentor_availability WHERE mentor_id = ?')->execute([$mentorId]);
                        $stmt = db()->prepare('INSERT INTO mentor_availability (id,mentor_id,day_of_week,start_time,end_time,timezone,is_active) VALUES (?,?,?,?,?,?,?)');
                        foreach ($slots as $slot) $stmt->execute([uuid(), $mentorId, $slot['dayOfWeek'], $slot['startTime'] . ':00', $slot['endTime'] . ':00', $slot['timezone'], $slot['isActive'] ? 1 : 0]);
                        $publicAvailability = array_map(fn($s) => ['day'=>$s['dayOfWeek'], 'start'=>$s['startTime'], 'end'=>$s['endTime'], 'timezone'=>$s['timezone']], $slots);
                        try { db()->prepare('UPDATE mentors SET availability = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([json_encode($publicAvailability, JSON_UNESCAPED_UNICODE), $mentorId]); } catch (Throwable $e) {}
                        db()->commit();
                    } catch (Throwable $e) { db()->rollBack(); throw $e; }
                    log_activity('mentor_availability_updated', $user, 'mentor', $mentorId, ['slots'=>count($slots)]);
                    json_response(['ok'=>true, 'availability'=>$slots]);
                }
                bad_request('Method not allowed', 405);
            }

            if (($segments[0] ?? '') === 'admin' && ($segments[1] ?? '') === 'mentor-applications') {
                $admin = require_admin();
                ensure_mentor_applications_table();
                if ($method === 'GET') {
                    $status = clean_string($_GET['status'] ?? '', 40);
                    if ($status !== '') { $stmt = db()->prepare('SELECT * FROM mentor_applications WHERE status = ? ORDER BY created_at DESC'); $stmt->execute([$status]); }
                    else { $stmt = db()->query('SELECT * FROM mentor_applications ORDER BY created_at DESC'); }
                    json_response(['applications' => array_map('application_out', $stmt->fetchAll())]);
                }
                if (($method === 'PATCH' || $method === 'POST') && !empty($segments[2])) {
                    $data = input_json();
                    $action = clean_enum($data['action'] ?? '', ['approve','reject'], 'reject');
                    $stmt = db()->prepare('SELECT * FROM mentor_applications WHERE id = ? LIMIT 1'); $stmt->execute([$segments[2]]);
                    $app = $stmt->fetch(); if (!$app) bad_request('طلب المرشد غير موجود', 404);
                    if ($action === 'approve') {
                        $commission = min(max((float)($data['commissionPercent'] ?? 70), 0), 100);
                        $rate = (float)($data['hourlyRate'] ?? ($app['proposed_hourly_rate'] ?? 75));
                        $name = $app['name'] ?: 'Mentor';
                        db()->beginTransaction();
                        try {
                            db()->prepare("INSERT INTO mentors (id,name_ar,name_en,specialty,experience_years,certifications,bio_ar,languages,hourly_rate,rating,review_count,availability,company_history,response_time_ar,image,session_pricing,status,commission_percent,paypal_email) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE name_ar=VALUES(name_ar), name_en=VALUES(name_en), specialty=VALUES(specialty), experience_years=VALUES(experience_years), certifications=VALUES(certifications), bio_ar=VALUES(bio_ar), languages=VALUES(languages), hourly_rate=VALUES(hourly_rate), status='active', commission_percent=VALUES(commission_percent), paypal_email=VALUES(paypal_email), updated_at=CURRENT_TIMESTAMP")
                              ->execute([$app['user_id'], $name, $name, $app['specialty'] ?: $app['cybersecurity_track'], (int)$app['experience_years'], $app['certifications'] ?: json_encode([]), $app['bio'] ?: '', $app['languages'] ?: json_encode(['Arabic']), $rate, 5, 0, json_encode([]), json_encode([]), 'خلال 24 ساعة', '', json_encode(new \stdClass()), 'active', $commission, $app['paypal_email'] ?? '']);
                            db()->prepare("UPDATE users SET mentor_approval_status='approved', status='active', updated_at=CURRENT_TIMESTAMP WHERE id=?")->execute([$app['user_id']]);
                            db()->prepare("UPDATE mentor_applications SET status='approved', admin_note=?, reviewed_by=?, reviewed_at=CURRENT_TIMESTAMP WHERE id=?")->execute([clean_string($data['adminNote'] ?? '', 1000), $admin['id'], $app['id']]);
                            db()->commit();
                        } catch (Throwable $e) { db()->rollBack(); throw $e; }
                        log_activity('mentor_application_approved', $admin, 'mentor_application', $app['id'], ['user_id'=>$app['user_id']]);
                    } else {
                        db()->prepare("UPDATE users SET mentor_approval_status='rejected', updated_at=CURRENT_TIMESTAMP WHERE id=?")->execute([$app['user_id']]);
                        db()->prepare("UPDATE mentor_applications SET status='rejected', admin_note=?, reviewed_by=?, reviewed_at=CURRENT_TIMESTAMP WHERE id=?")->execute([clean_string($data['adminNote'] ?? '', 1000), $admin['id'], $app['id']]);
                        log_activity('mentor_application_rejected', $admin, 'mentor_application', $app['id'], ['user_id'=>$app['user_id']]);
                    }
                    $stmt = db()->prepare('SELECT * FROM mentor_applications WHERE id=?'); $stmt->execute([$segments[2]]);
                    json_response(['application'=>application_out($stmt->fetch())]);
                }
            }



            if (($segments[0] ?? '') === 'admin' && ($segments[1] ?? '') === 'stats' && $method === 'GET') {
                require_admin();
                $one = function($sql) { $stmt = db()->query($sql); $row = $stmt->fetch(); return $row ? array_values($row)[0] : 0; };
                json_response([
                    'totalMentors' => (int)$one("SELECT COUNT(*) FROM mentors WHERE status='active'"),
                    'totalUsers' => (int)$one("SELECT COUNT(*) FROM users WHERE role='user'"),
                    'totalSessions' => (int)$one("SELECT COUNT(*) FROM sessions"),
                    'totalRevenue' => (float)$one("SELECT COALESCE(SUM(amount),0) FROM payments WHERE status IN ('captured','paid')"),
                    'pendingApplications' => (int)$one("SELECT COUNT(*) FROM mentor_applications WHERE status='pending_review'"),
                    'unpaidPayouts' => (float)$one("SELECT COALESCE(SUM(mentor_earning_amount),0) FROM sessions WHERE payment_status='paid' AND payout_status<>'paid'")
                ]);
            }

            if (($segments[0] ?? '') === 'admin' && ($segments[1] ?? '') === 'mentors') {
                require_admin();
                if ($method === 'GET') {
                    $stmt = db()->query('SELECT * FROM mentors ORDER BY created_at DESC');
                    json_response(['mentors' => array_map('mentor_out', $stmt->fetchAll())]);
                }
                if ($method === 'POST') {
                    $data = input_json();
                    $id = clean_string($data['id'] ?? '', 64) ?: uuid();
                    $stmt = db()->prepare('INSERT INTO mentors (id,name_ar,name_en,specialty,experience_years,certifications,bio_ar,languages,hourly_rate,rating,review_count,availability,company_history,response_time_ar,image,session_pricing,status,commission_percent,paypal_email) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                    $stmt->execute([
                        $id,
                        clean_string($data['nameAr'] ?? '', 190), clean_string($data['nameEn'] ?? '', 190), clean_string($data['specialty'] ?? '', 190), (int)($data['experienceYears'] ?? 0),
                        json_encode($data['certifications'] ?? [], JSON_UNESCAPED_UNICODE), clean_string($data['bioAr'] ?? '', 5000), json_encode($data['languages'] ?? [], JSON_UNESCAPED_UNICODE),
                        (float)($data['hourlyRate'] ?? 0), (float)($data['rating'] ?? 5), (int)($data['reviewCount'] ?? 0),
                        json_encode($data['availability'] ?? [], JSON_UNESCAPED_UNICODE), json_encode($data['companyHistory'] ?? [], JSON_UNESCAPED_UNICODE),
                        clean_string($data['responseTimeAr'] ?? '', 190), clean_string($data['image'] ?? '', 1000), json_encode($data['sessionPricing'] ?? new \stdClass(), JSON_UNESCAPED_UNICODE),
                        clean_string($data['status'] ?? 'active', 30), min(max((float)($data['commissionPercent'] ?? 70), 0), 100), normalize_paypal_email($data['paypalEmail'] ?? '')
                    ]);
                    $stmt = db()->prepare('SELECT * FROM mentors WHERE id = ?'); $stmt->execute([$id]);
                    json_response(['mentor' => mentor_out($stmt->fetch())], 201);
                }
                if (($method === 'PATCH' || $method === 'PUT') && !empty($segments[2])) {
                    $data = input_json();
                    $sets = []; $vals = [];
                    $map = ['nameAr'=>'name_ar','nameEn'=>'name_en','specialty'=>'specialty','experienceYears'=>'experience_years','hourlyRate'=>'hourly_rate','rating'=>'rating','reviewCount'=>'review_count','bioAr'=>'bio_ar','responseTimeAr'=>'response_time_ar','image'=>'image','status'=>'status','commissionPercent'=>'commission_percent','paypalEmail'=>'paypal_email'];
                    foreach ($map as $k=>$col) if (array_key_exists($k, $data)) {
                        $v = $data[$k];
                        if ($k === 'paypalEmail') $v = normalize_paypal_email($v);
                        if ($k === 'commissionPercent') $v = min(max((float)$v, 0), 100);
                        $sets[] = "$col = ?"; $vals[] = $v;
                    }
                    foreach (['certifications'=>'certifications','languages'=>'languages','availability'=>'availability','companyHistory'=>'company_history','sessionPricing'=>'session_pricing'] as $k=>$col) if (array_key_exists($k, $data)) { $sets[] = "$col = ?"; $vals[] = json_encode($data[$k], JSON_UNESCAPED_UNICODE); }
                    if ($sets) { $sets[] = 'updated_at = CURRENT_TIMESTAMP'; $vals[] = $segments[2]; db()->prepare('UPDATE mentors SET ' . implode(',', $sets) . ' WHERE id = ?')->execute($vals); }
                    $stmt = db()->prepare('SELECT * FROM mentors WHERE id = ?'); $stmt->execute([$segments[2]]);
                    $row = $stmt->fetch(); if (!$row) bad_request('Mentor not found', 404);
                    json_response(['mentor' => mentor_out($row)]);
                }
                if ($method === 'DELETE' && !empty($segments[2])) {
                    db()->prepare("UPDATE mentors SET status='inactive', updated_at=CURRENT_TIMESTAMP WHERE id=?")->execute([$segments[2]]);
                    json_response(['ok'=>true]);
                }
            }

            if (($segments[0] ?? '') === 'admin' && ($segments[1] ?? '') === 'mentees' && $method === 'GET') {
                require_admin();
                $stmt = db()->query("SELECT u.id,u.name,u.email,u.country,u.cybersecurity_track,u.learning_goal,u.status,u.email_verified_at,u.created_at, COUNT(s.id) sessions_count FROM users u LEFT JOIN sessions s ON s.user_id=u.id WHERE u.role='user' GROUP BY u.id ORDER BY u.created_at DESC LIMIT 500");
                $rows = array_map(function($u){ return [
                    'id'=>$u['id'], 'name'=>$u['name'], 'email'=>$u['email'], 'country'=>$u['country'], 'track'=>$u['cybersecurity_track'], 'goal'=>$u['learning_goal'],
                    'status'=>$u['status'], 'emailVerifiedAt'=>$u['email_verified_at'], 'sessionsCompleted'=>(int)$u['sessions_count'], 'created'=>$u['created_at']
                ]; }, $stmt->fetchAll());
                json_response(['mentees'=>$rows]);
            }

            if (($segments[0] ?? '') === 'admin' && ($segments[1] ?? '') === 'sessions' && $method === 'GET') {
                require_admin();
                $stmt = db()->query('SELECT s.*, u.name user_name, u.email user_email, m.name_ar mentor_name_ar, m.name_en mentor_name_en FROM sessions s LEFT JOIN users u ON u.id = s.user_id LEFT JOIN mentors m ON m.id = s.mentor_id ORDER BY s.created_at DESC LIMIT 500');
                $rows = array_map(function($row) {
                    $out = session_out($row);
                    $out['userName'] = $row['user_name'] ?? '';
                    $out['userEmail'] = $row['user_email'] ?? '';
                    $out['mentorName'] = $row['mentor_name_ar'] ?: ($row['mentor_name_en'] ?? '');
                    return $out;
                }, $stmt->fetchAll());
                json_response(['sessions' => $rows]);
            }

            if (($segments[0] ?? '') === 'admin' && ($segments[1] ?? '') === 'activity-logs' && $method === 'GET') {
                require_admin();
                ensure_activity_logs_table();
                $stmt = db()->query('SELECT * FROM activity_logs ORDER BY created_at DESC LIMIT 500');
                json_response(['logs' => array_map(function($r){ return ['id'=>$r['id'],'userId'=>$r['user_id'],'actorRole'=>$r['actor_role'],'action'=>$r['action'],'entityType'=>$r['entity_type'],'entityId'=>$r['entity_id'],'ipAddress'=>$r['ip_address'],'details'=>decode_json_field($r['details'], []),'createdAt'=>$r['created_at']]; }, $stmt->fetchAll())]);
            }

            if (($segments[0] ?? '') === 'admin' && ($segments[1] ?? '') === 'coupons') {
                require_admin();
                if ($method === 'GET') {
                    $stmt = db()->query('SELECT * FROM coupons ORDER BY created_at DESC');
                    json_response(['coupons' => array_map('coupon_out', $stmt->fetchAll())]);
                }
                if ($method === 'POST') {
                    $data = input_json();
                    $code = strtoupper(trim($data['code'] ?? ''));
                    if ($code === '') bad_request('Coupon code is required');
                    $type = in_array(($data['discountType'] ?? 'percentage'), ['percentage','fixed'], true) ? $data['discountType'] : 'percentage';
                    $value = (float)($data['discountValue'] ?? 0);
                    if ($value <= 0) bad_request('Discount value must be greater than zero');
                    if ($type === 'percentage' && $value > 100) bad_request('Percentage cannot exceed 100');
                    $id = uuid();
                    db()->prepare('INSERT INTO coupons (id,code,discount_type,discount_value,max_uses,expires_at,is_active,mentor_id,session_type_id) VALUES (?,?,?,?,?,?,?,?,?)')
                        ->execute([$id, $code, $type, $value, $data['maxUses'] ?? null, ($data['expiresAt'] ?? '') ?: null, !empty($data['isActive']) ? 1 : 0, ($data['mentorId'] ?? '') ?: null, ($data['sessionTypeId'] ?? '') ?: null]);
                    $stmt = db()->prepare('SELECT * FROM coupons WHERE id = ?'); $stmt->execute([$id]);
                    json_response(['coupon' => coupon_out($stmt->fetch())], 201);
                }
                if (($method === 'PATCH' || $method === 'PUT') && !empty($segments[2])) {
                    $data = input_json();
                    $sets = []; $vals = [];
                    $map = ['code'=>'code','discountType'=>'discount_type','discountValue'=>'discount_value','maxUses'=>'max_uses','expiresAt'=>'expires_at','isActive'=>'is_active','mentorId'=>'mentor_id','sessionTypeId'=>'session_type_id'];
                    foreach ($map as $k=>$col) if (array_key_exists($k, $data)) { $sets[] = "$col = ?"; $vals[] = $k === 'isActive' ? (!empty($data[$k]) ? 1 : 0) : (($data[$k] === '') ? null : $data[$k]); }
                    if ($sets) { $sets[] = 'updated_at = CURRENT_TIMESTAMP'; $vals[] = $segments[2]; db()->prepare('UPDATE coupons SET ' . implode(',', $sets) . ' WHERE id = ?')->execute($vals); }
                    $stmt = db()->prepare('SELECT * FROM coupons WHERE id = ?'); $stmt->execute([$segments[2]]);
                    $row = $stmt->fetch(); if (!$row) bad_request('Coupon not found', 404);
                    json_response(['coupon' => coupon_out($row)]);
                }
                if ($method === 'DELETE' && !empty($segments[2])) {
                    db()->prepare('UPDATE coupons SET is_active = 0, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$segments[2]]);
                    json_response(['ok' => true]);
                }
            }


            if (($segments[0] ?? '') === 'admin' && ($segments[1] ?? '') === 'bookings' && $method === 'GET') {
                require_admin();
                $stmt = db()->query('SELECT s.*, u.name user_name, u.email user_email, m.name_ar mentor_name_ar, m.name_en mentor_name_en FROM sessions s LEFT JOIN users u ON u.id = s.user_id LEFT JOIN mentors m ON m.id = s.mentor_id ORDER BY s.created_at DESC LIMIT 500');
                $rows = array_map(function($row) {
                    $out = session_out($row);
                    $out['userName'] = $row['user_name'] ?? '';
                    $out['userEmail'] = $row['user_email'] ?? '';
                    $out['mentorName'] = $row['mentor_name_ar'] ?: ($row['mentor_name_en'] ?? '');
                    return $out;
                }, $stmt->fetchAll());
                json_response(['bookings' => $rows]);
            }

            if (($segments[0] ?? '') === 'admin' && ($segments[1] ?? '') === 'payments' && $method === 'GET') {
                require_admin();
                $stmt = db()->query('SELECT * FROM payments ORDER BY created_at DESC LIMIT 500');
                json_response(['payments' => array_map('payment_out', $stmt->fetchAll())]);
            }


            if (($segments[0] ?? '') === 'admin' && ($segments[1] ?? '') === 'mentor-payment-accounts') {
                require_admin();
                ensure_user_profile_columns();
                $stmt = db()->query("SELECT id,name,email,role,linkedin_url,paypal_email,status,email_verified_at,created_at FROM users WHERE role='mentor' ORDER BY created_at DESC");
                $mentors = array_map(function($u) {
                    return [
                        'id'=>$u['id'], 'name'=>$u['name'], 'email'=>$u['email'],
                        'paypalEmail'=>$u['paypal_email'] ?? '', 'linkedinUrl'=>$u['linkedin_url'] ?? '',
                        'status'=>$u['status'] ?? '', 'emailVerifiedAt'=>$u['email_verified_at'] ?? null, 'created'=>$u['created_at'] ?? null
                    ];
                }, $stmt->fetchAll());
                json_response(['mentors'=>$mentors]);
            }

            if (($segments[0] ?? '') === 'admin' && ($segments[1] ?? '') === 'mentor-settings') {
                require_admin();
                if ($method === 'GET') {
                    $stmt = db()->query('SELECT id,name_ar,name_en,specialty,commission_percent,paypal_email,status FROM mentors ORDER BY created_at DESC');
                    json_response(['mentors' => array_map(function($m){ return [
                        'id'=>$m['id'], 'nameAr'=>$m['name_ar'], 'nameEn'=>$m['name_en'], 'specialty'=>$m['specialty'],
                        'commissionPercent'=>(float)$m['commission_percent'], 'paypalEmail'=>$m['paypal_email'] ?? '', 'status'=>$m['status']
                    ]; }, $stmt->fetchAll())]);
                }
                if (($method === 'PATCH' || $method === 'PUT') && !empty($segments[2])) {
                    $data = input_json();
                    $percent = min(max((float)($data['commissionPercent'] ?? 70), 0), 100);
                    $paypalEmail = clean_email($data['paypalEmail'] ?? '');
                    if ($paypalEmail !== '' && !filter_var($paypalEmail, FILTER_VALIDATE_EMAIL)) bad_request('بريد PayPal غير صالح');
                    db()->prepare('UPDATE mentors SET commission_percent = ?, paypal_email = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$percent, $paypalEmail, $segments[2]]);
                    $stmt = db()->prepare('SELECT id,name_ar,name_en,specialty,commission_percent,paypal_email,status FROM mentors WHERE id = ?');
                    $stmt->execute([$segments[2]]);
                    $m = $stmt->fetch(); if (!$m) bad_request('Mentor not found', 404);
                    json_response(['mentor'=>['id'=>$m['id'],'nameAr'=>$m['name_ar'],'nameEn'=>$m['name_en'],'specialty'=>$m['specialty'],'commissionPercent'=>(float)$m['commission_percent'],'paypalEmail'=>$m['paypal_email'] ?? '', 'status'=>$m['status']]]);
                }
            }

            if (($segments[0] ?? '') === 'admin' && ($segments[1] ?? '') === 'mentor-earnings' && $method === 'GET') {
                require_admin();
                $stmt = db()->query("SELECT m.id mentor_id, m.name_ar, m.name_en, m.paypal_email, m.commission_percent,
                  COUNT(s.id) paid_sessions,
                  COALESCE(SUM(s.amount),0) gross_amount,
                  COALESCE(SUM(s.mentor_earning_amount),0) mentor_earning,
                  COALESCE(SUM(s.platform_fee_amount),0) platform_fee,
                  COALESCE(SUM(CASE WHEN s.payout_status='paid' THEN s.mentor_earning_amount ELSE 0 END),0) paid_amount,
                  COALESCE(SUM(CASE WHEN s.payout_status<>'paid' THEN s.mentor_earning_amount ELSE 0 END),0) unpaid_amount
                FROM mentors m
                LEFT JOIN sessions s ON s.mentor_id = m.id AND s.payment_status='paid'
                GROUP BY m.id
                ORDER BY unpaid_amount DESC, mentor_earning DESC");
                json_response(['earnings' => array_map(function($r){ return [
                    'mentorId'=>$r['mentor_id'], 'nameAr'=>$r['name_ar'], 'nameEn'=>$r['name_en'], 'paypalEmail'=>$r['paypal_email'],
                    'commissionPercent'=>(float)$r['commission_percent'], 'paidSessions'=>(int)$r['paid_sessions'],
                    'grossAmount'=>(float)$r['gross_amount'], 'mentorEarning'=>(float)$r['mentor_earning'], 'platformFee'=>(float)$r['platform_fee'],
                    'paidAmount'=>(float)$r['paid_amount'], 'unpaidAmount'=>(float)$r['unpaid_amount']
                ]; }, $stmt->fetchAll())]);
            }

            if (($segments[0] ?? '') === 'admin' && ($segments[1] ?? '') === 'mentor-payouts' && $method === 'POST') {
                $admin = require_admin();
                ensure_mentor_payouts_table();
                $data = input_json();
                $mentorId = clean_string($data['mentorId'] ?? '', 80);
                if ($mentorId === '') bad_request('mentorId مطلوب');
                $stmt = db()->prepare("SELECT id,mentor_earning_amount,currency FROM sessions WHERE mentor_id = ? AND payment_status='paid' AND payout_status <> 'paid'");
                $stmt->execute([$mentorId]);
                $sessions = $stmt->fetchAll();
                if (!$sessions) bad_request('لا توجد مستحقات غير مدفوعة لهذا المرشد', 400);
                $amount = round(array_sum(array_map(fn($s)=>(float)$s['mentor_earning_amount'], $sessions)), 2);
                $currency = $sessions[0]['currency'] ?? (cfg()['paypal_currency'] ?? 'USD');
                $ids = array_map(fn($s)=>$s['id'], $sessions);
                db()->beginTransaction();
                try {
                    db()->prepare('INSERT INTO mentor_payouts (id,mentor_id,session_ids,amount,currency,method,note,paid_by,paid_at) VALUES (?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP)')
                      ->execute([uuid(), $mentorId, json_encode($ids, JSON_UNESCAPED_UNICODE), $amount, $currency, 'manual', clean_string($data['note'] ?? '', 1000), $admin['id']]);
                    $in = implode(',', array_fill(0, count($ids), '?'));
                    db()->prepare("UPDATE sessions SET payout_status='paid', payout_paid_at=CURRENT_TIMESTAMP, payout_note=?, updated_at=CURRENT_TIMESTAMP WHERE id IN ($in)")
                      ->execute(array_merge([clean_string($data['note'] ?? 'دفع يدوي من الإدارة', 1000)], $ids));
                    db()->commit();
                } catch (Throwable $e) { db()->rollBack(); throw $e; }
                json_response(['ok'=>true, 'amount'=>$amount, 'currency'=>$currency, 'sessions'=>$ids]);
            }

            bad_request('Endpoint not found: ' . $path, 404);
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (Throwable $e) {
            if (!empty($config['debug'])) {
                json_response(['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()], 500);
            }
            json_response(['error' => 'Server error'], 500);
        }
    }
}
