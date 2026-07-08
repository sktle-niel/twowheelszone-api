<?php
// Admin dashboard API (owner only — every request needs a valid bearer token).
//
//   GET  /admin.php?kind=franchise|contact&status=all|new|...&page=1
//                  [&month=YYYY-MM][&day=N]
//        -> { ok, items, page, pages, total, counts, dates, work_hours }
//        dates lists only the exact dates that have data (with counts), so
//        the dashboard's date filter never offers an empty result.
//
//   POST /admin.php  { action: 'set_status', kind, id, status }
//   POST /admin.php  { action: 'schedule',   kind, id, date, time, tz }
//        date/time are the CLIENT's local date & time; tz is their IANA zone
//        (e.g. Asia/Manila, Asia/Dubai). The server converts to UTC, checks
//        the moment lands inside PH work hours, saves, and emails the client.
//   POST /admin.php  { action: 'unschedule', kind, id }

$config = require __DIR__ . '/../app/bootstrap.php';
cors($config['allowed_origins']);
security_headers();

const TWZ_STATUSES  = ['new', 'contacted', 'scheduled', 'completed', 'closed'];
const TWZ_KINDS     = ['franchise' => 'franchise_applications', 'contact' => 'contact_messages'];
const TWZ_PAGE_SIZE = 10;
const TWZ_DURATIONS = [30, 60, 90, 120]; // minutes

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    $pdo = db();
    twz_require_admin($pdo);

    // Per-IP rate limits (even with a valid token): a scripted or runaway
    // client can't hammer the database. Reads get more headroom than writes.
    $ipKey = hash('sha256', client_ip() . '|admin|' . $config['ip_salt']);
    $isRead = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';
    if (!twz_rate_limit($pdo, $isRead ? 'admin-get' : 'admin-post', $ipKey, $isRead ? 240 : 60, 60)) {
        json_out(['error' => 'Too many requests. Please slow down.'], 429);
    }

    // ---------------------------------------------------------------- GET —
    // Fair time slots for a client-local date + duration: hourly starts that
    // fit BOTH the client's calling window (no late nights on their side) AND
    // PH work hours for the full length of the meeting, with slots that would
    // overlap an existing booking flagged so they can be disabled.
    //   GET /admin.php?view=slots&date=YYYY-MM-DD&tz=Asia/Dubai&duration=60[&kind&id]
    if ($method === 'GET' && ($_GET['view'] ?? '') === 'slots') {
        $tz       = (string) ($_GET['tz'] ?? TWZ_PH_TZ);
        $date     = (string) ($_GET['date'] ?? '');
        $duration = (int) ($_GET['duration'] ?? 60);
        $exKind   = (string) ($_GET['kind'] ?? ''); // reschedule: this inquiry's own
        $exId     = (int) ($_GET['id'] ?? 0);       // booking does not block itself
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
            || !in_array($tz, DateTimeZone::listIdentifiers(), true)
            || !in_array($duration, TWZ_DURATIONS, true)
        ) {
            json_out(['error' => 'Invalid date, timezone, or duration.'], 422);
        }

        // Every booking near that day (both tables) for conflict flagging,
        // each with its OWN stored duration (bookings aren't all the same length).
        $utcZone   = new DateTimeZone('UTC');
        $dayStart  = twz_parse_client_datetime($date, '00:00', $tz);
        $rangeFrom = $dayStart->setTimezone($utcZone)->modify('-2 hour')->format('Y-m-d H:i:s');
        $rangeTo   = $dayStart->modify('+1 day')->setTimezone($utcZone)->modify('+2 hour')->format('Y-m-d H:i:s');
        $busy = [];
        foreach (TWZ_KINDS as $k => $table) {
            $stmt = $pdo->prepare(
                "SELECT id, appointment_utc, duration_minutes FROM $table
                 WHERE status = 'scheduled' AND appointment_utc BETWEEN ? AND ?"
            );
            $stmt->execute([$rangeFrom, $rangeTo]);
            foreach ($stmt->fetchAll() as $r) {
                if ($k === $exKind && (int) $r['id'] === $exId) {
                    continue;
                }
                $bStart = (new DateTimeImmutable($r['appointment_utc'], $utcZone))->getTimestamp();
                $busy[] = ['start' => $bStart, 'end' => $bStart + (int) $r['duration_minutes'] * 60];
            }
        }

        $slots = [];
        for ($h = $config['client_call_start_hour']; $h < $config['client_call_end_hour']; $h++) {
            $dt = twz_parse_client_datetime($date, sprintf('%02d:00', $h), $tz);
            if ($dt === null) {
                continue; // hour skipped by a DST jump
            }
            if (!twz_call_fits(twz_local_minutes($dt, $tz), $config['client_call_start_hour'], $config['client_call_end_hour'], $duration)) {
                continue; // meeting would run past the client's own window
            }
            if (!twz_call_fits(twz_local_minutes($dt, TWZ_PH_TZ), $config['work_start_hour'], $config['work_end_hour'], $duration)) {
                continue; // meeting would run past PH work hours
            }
            $start   = $dt->getTimestamp();
            $end     = $start + $duration * 60;
            $taken   = false;
            foreach ($busy as $b) {
                if ($start < $b['end'] && $b['start'] < $end) { // interval overlap
                    $taken = true;
                    break;
                }
            }
            $dtEnd = $dt->modify("+{$duration} minutes");
            $slots[] = [
                'time'         => $dt->format('H:i'),
                'client_label' => $dt->format('g:i A') . ' - ' . $dtEnd->format('g:i A'),
                'ph_label'     => twz_to_ph($dt)->format('D · g:i A') . ' - ' . twz_to_ph($dtEnd)->format('g:i A'),
                'taken'        => $taken,
                'past'         => $start <= time() + 900, // 15-min lead time
            ];
        }

        json_out([
            'ok'    => true,
            'slots' => $slots,
            'client_window' => [$config['client_call_start_hour'], $config['client_call_end_hour']],
        ]);
    }

    if ($method === 'GET') {
        $kind = (string) ($_GET['kind'] ?? 'franchise');
        if (!isset(TWZ_KINDS[$kind])) {
            json_out(['error' => 'Unknown kind.'], 422);
        }
        $table  = TWZ_KINDS[$kind];
        $status = (string) ($_GET['status'] ?? 'all');
        $page   = max(1, (int) ($_GET['page'] ?? 1));
        $year   = (string) ($_GET['year'] ?? '');  // YYYY
        $month  = (string) ($_GET['month'] ?? ''); // YYYY-MM (wins over year)
        $day    = (string) ($_GET['day'] ?? '');   // 1-31 (only with month)

        // Date filter (shared by the list AND the status counts).
        $dateConds  = [];
        $dateParams = [];
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            if (preg_match('/^([1-9]|[12]\d|3[01])$/', $day)) {
                $dateConds[]  = 'DATE(created_at) = ?';
                $dateParams[] = $month . '-' . str_pad($day, 2, '0', STR_PAD_LEFT);
            } else {
                $dateConds[]  = "DATE_FORMAT(created_at, '%Y-%m') = ?";
                $dateParams[] = $month;
            }
        } elseif (preg_match('/^\d{4}$/', $year)) {
            $dateConds[]  = 'YEAR(created_at) = ?';
            $dateParams[] = $year;
        } else {
            $month = '';
        }

        $conds  = $dateConds;
        $params = $dateParams;
        if (in_array($status, TWZ_STATUSES, true)) {
            $conds[]  = 'status = ?';
            $params[] = $status;
        }
        $where     = $conds ? implode(' AND ', $conds) : '1';
        $dateWhere = $dateConds ? implode(' AND ', $dateConds) : '1';

        $count = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE $where");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / TWZ_PAGE_SIZE));
        $page  = min($page, $pages);

        $cols = $kind === 'franchise'
            ? 'id, reference, name, email, country, dial, mobile, amount, location,
               income, other_source, find_us, message, status, viewed,
               appointment_utc, appointment_tz, meeting_type, meeting_link,
               duration_minutes, created_at'
            : 'id, reference, name, email, country, dial, mobile, subject, message,
               status, viewed, appointment_utc, appointment_tz, meeting_type,
               meeting_link, duration_minutes, created_at';

        $offset = (TWZ_PAGE_SIZE * ($page - 1));
        $list = $pdo->prepare(
            "SELECT $cols FROM $table WHERE $where
             ORDER BY created_at DESC, id DESC
             LIMIT " . TWZ_PAGE_SIZE . " OFFSET $offset"
        );
        $list->execute($params);

        $items = [];
        foreach ($list->fetchAll() as $r) {
            $r['appointment'] = twz_appointment_view(
                $r['appointment_utc'],
                $r['appointment_tz'],
                (int) ($r['duration_minutes'] ?? 60)
            );
            unset($r['appointment_utc'], $r['appointment_tz'], $r['duration_minutes']);
            $r['country_name'] = twz_country((string) $r['country'])['name'] ?? $r['country'];
            $items[] = $r;
        }

        // Status counts for the filter chips (within the active date filter).
        $countStmt = $pdo->prepare(
            "SELECT status, COUNT(*) AS n, SUM(viewed = 0) AS unseen
             FROM $table WHERE $dateWhere GROUP BY status"
        );
        $countStmt->execute($dateParams);
        $counts = ['all' => 0];
        $unseen = 0;
        foreach (TWZ_STATUSES as $s) {
            $counts[$s] = 0;
        }
        foreach ($countStmt->fetchAll() as $row) {
            $counts[$row['status']] = (int) $row['n'];
            $counts['all'] += (int) $row['n'];
            $unseen += (int) $row['unseen'];
        }

        // Filter options: every exact date that actually contains data, with
        // its inquiry count — the dashboard groups these by month itself.
        $dates = $pdo->query(
            "SELECT DATE(created_at) AS d, COUNT(*) AS n
             FROM $table GROUP BY d ORDER BY d DESC"
        )->fetchAll();
        $dates = array_map(
            static fn(array $r): array => ['date' => $r['d'], 'count' => (int) $r['n']],
            $dates
        );

        json_out([
            'ok'         => true,
            'items'      => $items,
            'page'       => $page,
            'pages'      => $pages,
            'total'      => $total,
            'counts'     => $counts,
            'unseen'     => $unseen,
            'dates'      => $dates,
            'work_hours' => [
                'start' => $config['work_start_hour'],
                'end'   => $config['work_end_hour'],
                'tz'    => TWZ_PH_TZ,
            ],
        ]);
    }

    // --------------------------------------------------------------- POST —
    if ($method !== 'POST') {
        json_out(['error' => 'Method not allowed.'], 405);
    }
    require_allowed_origin($config['allowed_origins']);
    require_json();

    $body   = read_json_body();
    $action = field($body, 'action', 20);

    // --- Account settings (no inquiry attached) ---
    if ($action === 'update_account') {
        $admin = twz_admin_account($pdo, $config['admin']);
        if (!password_verify((string) ($body['current_password'] ?? ''), $admin['password_hash'])) {
            json_out(['error' => 'Wrong current password.'], 403);
        }

        $email    = mb_strtolower(field($body, 'email', 160), 'UTF-8');
        $password = (string) ($body['password'] ?? ''); // '' = keep the current one
        $errors = [];
        if (($msg = twz_validate_email($email)) !== null) {
            $errors['email'] = $msg;
        }
        if ($password !== '' && strlen($password) < 8) {
            $errors['password'] = 'Use at least 8 characters.';
        }
        if ($errors) {
            json_out(['errors' => $errors], 422);
        }

        twz_set_setting($pdo, 'admin_email', $email);
        if ($password !== '') {
            twz_set_setting($pdo, 'admin_password_hash', password_hash($password, PASSWORD_DEFAULT));
            // A changed password should invalidate every other signed-in device.
            twz_revoke_other_sessions($pdo);
        }
        json_out(['ok' => true, 'email' => $email, 'password_changed' => $password !== '']);
    }

    $kind = field($body, 'kind', 20);
    $id   = (int) ($body['id'] ?? 0);

    if (!isset(TWZ_KINDS[$kind])) {
        json_out(['error' => 'Unknown kind.'], 422);
    }
    $table = TWZ_KINDS[$kind];

    $stmt = $pdo->prepare("SELECT * FROM $table WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        json_out(['error' => 'Inquiry not found.'], 404);
    }

    if ($action === 'mark_viewed') {
        $pdo->prepare("UPDATE $table SET viewed = 1 WHERE id = ?")->execute([$id]);
        json_out(['ok' => true, 'viewed' => 1]);
    }

    if ($action === 'set_status') {
        $status = field($body, 'status', 20);
        if (!in_array($status, TWZ_STATUSES, true)) {
            json_out(['error' => 'Unknown status.'], 422);
        }
        if ($status === 'scheduled' && $row['appointment_utc'] === null) {
            json_out(['error' => 'Set the schedule itself to mark this as scheduled.'], 422);
        }
        $pdo->prepare("UPDATE $table SET status = ? WHERE id = ?")->execute([$status, $id]);
        json_out(['ok' => true, 'status' => $status]);
    }

    if ($action === 'unschedule') {
        $old = twz_appointment_view(
            $row['appointment_utc'],
            $row['appointment_tz'],
            (int) ($row['duration_minutes'] ?? 60)
        );
        $pdo->prepare(
            "UPDATE $table SET status = 'contacted', appointment_utc = NULL, appointment_tz = NULL,
                    meeting_type = NULL, meeting_link = NULL,
                    reminder_day_sent = 0, reminder_soon_sent = 0
             WHERE id = ?"
        )->execute([$id]);

        // Tell the client their meeting was cancelled — never leave them
        // waiting for one that isn't coming.
        if ($old !== null) {
            $firstName = explode(' ', trim((string) $row['name']))[0];
            twz_send_client_confirmation(
                $config['mail'],
                (string) $row['email'],
                (string) $row['name'],
                'Your scheduled meeting was cancelled — Two Wheels Zone [' . $row['reference'] . ']',
                'Hi ' . htmlspecialchars($firstName) . ', about your scheduled meeting',
                '<p style="color:#3f3f3a;font-size:14px;line-height:1.6;">Your meeting on '
                    . '<strong>' . htmlspecialchars($old['client_time']) . '</strong>'
                    . ($row['appointment_tz'] !== TWZ_PH_TZ
                        ? ' <span style="color:#6f6f6a;">(your time — ' . htmlspecialchars((string) $row['appointment_tz']) . ')</span>'
                        : '')
                    . ' has been <strong>cancelled</strong>. Our team will reach out to arrange a new one — '
                    . 'sorry for the inconvenience!</p>'
                    . '<p style="color:#9a9a96;font-size:12px;">Reference: '
                    . htmlspecialchars((string) $row['reference'])
                    . ' · Track it anytime: ' . htmlspecialchars($config['site_url'] . '/status') . '</p>'
            );
        }
        json_out(['ok' => true, 'status' => 'contacted', 'appointment' => null]);
    }

    if ($action === 'schedule') {
        $date = field($body, 'date', 10);  // YYYY-MM-DD (client's local date)
        $time = field($body, 'time', 5);   // HH:MM      (client's local time)
        $tz   = field($body, 'tz', 64);    // client's IANA timezone
        $duration = (int) ($body['duration'] ?? 60); // minutes: 30 | 60 | 90 | 120
        $meetingType = field($body, 'meeting_type', 10);   // online | inperson
        $meetingLink = field($body, 'meeting_link', 300);  // required when online

        if (!in_array($duration, TWZ_DURATIONS, true)) {
            json_out(['error' => 'Pick a valid meeting duration.'], 422);
        }
        if (!in_array($meetingType, ['online', 'inperson'], true)) {
            json_out(['error' => 'Pick a meeting type: online (Google Meet) or in-person.'], 422);
        }
        if ($meetingType === 'online') {
            if (!preg_match('#^https://#i', $meetingLink) || !filter_var($meetingLink, FILTER_VALIDATE_URL)) {
                json_out(['error' => 'Add the Google Meet link (starts with https://) so the client can just click it.'], 422);
            }
        } else {
            $meetingLink = null;
        }

        $dt = twz_parse_client_datetime($date, $time, $tz);
        if ($dt === null) {
            json_out(['error' => 'Invalid date, time, or timezone.'], 422);
        }
        if ($dt->getTimestamp() <= time()) {
            json_out(['error' => 'The appointment must be in the future.'], 422);
        }

        // Fair-hours guards: the meeting (for its FULL duration) must fit the
        // client's own calling window AND PH work hours (nobody gets a
        // late-night / early-morning meeting, and it can't run past closing).
        if (!twz_call_fits(twz_local_minutes($dt, $tz), $config['client_call_start_hour'], $config['client_call_end_hour'], $duration)) {
            json_out([
                'error' => 'A ' . $duration . '-minute meeting starting ' . $dt->format('g:i A')
                    . " on the client's side would run outside their calling window ("
                    . $config['client_call_start_hour'] . ':00–' . $config['client_call_end_hour']
                    . ':00 their time). Pick one of the suggested slots or a shorter duration.',
            ], 422);
        }
        if (!twz_call_fits(twz_local_minutes($dt, TWZ_PH_TZ), $config['work_start_hour'], $config['work_end_hour'], $duration)) {
            $ph = twz_format_moment(twz_to_ph($dt));
            json_out([
                'error' => "A $duration-minute meeting starting $ph in the Philippines would run "
                    . 'outside work hours (' . $config['work_start_hour'] . ':00–' . $config['work_end_hour']
                    . ':00 PH time). Pick one of the suggested slots or a shorter duration.',
            ], 422);
        }

        // Double-booking guard: no two meetings may overlap, across BOTH
        // tables (this inquiry's own booking doesn't block its reschedule).
        // Two intervals [startA, startA+durA) and [startB, startB+durB)
        // overlap exactly when startA < endB AND startB < endA.
        $utc = $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        foreach (TWZ_KINDS as $k => $t) {
            $sql = "SELECT reference FROM $t
                    WHERE status = 'scheduled' AND appointment_utc IS NOT NULL
                      AND ? < DATE_ADD(appointment_utc, INTERVAL duration_minutes MINUTE)
                      AND appointment_utc < DATE_ADD(?, INTERVAL ? MINUTE)"
                . ($k === $kind ? ' AND id <> ?' : '') . ' LIMIT 1';
            $params = [$utc, $utc, $duration];
            if ($k === $kind) {
                $params[] = $id;
            }
            $conflict = $pdo->prepare($sql);
            $conflict->execute($params);
            if ($conflict->fetch()) {
                json_out([
                    'error' => 'That time slot is already booked for another client. Pick a different slot.',
                ], 409);
            }
        }

        $isReschedule = $row['appointment_utc'] !== null;

        // Reminder bookkeeping: reset for the new time, but pre-mark any
        // threshold that is ALREADY inside its window, so a call booked for
        // later today doesn't immediately fire a "tomorrow" reminder.
        $remaining = $dt->getTimestamp() - time();
        $dayDone   = $remaining <= $config['reminder_day_hours'] * 3600 ? 1 : 0;
        $soonDone  = $remaining <= $config['reminder_soon_minutes'] * 60 ? 1 : 0;

        $pdo->prepare(
            "UPDATE $table SET status = 'scheduled', appointment_utc = ?, appointment_tz = ?,
                    meeting_type = ?, meeting_link = ?, duration_minutes = ?,
                    reminder_day_sent = ?, reminder_soon_sent = ?
             WHERE id = ?"
        )->execute([$utc, $tz, $meetingType, $meetingLink, $duration, $dayDone, $soonDone, $id]);

        $view = twz_appointment_view($utc, $tz, $duration);

        // Best-effort schedule confirmation to the client, in THEIR local time.
        // A reschedule says so explicitly, so the change is impossible to miss.
        $firstName = explode(' ', trim((string) $row['name']))[0];
        $sameTz = $view['client_time'] === $view['ph_time'] && $tz === TWZ_PH_TZ;
        $bodyHtml = '<p style="color:#3f3f3a;font-size:14px;line-height:1.6;">'
            . ($isReschedule
                ? 'Your meeting has been <strong>moved to a new time</strong>. Our team will now meet with you on<br>'
                : 'Our team will meet with you on<br>')
            . '<strong style="font-size:16px;">' . htmlspecialchars($view['client_time']) . '</strong>'
            . ($sameTz
                ? ''
                : ' <span style="color:#6f6f6a;">(your time — ' . htmlspecialchars($tz) . ')</span>'
                    . '<br><span style="color:#6f6f6a;">That is ' . htmlspecialchars($view['ph_time'])
                    . ' in the Philippines.</span>')
            . '</p>'
            . twz_meeting_html($meetingType, $meetingLink)
            . '<p style="color:#9a9a96;font-size:12px;">Reference: '
            . htmlspecialchars((string) $row['reference'])
            . ' · Track it anytime: ' . htmlspecialchars($config['site_url'] . '/status') . '</p>';

        twz_send_client_confirmation(
            $config['mail'],
            (string) $row['email'],
            (string) $row['name'],
            ($isReschedule ? 'Your meeting has been rescheduled' : 'Your meeting is scheduled')
                . ' — Two Wheels Zone [' . $row['reference'] . ']',
            $isReschedule
                ? 'Hi ' . htmlspecialchars($firstName) . ', your meeting has a new schedule.'
                : 'Salamat, ' . htmlspecialchars($firstName) . '! Your meeting is booked.',
            $bodyHtml
        );

        json_out([
            'ok'           => true,
            'status'       => 'scheduled',
            'appointment'  => $view,
            'meeting_type' => $meetingType,
            'meeting_link' => $meetingLink,
        ]);
    }

    json_out(['error' => 'Unknown action.'], 422);
} catch (Throwable $e) {
    error_log('TWZ admin error: ' . $e->getMessage());
    json_out(['error' => 'Something went wrong. Please try again.'], 500);
}
