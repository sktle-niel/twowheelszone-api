<?php
// Contact-us messages
//   POST /contact.php -> save the "Send Us a Message" form (JSON body) to
//                        MySQL, then email the owner (best-effort).
//
// Anti-spam: hidden honeypot field ("hp"), per-IP rate limits, and a
// used-email guard (an email that already messaged us must wait out the
// cooldown before it can message again). Visitor IPs are stored only as a
// salted hash. Blocked requests never write to the database.

$config = require __DIR__ . '/../app/bootstrap.php';
cors($config['allowed_origins']);
security_headers();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_out(['error' => 'Method not allowed. Use POST.'], 405);
}

// CSRF hardening: only our own site (allowed Origin) sending JSON may post.
require_allowed_origin($config['allowed_origins']);
require_json();

// --- Per-IP limits ---
const RL_MIN_SECONDS = 30; // minimum gap between messages from one IP
const RL_MAX_HOURLY  = 5;
const RL_MAX_DAILY   = 15;

try {
    $body = read_json_body();

    // Honeypot: a hidden field real users never fill. If present, treat as spam
    // but answer 200 so bots don't learn anything.
    if (trim((string) ($body['hp'] ?? '')) !== '') {
        json_out(['ok' => true, 'reference' => twz_make_reference()], 200);
    }

    $name    = field($body, 'name', 120);
    $country = strtoupper(field($body, 'country', 2));
    $mobile  = field($body, 'mobile', 14);
    $email   = mb_strtolower(field($body, 'email', 160), 'UTF-8');
    $subject = field($body, 'subject', 160);
    $message = mb_substr(clean_text(trim((string) ($body['message'] ?? ''))), 0, 4000);

    // --- Validation (server is the source of truth; mirrors the frontend) ---
    $errors = [];
    if (!twz_is_meaningful_text($name) || mb_strlen($name, 'UTF-8') < 2) {
        $errors['name'] = 'Please enter your real name.';
    }
    $countryInfo = twz_country($country);
    if ($countryInfo === null) {
        $errors['country'] = 'Please choose a country.';
    } elseif (($msg = twz_validate_mobile($mobile, $country)) !== null) {
        $errors['mobile'] = $msg;
    }
    if (($msg = twz_validate_email($email)) !== null) {
        $errors['email'] = $msg;
    }
    if (!twz_is_meaningful_text($subject)) {
        $errors['subject'] = 'Please enter a readable subject.';
    }
    if (!twz_is_meaningful_text($message, 5)) {
        $errors['message'] = 'Your message contains text we could not read. Please rephrase it.';
    }
    if ($errors) {
        json_out(['errors' => $errors], 422);
    }

    $pdo    = db();
    $ipHash = twz_ip_hash($config['ip_salt']);

    // Owner notifications follow the Account page's configured email.
    $config['mail'] = twz_mail_config($pdo, $config);

    twz_enforce_ip_limit($pdo, 'contact_messages', $ipHash, RL_MIN_SECONDS, RL_MAX_HOURLY, RL_MAX_DAILY);
    twz_enforce_fresh_email(
        $pdo,
        'contact_messages',
        $email,
        $config['contact_email_cooldown_hours'],
        'We already received a message from this email. Please wait for our reply before sending another.'
    );

    // --- Insert (retry on the very unlikely reference collision) ---
    $reference = twz_make_reference();
    $ua = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);

    for ($try = 0; ; $try++) {
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO contact_messages
                    (reference, name, email, country, dial, mobile, subject, message, ip_hash, user_agent)
                 VALUES (?,?,?,?,?,?,?,?,?,?)'
            );
            $stmt->execute([
                $reference, $name, $email, $country, $countryInfo['dial'],
                $mobile, $subject, $message, $ipHash, $ua,
            ]);
            break;
        } catch (PDOException $e) {
            if ($e->getCode() === '23000' && $try < 3) {
                $reference = twz_make_reference();
                continue;
            }
            throw $e;
        }
    }

    // --- Notify (best-effort; data is already saved) ---
    $emailed = twz_send_owner_email(
        $config['mail'],
        "New contact message — $subject [$reference]",
        'New message from the website',
        [
            'Reference' => $reference,
            'Name'      => $name,
            'Email'     => $email,
            'Mobile'    => $countryInfo['dial'] . ' ' . $mobile . ' (' . $countryInfo['name'] . ')',
            'Subject'   => $subject,
            'Message'   => $message,
        ],
        $email,
        $name
    );
    twz_send_client_confirmation(
        $config['mail'],
        $email,
        $name,
        'We received your message — Two Wheels Zone',
        'Salamat, ' . htmlspecialchars(explode(' ', trim($name))[0]) . '!',
        '<p style="color:#3f3f3a;font-size:14px;line-height:1.6;">We received your message about '
            . '<strong>' . htmlspecialchars($subject) . '</strong> and will get back to you within 24 hours.</p>'
            . '<p style="color:#9a9a96;font-size:12px;">Reference: ' . htmlspecialchars($reference)
            . ' · Track it anytime: ' . htmlspecialchars($config['site_url'] . '/status') . '</p>'
    );

    if ($emailed) {
        $pdo->prepare('UPDATE contact_messages SET emailed = 1 WHERE reference = ?')->execute([$reference]);
    }

    json_out(['ok' => true, 'reference' => $reference, 'emailed' => $emailed], 201);
} catch (Throwable $e) {
    error_log('TWZ contact error: ' . $e->getMessage());
    json_out(['error' => 'Could not send your message. Please try again shortly.'], 500);
}
