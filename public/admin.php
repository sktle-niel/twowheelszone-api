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

const TWZ_STATUSES = ['new', 'contacted', 'scheduled', 'completed', 'closed'];
const TWZ_KINDS    = ['franchise' => 'franchise_applications', 'contact' => 'contact_messages'];
const TWZ_PAGE_SIZE = 10;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    $pdo = db();
    twz_require_admin($pdo);

    // ---------------------------------------------------------------- GET —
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
               appointment_utc, appointment_tz, created_at'
            : 'id, reference, name, email, country, dial, mobile, subject, message,
               status, viewed, appointment_utc, appointment_tz, created_at';

        $offset = (TWZ_PAGE_SIZE * ($page - 1));
        $list = $pdo->prepare(
            "SELECT $cols FROM $table WHERE $where
             ORDER BY created_at DESC, id DESC
             LIMIT " . TWZ_PAGE_SIZE . " OFFSET $offset"
        );
        $list->execute($params);

        $items = [];
        foreach ($list->fetchAll() as $r) {
            $r['appointment'] = twz_appointment_view($r['appointment_utc'], $r['appointment_tz']);
            unset($r['appointment_utc'], $r['appointment_tz']);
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
    $kind   = field($body, 'kind', 20);
    $id     = (int) ($body['id'] ?? 0);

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
        $old = twz_appointment_view($row['appointment_utc'], $row['appointment_tz']);
        $pdo->prepare(
            "UPDATE $table SET status = 'contacted', appointment_utc = NULL, appointment_tz = NULL
             WHERE id = ?"
        )->execute([$id]);

        // Tell the client their call was cancelled — never leave them waiting
        // for a call that isn't coming.
        if ($old !== null) {
            $firstName = explode(' ', trim((string) $row['name']))[0];
            twz_send_client_confirmation(
                $config['mail'],
                (string) $row['email'],
                (string) $row['name'],
                'Your scheduled call was cancelled — Two Wheels Zone [' . $row['reference'] . ']',
                'Hi ' . htmlspecialchars($firstName) . ', about your scheduled call',
                '<p style="color:#3f3f3a;font-size:14px;line-height:1.6;">Your call on '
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

        $dt = twz_parse_client_datetime($date, $time, $tz);
        if ($dt === null) {
            json_out(['error' => 'Invalid date, time, or timezone.'], 422);
        }
        if ($dt->getTimestamp() <= time()) {
            json_out(['error' => 'The appointment must be in the future.'], 422);
        }
        if (!twz_within_ph_work_hours($dt, $config['work_start_hour'], $config['work_end_hour'])) {
            $ph = twz_format_moment(twz_to_ph($dt));
            json_out([
                'error' => "That time is $ph in the Philippines — outside work hours "
                    . '(' . $config['work_start_hour'] . ':00–' . $config['work_end_hour'] . ':00 PH time). '
                    . 'Pick a client time that lands inside the window.',
            ], 422);
        }

        $isReschedule = $row['appointment_utc'] !== null;

        $utc = $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $pdo->prepare(
            "UPDATE $table SET status = 'scheduled', appointment_utc = ?, appointment_tz = ? WHERE id = ?"
        )->execute([$utc, $tz, $id]);

        $view = twz_appointment_view($utc, $tz);

        // Best-effort schedule confirmation to the client, in THEIR local time.
        // A reschedule says so explicitly, so the change is impossible to miss.
        $firstName = explode(' ', trim((string) $row['name']))[0];
        $sameTz = $view['client_time'] === $view['ph_time'] && $tz === TWZ_PH_TZ;
        $bodyHtml = '<p style="color:#3f3f3a;font-size:14px;line-height:1.6;">'
            . ($isReschedule
                ? 'Your call has been <strong>moved to a new time</strong>. Our team will now call you on<br>'
                : 'Our team will call you on<br>')
            . '<strong style="font-size:16px;">' . htmlspecialchars($view['client_time']) . '</strong>'
            . ($sameTz
                ? ''
                : ' <span style="color:#6f6f6a;">(your time — ' . htmlspecialchars($tz) . ')</span>'
                    . '<br><span style="color:#6f6f6a;">That is ' . htmlspecialchars($view['ph_time'])
                    . ' in the Philippines.</span>')
            . '</p><p style="color:#9a9a96;font-size:12px;">Reference: '
            . htmlspecialchars((string) $row['reference'])
            . ' · Track it anytime: ' . htmlspecialchars($config['site_url'] . '/status') . '</p>';

        twz_send_client_confirmation(
            $config['mail'],
            (string) $row['email'],
            (string) $row['name'],
            ($isReschedule ? 'Your call has been rescheduled' : 'Your call is scheduled')
                . ' — Two Wheels Zone [' . $row['reference'] . ']',
            $isReschedule
                ? 'Hi ' . htmlspecialchars($firstName) . ', your call has a new schedule.'
                : 'Salamat, ' . htmlspecialchars($firstName) . '! Your call is booked.',
            $bodyHtml
        );

        json_out(['ok' => true, 'status' => 'scheduled', 'appointment' => $view]);
    }

    json_out(['error' => 'Unknown action.'], 422);
} catch (Throwable $e) {
    error_log('TWZ admin error: ' . $e->getMessage());
    json_out(['error' => 'Something went wrong. Please try again.'], 500);
}
