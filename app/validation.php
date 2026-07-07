<?php
// Input validation helpers — the SERVER is the source of truth.
//
// These mirror the frontend rules in twowheelszone/src/lib/validate.ts.
// Goal: reject obvious junk (keyboard-mashing like "jahwdjaiwdop", letters in
// a phone field, numbers in a name) without rejecting real names / words.

declare(strict_types=1);

/** One token reads like a real word (vowels present, no consonant pile-ups). */
function twz_looks_like_word(string $raw): bool
{
    $letters = (string) preg_replace('/[^a-zñ]/', '', mb_strtolower($raw, 'UTF-8'));
    if ($letters === '') {
        return true; // numbers / punctuation tokens are fine
    }
    // Short all-caps tokens are treated as acronyms (CVT, ECU, TWZ).
    if (mb_strlen($raw, 'UTF-8') <= 5 && $raw === mb_strtoupper($raw, 'UTF-8') && preg_match('/[A-Z]/', $raw)) {
        return true;
    }
    if (strlen($letters) >= 3 && !preg_match('/[aeiouy]/', $letters)) {
        return false;
    }
    if (preg_match('/(.)\1{2,}/', $letters)) {
        return false;
    }
    // Digraphs legitimately chain consonants (months, watch, lengths…).
    $collapsed = str_replace(['th', 'ch', 'sh', 'ph', 'wh', 'gh', 'ck', 'ng', 'qu'], 'x', $letters);
    if (preg_match('/[bcdfghjklmnpqrstvwxz]{4,}/', $collapsed)) {
        return false;
    }
    return true;
}

/** True when every word in the text reads like a real word. */
function twz_is_meaningful_text(string $text, int $minLength = 3): bool
{
    $trimmed = trim($text);
    if (mb_strlen($trimmed, 'UTF-8') < $minLength) {
        return false;
    }
    foreach (preg_split('/\s+/u', $trimmed) ?: [] as $token) {
        if (!twz_looks_like_word($token)) {
            return false;
        }
    }
    return true;
}

/** Complete name: letters only, at least first + last name, no gibberish. */
function twz_is_valid_full_name(string $name): bool
{
    $trimmed = trim($name);
    if (mb_strlen((string) preg_replace('/[^a-zA-ZñÑ]/', '', $trimmed), 'UTF-8') < 4) {
        return false;
    }
    if (!preg_match("/^[a-zA-ZñÑ'. -]+$/", $trimmed)) {
        return false;
    }
    $words = preg_split('/\s+/u', $trimmed) ?: [];
    if (count($words) < 2) {
        return false;
    }
    foreach ($words as $token) {
        if (!twz_looks_like_word($token)) {
            return false;
        }
    }
    return true;
}

function twz_validate_email(string $raw): ?string
{
    $s = trim($raw);
    if ($s === '') {
        return 'Please enter your email.';
    }
    if (mb_strlen($s, 'UTF-8') > 160) {
        return 'That email looks too long.';
    }
    if (!filter_var($s, FILTER_VALIDATE_EMAIL)) {
        return 'Please enter a valid email address.';
    }
    return null;
}

/** Mobile number, digits only: PH = exactly 10 (after +63), others = 5-14. */
function twz_validate_mobile(string $raw, string $iso): ?string
{
    $ok = $iso === 'PH'
        ? (bool) preg_match('/^[0-9]{10}$/', $raw)
        : (bool) preg_match('/^[0-9]{5,14}$/', $raw);
    return $ok ? null : 'Please enter a valid mobile number (digits only).';
}
