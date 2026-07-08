<?php
// Session endpoint for the admin dashboard.
//   GET    /session.php  ->  { ok: true, email }   (also slides the expiry)
//   DELETE /session.php  ->  { ok: true }          (logout — revokes the token)

$config = require __DIR__ . '/../app/bootstrap.php';
cors($config['allowed_origins']);
security_headers();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    $pdo = db();

    // Light per-IP throttle — a bot probing for tokens hits this fast.
    $ipKey = hash('sha256', client_ip() . '|session|' . $config['ip_salt']);
    if (!twz_rate_limit($pdo, 'session', $ipKey, 120, 60)) {
        json_out(['error' => 'Too many requests. Please slow down.'], 429);
    }

    if ($method === 'DELETE') {
        require_allowed_origin($config['allowed_origins']);
        twz_logout($pdo);
        json_out(['ok' => true]);
    }

    if ($method !== 'GET') {
        json_out(['error' => 'Method not allowed.'], 405);
    }

    if (!twz_current_session($pdo)) {
        json_out(['error' => 'Not authenticated.'], 401);
    }
    json_out(['ok' => true, 'email' => twz_admin_account($pdo, $config['admin'])['email']]);
} catch (Throwable $e) {
    error_log('TWZ session error: ' . $e->getMessage());
    json_out(['error' => 'Something went wrong.'], 500);
}
