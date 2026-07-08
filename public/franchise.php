<?php
// Franchise applications
//   POST /franchise.php -> save a wizard application (JSON body) to MySQL,
//                          then email the owner (best-effort).
//
// Anti-spam: hidden honeypot field ("hp"), per-IP rate limits, and a
// used-email guard — by default an email can apply ONCE (cooldown 0 = for
// good), configurable via FRANCHISE_EMAIL_COOLDOWN_HOURS. Visitor IPs are
// stored only as a salted hash. Blocked requests never write to the database.

$config = require __DIR__ . '/../app/bootstrap.php';
cors($config['allowed_origins']);
security_headers();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_out(['error' => 'Method not allowed. Use POST.'], 405);
}

// CSRF hardening: only our own site (allowed Origin) sending JSON may post.
require_allowed_origin($config['allowed_origins']);
require_json();

// --- Business rules (mirror twowheelszone/src/data/franchise.ts) ---
const MIN_FRANCHISE_INVESTMENT = 1300000;
const MAX_FRANCHISE_INVESTMENT = 999999999; // frontend caps input at 9 digits
const INCOME_SOURCES = ['business-owner', 'employed-professional', 'ofw', 'other'];
const FIND_US_OPTIONS = ['internet', 'social-media', 'referral', 'advertisement', 'other'];

// --- Per-IP limits (an application is a bigger ask than a contact message) ---
const RL_MIN_SECONDS = 60;
const RL_MAX_HOURLY  = 2;
const RL_MAX_DAILY   = 3;

try {
    $body = read_json_body();

    // Honeypot: a hidden field real users never fill. If present, treat as spam
    // but answer 200 so bots don't learn anything.
    if (trim((string) ($body['hp'] ?? '')) !== '') {
        json_out(['ok' => true, 'reference' => twz_make_reference()], 200);
    }

    $amount      = (int) ($body['amount'] ?? 0);
    $name        = field($body, 'name', 120);
    $email       = mb_strtolower(field($body, 'email', 160), 'UTF-8');
    $country     = strtoupper(field($body, 'countryIso', 2));
    $mobile      = field($body, 'mobile', 14);
    $location    = field($body, 'location', 160);
    $income      = field($body, 'income', 40);
    $otherSource = field($body, 'otherSource', 160);
    $findUs      = field($body, 'findUs', 40); // optional (only the page form asks)
    $message     = mb_substr(clean_text(trim((string) ($body['message'] ?? ''))), 0, 4000);

    // --- Validation (server is the source of truth; mirrors the frontend) ---
    $errors = [];
    if ($amount < MIN_FRANCHISE_INVESTMENT || $amount > MAX_FRANCHISE_INVESTMENT) {
        $errors['amount'] = 'Applications below PHP 1,300,000 cannot proceed for now.';
    }
    if (!twz_is_valid_full_name($name)) {
        $errors['name'] = 'Please enter your real complete name, first and last.';
    }
    if (($msg = twz_validate_email($email)) !== null) {
        $errors['email'] = $msg;
    }
    $countryInfo = twz_country($country);
    if ($countryInfo === null) {
        $errors['country'] = 'Please choose a country.';
    } elseif (($msg = twz_validate_mobile($mobile, $country)) !== null) {
        $errors['mobile'] = $msg;
    }
    if (!twz_is_meaningful_text($location)) {
        $errors['location'] = 'Please enter a real city or municipality name.';
    }
    if (!in_array($income, INCOME_SOURCES, true)) {
        $errors['income'] = 'Please pick your source of income.';
    } elseif ($income === 'other' && !twz_is_meaningful_text($otherSource)) {
        $errors['otherSource'] = 'Please describe your income source in real words.';
    }
    if ($findUs !== '' && !in_array($findUs, FIND_US_OPTIONS, true)) {
        $errors['findUs'] = 'Please pick how you found us.';
    }
    if ($message !== '' && !twz_is_meaningful_text($message)) {
        $errors['message'] = 'Some of that text does not look readable. Please rephrase it or leave it blank.';
    }
    if ($errors) {
        json_out(['errors' => $errors], 422);
    }

    $pdo    = db();
    $ipHash = twz_ip_hash($config['ip_salt']);

    // Owner notifications follow the Account page's configured email.
    $config['mail'] = twz_mail_config($pdo, $config);

    twz_enforce_ip_limit($pdo, 'franchise_applications', $ipHash, RL_MIN_SECONDS, RL_MAX_HOURLY, RL_MAX_DAILY);
    twz_enforce_fresh_email(
        $pdo,
        'franchise_applications',
        $email,
        $config['franchise_email_cooldown_hours'],
        'This email already has a franchise application on file. Our team will contact you — no need to apply again.'
    );

    // --- Insert (retry on the very unlikely reference collision) ---
    $reference = twz_make_reference();
    $ua = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);

    for ($try = 0; ; $try++) {
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO franchise_applications
                    (reference, amount, name, email, country, dial, mobile,
                     location, income, other_source, find_us, message, ip_hash, user_agent)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            );
            $stmt->execute([
                $reference, $amount, $name, $email, $country, $countryInfo['dial'], $mobile,
                $location, $income, $income === 'other' ? $otherSource : null,
                $findUs !== '' ? $findUs : null,
                $message !== '' ? $message : null, $ipHash, $ua,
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
    $rows = [
        'Reference'  => $reference,
        'Investment' => 'PHP ' . number_format($amount),
        'Name'       => $name,
        'Email'      => $email,
        'Mobile'     => $countryInfo['dial'] . ' ' . $mobile . ' (' . $countryInfo['name'] . ')',
        'Location'   => $location,
        'Income'     => twz_income_label($income) . ($income === 'other' ? ' — ' . $otherSource : ''),
    ];
    if ($findUs !== '') {
        $rows['Found us via'] = ucwords(str_replace('-', ' ', $findUs));
    }
    if ($message !== '') {
        $rows['Message'] = $message;
    }
    $emailed = twz_send_owner_email(
        $config['mail'],
        "New franchise application — $name [$reference]",
        'New franchise application',
        $rows,
        $email,
        $name
    );
    twz_send_client_confirmation(
        $config['mail'],
        $email,
        $name,
        'Application received — Two Wheels Zone Franchise',
        'Salamat, ' . htmlspecialchars(explode(' ', trim($name))[0]) . '!',
        '<p style="color:#3f3f3a;font-size:14px;line-height:1.6;">We received your franchise application. '
            . 'Our franchise team will contact you within <strong>24 to 48 hours</strong>.</p>'
            . '<p style="color:#9a9a96;font-size:12px;">Reference: ' . htmlspecialchars($reference)
            . ' · Track it anytime: ' . htmlspecialchars($config['site_url'] . '/status') . '</p>'
    );

    if ($emailed) {
        $pdo->prepare('UPDATE franchise_applications SET emailed = 1 WHERE reference = ?')->execute([$reference]);
    }

    json_out(['ok' => true, 'reference' => $reference, 'emailed' => $emailed], 201);
} catch (Throwable $e) {
    error_log('TWZ franchise error: ' . $e->getMessage());
    json_out(['error' => 'Could not submit your application. Please try again shortly.'], 500);
}
