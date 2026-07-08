<?php
// Configuration, sourced from environment variables (see .env / .env.example).
// Defaults match a local Laragon / XAMPP install (user "root", empty password).

$origins = getenv('ALLOWED_ORIGINS')
    ?: 'http://localhost:5173,http://localhost:5174,http://localhost:5175,http://localhost:4173';

$mailEnabled = getenv('MAIL_ENABLED');

return [
    // Set APP_ENV=development in your local .env to silence the "wildcard
    // CORS in production" warning in bootstrap.php. Defaults to production so
    // a missing APP_ENV never hides the warning on a real deployment.
    'app_env' => getenv('APP_ENV') ?: 'production',

    // --- Database ---
    'host'    => getenv('DB_HOST') ?: 'localhost',
    'port'    => getenv('DB_PORT') ?: '3306',
    'db'      => getenv('DB_NAME') ?: 'twowheelszone',
    'user'    => getenv('DB_USER') ?: 'root',
    'pass'    => getenv('DB_PASS') !== false ? getenv('DB_PASS') : '',
    'charset' => 'utf8mb4',

    // Secret used to hash visitor IPs for rate limiting (set IP_SALT in .env).
    'ip_salt' => getenv('IP_SALT') ?: 'twz-local-dev-salt-change-me',

    // Browser origins (the frontend site) allowed to call this API.
    // Comma-separated in ALLOWED_ORIGINS. Use "*" to allow any origin (dev only).
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', $origins)))),

    // --- Anti-spam / abuse limits ---
    // "Used email" guard: once an email has inquired, it cannot inquire again
    // through the same form until the window passes. 0 = blocked forever
    // (until you delete the row / cleanup.php releases it).
    'contact_email_cooldown_hours'   => (int) (getenv('CONTACT_EMAIL_COOLDOWN_HOURS') !== false ? getenv('CONTACT_EMAIL_COOLDOWN_HOURS') : 24),
    'franchise_email_cooldown_hours' => (int) (getenv('FRANCHISE_EMAIL_COOLDOWN_HOURS') !== false ? getenv('FRANCHISE_EMAIL_COOLDOWN_HOURS') : 0),

    // --- Admin (owner) login for the dashboard ---
    // Generate the hash with:  php -r "echo password_hash('yourpassword', PASSWORD_DEFAULT);"
    'admin' => [
        'email'         => getenv('ADMIN_EMAIL') ?: 'niel.ladica07@gmail.com',
        'password_hash' => getenv('ADMIN_PASSWORD_HASH') ?: '',
    ],

    // --- PH work hours (appointments must land inside this window, PH time) ---
    'work_start_hour' => (int) (getenv('WORK_START_HOUR') ?: 7),   // 7 AM
    'work_end_hour'   => (int) (getenv('WORK_END_HOUR') ?: 21),   // 9 PM

    // --- Client-side calling window (the CLIENT's local clock) ---
    // Calls must start no earlier than start and be done by end, so nobody
    // gets rung at late night / early morning wherever they live.
    'client_call_start_hour' => (int) (getenv('CLIENT_CALL_START_HOUR') ?: 6),  // 6 AM
    'client_call_end_hour'   => (int) (getenv('CLIENT_CALL_END_HOUR') ?: 20),   // 8 PM

    // --- Appointment reminders (bin/reminders.php cron) ---
    // "Tomorrow" reminder this many hours before the call, and a "starting
    // soon" reminder this many minutes before. Both go to client AND owner.
    'reminder_day_hours'   => (int) (getenv('REMINDER_DAY_HOURS') ?: 24),
    'reminder_soon_minutes' => (int) (getenv('REMINDER_SOON_MINUTES') ?: 90),

    // Public site URL — used for the "check your status" link in emails.
    'site_url' => rtrim(getenv('SITE_URL') ?: 'http://localhost:5174', '/'),

    // --- Email (PHPMailer over SMTP) ---
    // The submission is always saved to MySQL first; the email is best-effort.
    // For Gmail use an App Password (smtp.gmail.com:465, ssl). For Hostinger use
    // a mailbox you created in hPanel (smtp.hostinger.com:465, ssl).
    'mail' => [
        'enabled'   => $mailEnabled !== false ? filter_var($mailEnabled, FILTER_VALIDATE_BOOLEAN) : true,
        'host'      => getenv('SMTP_HOST') ?: 'smtp.gmail.com',
        'port'      => (int) (getenv('SMTP_PORT') ?: 465),
        'secure'    => getenv('SMTP_SECURE') ?: 'ssl', // 'ssl' (465) or 'tls' (587)
        'user'      => getenv('SMTP_USER') ?: '',
        'pass'      => getenv('SMTP_PASS') ?: '',
        'from'      => getenv('MAIL_FROM') ?: (getenv('SMTP_USER') ?: 'no-reply@twowheelszone.com'),
        'from_name' => getenv('MAIL_FROM_NAME') ?: 'Two Wheels Zone Website',
        'to'        => getenv('MAIL_TO') ?: 'niel.ladica07@gmail.com',
    ],
];
