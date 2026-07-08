<?php
// Editable key/value settings stored in the app_settings table.

function twz_get_setting(PDO $pdo, string $name, string $default = ''): string
{
    try {
        $stmt = $pdo->prepare("SELECT value FROM app_settings WHERE name = ? LIMIT 1");
        $stmt->execute([$name]);
        $v = $stmt->fetchColumn();
        return $v !== false ? (string) $v : $default;
    } catch (Throwable $e) {
        // Table not present yet (pre-migration) — fall back to the default.
        return $default;
    }
}

function twz_set_setting(PDO $pdo, string $name, string $value): void
{
    $pdo->prepare(
        "INSERT INTO app_settings (name, value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE value = VALUES(value)"
    )->execute([$name, $value]);
}

// Effective admin account: DB-stored values (Account page) fall back to .env.
function twz_admin_account(PDO $pdo, array $cfg): array
{
    return [
        'email'         => twz_get_setting($pdo, 'admin_email', $cfg['email'] ?? ''),
        'password_hash' => twz_get_setting($pdo, 'admin_password_hash', $cfg['password_hash'] ?? ''),
    ];
}

// Mail config with the owner-notification destination following the admin's
// configured email — change it on the Account page and every inquiry
// notification + reminder goes to the new inbox.
function twz_mail_config(PDO $pdo, array $config): array
{
    $mail = $config['mail'];
    $to = twz_get_setting($pdo, 'admin_email', '');
    if ($to !== '') {
        $mail['to'] = $to;
    }
    return $mail;
}
