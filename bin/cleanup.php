<?php
// Scheduled housekeeping — run from a cron job (hPanel > Cron Jobs, daily),
// not from the web:
//
//   php bin/cleanup.php
//
// The leads themselves are kept (they're the whole point of the API); this
// only strips the privacy-sensitive columns once they're no longer needed
// for rate limiting (the longest window is 24 hours, we keep 7 days of
// slack for abuse investigations).

require __DIR__ . '/../app/env.php';
load_env(dirname(__DIR__) . '/.env');
require __DIR__ . '/../app/db.php';

$pdo = db();

foreach (['contact_messages', 'franchise_applications'] as $table) {
    $n = $pdo->exec(
        "UPDATE $table SET ip_hash = NULL, user_agent = NULL
         WHERE ip_hash IS NOT NULL AND created_at < (NOW() - INTERVAL 7 DAY)"
    );
    echo "$table: anonymized $n row(s)\n";
}
