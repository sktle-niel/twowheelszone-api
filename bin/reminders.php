<?php
// Appointment reminders — run from a cron job every 10-15 minutes
// (hPanel > Cron Jobs), not from the web:
//
//   php bin/reminders.php
//
// For every scheduled meeting it sends, to BOTH the client and the owner:
//   1. a "your meeting is tomorrow" reminder  (REMINDER_DAY_HOURS before, default 24h)
//   2. a "starting soon" reminder             (REMINDER_SOON_MINUTES before, default 90m)
//
// The reminder_*_sent flags stop duplicates; scheduling/rescheduling resets
// them (see admin.php), so a moved meeting gets fresh reminders for its new time.

require __DIR__ . '/../app/env.php';
load_env(dirname(__DIR__) . '/.env');
require __DIR__ . '/../app/db.php';
require __DIR__ . '/../app/settings.php';
require __DIR__ . '/../app/schedule.php';
require __DIR__ . '/../app/mailer.php';

$config = require __DIR__ . '/../app/config.php';

const TWZ_REMINDER_KINDS = [
    'franchise' => ['table' => 'franchise_applications', 'label' => 'Franchise application'],
    'contact'   => ['table' => 'contact_messages',       'label' => 'Contact inquiry'],
];

$dayHours   = max(1, $config['reminder_day_hours']);
$soonMins   = max(5, $config['reminder_soon_minutes']);
$statusUrl  = $config['site_url'] . '/status';
$sent       = 0;

/** Compact human window: "in about 1 hour 30 minutes" / "tomorrow". */
function twz_soon_phrase(int $minutes): string
{
    $h = intdiv($minutes, 60);
    $m = $minutes % 60;
    $parts = [];
    if ($h > 0) {
        $parts[] = $h . ' hour' . ($h > 1 ? 's' : '');
    }
    if ($m > 0) {
        $parts[] = $m . ' minute' . ($m > 1 ? 's' : '');
    }
    return implode(' ', $parts);
}

function twz_send_reminder(
    array $config,
    string $kindLabel,
    array $row,
    string $when,       // "tomorrow" | "in about 1 hour 30 minutes"
    string $statusUrl
): bool {
    $view = twz_appointment_view(
        $row['appointment_utc'],
        $row['appointment_tz'],
        (int) ($row['duration_minutes'] ?? 60)
    );
    if ($view === null) {
        return false;
    }
    $firstName = explode(' ', trim((string) $row['name']))[0];
    $abroad    = $row['appointment_tz'] !== TWZ_PH_TZ;

    // --- Client reminder (their own local time first) ---
    $clientOk = twz_send_client_confirmation(
        $config['mail'],
        (string) $row['email'],
        (string) $row['name'],
        "Reminder: your meeting is $when — Two Wheels Zone [{$row['reference']}]",
        'Hi ' . htmlspecialchars($firstName) . ", your meeting is $when!",
        '<p style="color:#3f3f3a;font-size:14px;line-height:1.6;">Our team will meet with you on<br>'
            . '<strong style="font-size:16px;">' . htmlspecialchars($view['client_time']) . '</strong>'
            . ($abroad
                ? ' <span style="color:#6f6f6a;">(your time — ' . htmlspecialchars((string) $row['appointment_tz']) . ')</span>'
                : '')
            . '<br>Please keep your phone close. If the time no longer works, just reply to this email.</p>'
            . twz_meeting_html($row['meeting_type'] ?? null, $row['meeting_link'] ?? null)
            . '<p style="color:#9a9a96;font-size:12px;">Reference: ' . htmlspecialchars((string) $row['reference'])
            . ' · Track it anytime: ' . htmlspecialchars($statusUrl) . '</p>'
    );

    // --- Owner reminder (PH time first) ---
    $ownerOk = twz_send_owner_email(
        $config['mail'],
        "Reminder: meeting $when — {$row['name']} [{$row['reference']}]",
        "Upcoming meeting $when",
        [
            'Type'      => $kindLabel,
            'Reference' => $row['reference'],
            'When (PH)' => $view['ph_time'],
            'Meeting'   => twz_meeting_label($row['meeting_type'] ?? null),
            'Client'    => $row['name'],
            'Mobile'    => $row['dial'] . ' ' . $row['mobile'],
            'Email'     => $row['email'],
        ] + ($abroad ? ['Client time' => $view['client_time'] . ' (' . $row['appointment_tz'] . ')'] : [])
          + (($row['meeting_type'] ?? null) === 'online' && !empty($row['meeting_link'])
              ? ['Meet link' => $row['meeting_link']] : []),
        (string) $row['email'],
        (string) $row['name']
    );

    return $clientOk || $ownerOk;
}

try {
    $pdo = db();

    // Owner reminders follow the Account page's configured email.
    $config['mail'] = twz_mail_config($pdo, $config);

    foreach (TWZ_REMINDER_KINDS as $kind => $meta) {
        $table = $meta['table'];

        // NOTE: appointment_utc is stored in UTC — compare against
        // UTC_TIMESTAMP(), never NOW() (the server may run in another zone).
        $due = $pdo->query(
            "SELECT id, reference, name, email, dial, mobile,
                    appointment_utc, appointment_tz, meeting_type, meeting_link,
                    duration_minutes, reminder_day_sent, reminder_soon_sent,
                    (appointment_utc <= UTC_TIMESTAMP() + INTERVAL $soonMins MINUTE) AS soon_due
             FROM $table
             WHERE status = 'scheduled'
               AND appointment_utc IS NOT NULL
               AND appointment_utc > UTC_TIMESTAMP()
               AND (
                    (reminder_day_sent = 0
                     AND appointment_utc <= UTC_TIMESTAMP() + INTERVAL $dayHours HOUR)
                 OR (reminder_soon_sent = 0
                     AND appointment_utc <= UTC_TIMESTAMP() + INTERVAL $soonMins MINUTE)
               )"
        )->fetchAll();

        foreach ($due as $row) {
            // The tighter window wins: if the meeting is already inside the
            // "soon" window, send that one and consider "day" covered too.
            if (!$row['reminder_soon_sent'] && $row['soon_due']) {
                if (twz_send_reminder($config, $meta['label'], $row, 'in about ' . twz_soon_phrase($soonMins), $statusUrl)) {
                    $pdo->prepare(
                        "UPDATE $table SET reminder_soon_sent = 1, reminder_day_sent = 1 WHERE id = ?"
                    )->execute([$row['id']]);
                    $sent++;
                    echo "$kind #{$row['id']} {$row['reference']}: soon-reminder sent\n";
                }
            } elseif (!$row['reminder_day_sent']) {
                if (twz_send_reminder($config, $meta['label'], $row, 'tomorrow', $statusUrl)) {
                    $pdo->prepare("UPDATE $table SET reminder_day_sent = 1 WHERE id = ?")
                        ->execute([$row['id']]);
                    $sent++;
                    echo "$kind #{$row['id']} {$row['reference']}: day-reminder sent\n";
                }
            }
        }
    }

    echo "done: $sent reminder(s) sent\n";
} catch (Throwable $e) {
    error_log('TWZ reminders error: ' . $e->getMessage());
    echo 'error: ' . $e->getMessage() . "\n";
    exit(1);
}
