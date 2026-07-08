<?php
// Token-based auth for the single admin (owner). Opaque bearer tokens are
// stored only as a sha256 hash in the `sessions` table; the raw token lives
// client-side. Trimmed from the codekathax-api auth module.

// Sessions slide: every use that's been idle a while bumps the expiry back to
// this many days out. So an active login never has to re-authenticate, while a
// session left untouched for this long simply dies.
const TWZ_SESSION_DAYS = 30;

function twz_bearer_token(): string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower($k) === 'authorization') {
                $h = $v;
                break;
            }
        }
    }
    return stripos($h, 'Bearer ') === 0 ? trim(substr($h, 7)) : '';
}

// Create an admin session and return the raw token to hand to the client.
function twz_issue_token(PDO $pdo, int $days = TWZ_SESSION_DAYS): string
{
    $token = bin2hex(random_bytes(32));
    $pdo->prepare(
        "INSERT INTO sessions (token_hash, expires_at)
         VALUES (?, DATE_ADD(NOW(), INTERVAL ? DAY))"
    )->execute([hash('sha256', $token), $days]);

    // Opportunistic cleanup of expired sessions.
    $pdo->query("DELETE FROM sessions WHERE expires_at < NOW()");
    return $token;
}

// True when the request carries a valid admin bearer token (slides its expiry).
function twz_current_session(PDO $pdo): bool
{
    $token = twz_bearer_token();
    if ($token === '') {
        return false;
    }
    $hash = hash('sha256', $token);
    $stmt = $pdo->prepare(
        "SELECT 1 FROM sessions WHERE token_hash = ? AND expires_at > NOW() LIMIT 1"
    );
    $stmt->execute([$hash]);
    if (!$stmt->fetch()) {
        return false;
    }
    // Sliding expiry: top up an aging session (at most once a day, so we don't
    // write on every single request) so an active login stays signed in.
    $pdo->prepare(
        "UPDATE sessions
         SET expires_at = DATE_ADD(NOW(), INTERVAL " . TWZ_SESSION_DAYS . " DAY)
         WHERE token_hash = ?
           AND expires_at < DATE_ADD(NOW(), INTERVAL " . (TWZ_SESSION_DAYS - 1) . " DAY)"
    )->execute([$hash]);
    return true;
}

// Sends 401 and exits unless the request is an authenticated admin.
function twz_require_admin(PDO $pdo): void
{
    if (!twz_current_session($pdo)) {
        json_out(['error' => 'Please log in.'], 401);
    }
}

function twz_logout(PDO $pdo): void
{
    $token = twz_bearer_token();
    if ($token !== '') {
        $pdo->prepare("DELETE FROM sessions WHERE token_hash = ?")
            ->execute([hash('sha256', $token)]);
    }
}

// Revoke every OTHER active session, keeping only the one making the current
// request signed in. Call right after a password change so a leaked/stolen
// token can't outlive the credential rotation.
function twz_revoke_other_sessions(PDO $pdo): void
{
    $pdo->prepare("DELETE FROM sessions WHERE token_hash <> ?")
        ->execute([hash('sha256', twz_bearer_token())]);
}

// A syntactically valid bcrypt hash that no real password will ever match.
// Used to make a login attempt against the wrong email pay the same
// password_verify() cost as a real one, so response timing can't be used to
// tell whether an email is the admin's.
function twz_dummy_hash(): string
{
    static $hash = null;
    if ($hash === null) {
        $hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
    }
    return $hash;
}

// Brute-force guard: block an IP after too many recent failed logins.
const TWZ_LOGIN_MAX_FAILS = 10;   // failed attempts...
const TWZ_LOGIN_WINDOW_MIN = 15;  // ...within this many minutes -> blocked

// Extra-strict, IP-independent cap on the admin account itself (a distributed
// attacker spreading guesses across IPs still hits this one).
const TWZ_ADMIN_LOGIN_MAX_FAILS = 5;
const TWZ_ADMIN_LOGIN_WINDOW_SEC = 1800; // 30 minutes

function twz_login_guard(PDO $pdo, string $ipHash): void
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM login_attempts
         WHERE ip_hash = ? AND success = 0
           AND created_at > (NOW() - INTERVAL " . TWZ_LOGIN_WINDOW_MIN . " MINUTE)"
    );
    $stmt->execute([$ipHash]);
    if ((int) $stmt->fetchColumn() >= TWZ_LOGIN_MAX_FAILS) {
        json_out(['error' => 'Too many login attempts. Please try again in a few minutes.'], 429);
    }
}

function twz_login_record(PDO $pdo, string $ipHash, bool $success): void
{
    $pdo->prepare("INSERT INTO login_attempts (ip_hash, success) VALUES (?, ?)")
        ->execute([$ipHash, $success ? 1 : 0]);
    // Occasional cleanup of old rows.
    if (random_int(1, 25) === 1) {
        $pdo->query("DELETE FROM login_attempts WHERE created_at < (NOW() - INTERVAL 1 DAY)");
    }
}

// -------------------------------------------------------------------------
// Generic per-key sliding-window rate limiting (rate_hits table). $key is a
// salted hash (an IP hash or an account hash); $windowSec is code-supplied.
// -------------------------------------------------------------------------
function twz_rate_recent(PDO $pdo, string $bucket, string $key, int $windowSec): int
{
    $windowSec = (int) $windowSec; // inlined (trusted int) — placeholders aren't allowed in INTERVAL
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM rate_hits
         WHERE bucket = ? AND key_hash = ?
           AND created_at > (NOW() - INTERVAL $windowSec SECOND)"
    );
    $stmt->execute([$bucket, $key]);
    return (int) $stmt->fetchColumn();
}

function twz_rate_add(PDO $pdo, string $bucket, string $key): void
{
    $pdo->prepare("INSERT INTO rate_hits (bucket, key_hash) VALUES (?, ?)")
        ->execute([$bucket, $key]);
    if (random_int(1, 50) === 1) {
        $pdo->query("DELETE FROM rate_hits WHERE created_at < (NOW() - INTERVAL 1 DAY)");
    }
}

function twz_rate_clear(PDO $pdo, string $bucket, string $key): void
{
    $pdo->prepare("DELETE FROM rate_hits WHERE bucket = ? AND key_hash = ?")
        ->execute([$bucket, $key]);
}

// Check-and-record: true if allowed (records the hit), false if over the limit.
// Fails open so a public read never breaks over rate limiting.
function twz_rate_limit(PDO $pdo, string $bucket, string $key, int $max, int $windowSec): bool
{
    try {
        if (twz_rate_recent($pdo, $bucket, $key, $windowSec) >= $max) {
            return false;
        }
        twz_rate_add($pdo, $bucket, $key);
        return true;
    } catch (Throwable $e) {
        return true;
    }
}
