<?php

return [
    'app_secret' => env('GREENARMOR_APP_SECRET', env('APP_KEY', 'change-this-secret')),
    'allowed_origin' => env('GREENARMOR_ALLOWED_ORIGIN', env('APP_URL', '*')),
    'debug' => (bool) env('APP_DEBUG', false),

    'paypal_mode' => env('PAYPAL_MODE', 'sandbox'),
    'paypal_client_id' => env('PAYPAL_CLIENT_ID', ''),
    'paypal_client_secret' => env('PAYPAL_CLIENT_SECRET', ''),
    'paypal_currency' => env('PAYPAL_CURRENCY', 'USD'),

    'google_client_id' => env('GOOGLE_CLIENT_ID', ''),
    'app_url' => env('APP_URL', 'https://mentor.greenarmor.academy'),

    'mail_from' => env('MAIL_FROM_ADDRESS', 'no-reply@greenarmor.academy'),
    'mail_from_name' => env('MAIL_FROM_NAME', 'Green Armor Mentor'),
    'send_password_reset_email' => env('SEND_PASSWORD_RESET_EMAIL', 'auto'),
    'send_verification_email' => env('SEND_VERIFICATION_EMAIL', 'auto'),
    'email_verification_minutes' => (int) env('EMAIL_VERIFICATION_MINUTES', 30),

    'smtp_enabled' => (bool) env('SMTP_ENABLED', false),
    'smtp_host' => env('SMTP_HOST', ''),
    'smtp_port' => (int) env('SMTP_PORT', 587),
    'smtp_user' => env('SMTP_USER', ''),
    'smtp_pass' => env('SMTP_PASS', ''),
    'smtp_secure' => env('SMTP_SECURE', 'tls'),

    'turnstile_enabled' => (bool) env('TURNSTILE_ENABLED', false),
    'turnstile_site_key' => env('TURNSTILE_SITE_KEY', ''),
    'turnstile_secret_key' => env('TURNSTILE_SECRET_KEY', ''),

    // Keep false for the current bundled React build because the booking modal shows fixed time slots.
    // Set true only after the frontend is updated to render mentor-specific availability from /api/mentors/{id}/availability.
    'strict_availability' => env('GREENARMOR_STRICT_AVAILABILITY', false),
];
