<?php
// Admin (owner) login.
//   POST /login.php  { email, password }  ->  { ok: true, token }
//
// Guards: per-IP brute-force throttle (login_attempts) + a stricter,
// IP-independent cap on the admin account itself (rate_hits), and a
// timing-normalized verify so responses can't reveal whether an email matches.

$config = require __DIR__ . '/../app/bootstrap.php';
cors($config['allowed_origins']);
security_headers();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_out(['error' => 'Method not allowed. Use POST.'], 405);
}
require_allowed_origin($config['allowed_origins']);
require_json();

try {
    $pdo  = db();
    $body = read_json_body();
    $email    = field($body, 'email', 160);
    $password = (string) ($body['password'] ?? '');

    $ipHash = twz_ip_hash($config['ip_salt']);
    twz_login_guard($pdo, $ipHash); // per-IP brute-force throttle

    $admin        = twz_admin_account($pdo, $config['admin']); // DB first, .env fallback
    $isAdminEmail = $admin['password_hash'] !== ''
        && strtolower($admin['email']) === strtolower($email);

    // IP-independent throttle on the admin account itself, checked before
    // spending a bcrypt cycle on it.
    $acctKey = hash('sha256', 'login|' . strtolower($email) . '|' . $config['ip_salt']);
    if ($isAdminEmail
        && twz_rate_recent($pdo, 'login-fail-admin', $acctKey, TWZ_ADMIN_LOGIN_WINDOW_SEC) >= TWZ_ADMIN_LOGIN_MAX_FAILS
    ) {
        json_out(['error' => 'Too many login attempts. Please try again later.'], 429);
    }

    // Always run exactly one password_verify() call — against the real hash
    // when the email matches, or a dummy one when it doesn't — so response
    // timing never reveals whether an email is the admin's.
    $verified = $isAdminEmail
        ? password_verify($password, $admin['password_hash'])
        : (password_verify($password, twz_dummy_hash()) && false);

    if ($isAdminEmail && $verified) {
        twz_login_record($pdo, $ipHash, true);
        twz_rate_clear($pdo, 'login-fail-admin', $acctKey);
        json_out(['ok' => true, 'token' => twz_issue_token($pdo)]);
    }

    twz_login_record($pdo, $ipHash, false);
    if ($isAdminEmail) {
        twz_rate_add($pdo, 'login-fail-admin', $acctKey);
    }
    usleep(300000); // flat 300ms tax per failed attempt slows scripted guessing
    json_out(['error' => 'Wrong email or password.'], 401);
} catch (Throwable $e) {
    error_log('TWZ login error: ' . $e->getMessage());
    json_out(['error' => 'Something went wrong. Please try again.'], 500);
}
