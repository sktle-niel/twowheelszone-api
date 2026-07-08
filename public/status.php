<?php
// Public inquiry tracker. A client enters the reference from their email to
// see where their inquiry stands. Status + appointment only — no personal
// details beyond the first name are exposed.
//   GET /status.php?ref=TWZ-XXXXXX
//     -> { found, kind, reference, first_name, status, submitted, appointment }

$config = require __DIR__ . '/../app/bootstrap.php';
cors($config['allowed_origins']);
security_headers();

try {
    $ref = strtoupper(trim((string) ($_GET['ref'] ?? '')));
    // References look like TWZ-7G2K9Q. Bail early on anything malformed.
    if (!preg_match('/^TWZ-[A-Z0-9]{6}$/', $ref)) {
        json_out(['found' => false]);
    }

    $pdo = db();

    // Per-IP throttle so references can't be enumerated by hammering this endpoint.
    $ipHash = hash('sha256', client_ip() . '|status|' . $config['ip_salt']);
    if (!twz_rate_limit($pdo, 'status', $ipHash, 30, 60)) { // 30 lookups / minute / IP
        json_out(['found' => false, 'error' => 'Too many requests. Please slow down.'], 429);
    }

    // The reference is unique within each table; check franchise first.
    $row  = null;
    $kind = null;
    foreach (['franchise' => 'franchise_applications', 'contact' => 'contact_messages'] as $k => $table) {
        $stmt = $pdo->prepare(
            "SELECT name, status, appointment_utc, appointment_tz,
                    meeting_type, meeting_link, duration_minutes, created_at
               FROM $table WHERE reference = ? LIMIT 1"
        );
        $stmt->execute([$ref]);
        if ($row = $stmt->fetch()) {
            $kind = $k;
            break;
        }
    }
    if (!$row) {
        json_out(['found' => false]);
    }

    $appointment = twz_appointment_view(
        $row['appointment_utc'],
        $row['appointment_tz'],
        (int) ($row['duration_minutes'] ?? 60)
    );
    if ($appointment !== null) {
        $appointment['meeting_type'] = $row['meeting_type']; // online | inperson | null
        $appointment['meeting_link'] = $row['meeting_type'] === 'online' ? $row['meeting_link'] : null;
    }

    json_out([
        'found'       => true,
        'kind'        => $kind, // 'franchise' | 'contact'
        'reference'   => $ref,
        'first_name'  => explode(' ', trim((string) $row['name']))[0],
        'status'      => $row['status'],
        'submitted'   => (new DateTimeImmutable($row['created_at']))->format('M j, Y'),
        'appointment' => $appointment,
    ]);
} catch (Throwable $e) {
    error_log('TWZ status error: ' . $e->getMessage());
    json_out(['found' => false]);
}
