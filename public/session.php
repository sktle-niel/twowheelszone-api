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
    json_out(['ok' => true, 'email' => $config['admin']['email']]);
} catch (Throwable $e) {
    error_log('TWZ session error: ' . $e->getMessage());
    json_out(['error' => 'Something went wrong.'], 500);
}
