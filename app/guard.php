<?php
// Anti-spam guards shared by both form endpoints.
//
// Both guards are single SELECTs against the lead table itself (ip_hash and
// email are indexed), so a blocked request never writes to the database —
// a flood of spam costs one cheap indexed read per request and nothing more.

declare(strict_types=1);

// Visitor IPs are stored only as a salted hash (privacy + still rate-limitable).
function twz_ip_hash(string $salt): string
{
    return hash('sha256', client_ip() . '|' . $salt);
}

/**
 * Per-IP rate limit against $table. Exits with 429 when over.
 *  - $minGapSeconds: minimum pause between two submissions from one IP
 *  - $maxPerHour / $maxPerDay: rolling caps (0 = no cap)
 */
function twz_enforce_ip_limit(
    PDO $pdo,
    string $table,
    string $ipHash,
    int $minGapSeconds,
    int $maxPerHour,
    int $maxPerDay
): void {
    $minGapSeconds = max(0, $minGapSeconds);
    $stmt = $pdo->prepare(
        "SELECT
            COALESCE(SUM(created_at > (NOW() - INTERVAL $minGapSeconds SECOND)), 0) AS recent,
            COALESCE(SUM(created_at > (NOW() - INTERVAL 1 HOUR)), 0) AS hourly,
            COALESCE(SUM(created_at > (NOW() - INTERVAL 1 DAY)), 0)  AS daily
         FROM $table WHERE ip_hash = ?"
    );
    $stmt->execute([$ipHash]);
    $counts = $stmt->fetch();

    if ($minGapSeconds > 0 && (int) $counts['recent'] > 0) {
        json_out(['error' => 'Please wait a moment before sending another message.'], 429);
    }
    if ($maxPerHour > 0 && (int) $counts['hourly'] >= $maxPerHour) {
        json_out(['error' => 'You have sent several messages already. Please try again later.'], 429);
    }
    if ($maxPerDay > 0 && (int) $counts['daily'] >= $maxPerDay) {
        json_out(['error' => 'Daily limit reached. Please try again tomorrow.'], 429);
    }
}

/**
 * "Used email" guard: an email that already has a row in $table cannot submit
 * again until $cooldownHours passes. 0 = blocked for good. Exits with 409.
 * Emails are stored lowercased, so compare lowercased too.
 */
function twz_enforce_fresh_email(
    PDO $pdo,
    string $table,
    string $email,
    int $cooldownHours,
    string $message
): void {
    $sql = "SELECT 1 FROM $table WHERE email = ?";
    if ($cooldownHours > 0) {
        $sql .= " AND created_at > (NOW() - INTERVAL " . $cooldownHours . " HOUR)";
    }
    $stmt = $pdo->prepare($sql . ' LIMIT 1');
    $stmt->execute([mb_strtolower(trim($email), 'UTF-8')]);
    if ($stmt->fetch()) {
        json_out(['error' => $message], 409);
    }
}
