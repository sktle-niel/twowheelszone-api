<?php
// Appointment helpers: timezone conversion + Philippine work-hours check.
//
// The admin schedules a call at the CLIENT's local date/time (the client says
// "Friday 4 PM my time" wherever they live). We convert that to a UTC instant,
// verify the same moment lands inside PH work hours, and store UTC + the
// client's IANA timezone so both sides can be shown their own local time.

declare(strict_types=1);

const TWZ_PH_TZ = 'Asia/Manila';

// Parse "YYYY-MM-DD" + "HH:MM" in an IANA timezone. Null when anything is off.
function twz_parse_client_datetime(string $date, string $time, string $tz): ?DateTimeImmutable
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
        return null;
    }
    if (!in_array($tz, DateTimeZone::listIdentifiers(), true)) {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i', "$date $time", new DateTimeZone($tz));
    if ($dt === false || $dt->format('Y-m-d H:i') !== "$date $time") {
        return null; // rejects impossible dates like Feb 30
    }
    return $dt;
}

// The same instant as PH local time.
function twz_to_ph(DateTimeImmutable $dt): DateTimeImmutable
{
    return $dt->setTimezone(new DateTimeZone(TWZ_PH_TZ));
}

// True when the PH-local moment falls inside work hours [start, end] —
// e.g. 7 & 21 allow 7:00 AM up to and including 9:00 PM.
function twz_within_ph_work_hours(DateTimeImmutable $dt, int $startHour, int $endHour): bool
{
    $ph = twz_to_ph($dt);
    $minutes = (int) $ph->format('G') * 60 + (int) $ph->format('i');
    return $minutes >= $startHour * 60 && $minutes <= $endHour * 60;
}

// Minutes since local midnight for the same instant viewed in $tz.
function twz_local_minutes(DateTimeImmutable $dt, string $tz): int
{
    $local = $dt->setTimezone(new DateTimeZone($tz));
    return (int) $local->format('G') * 60 + (int) $local->format('i');
}

// A one-hour call starting at $minutes fits the window [startHour, endHour]:
// it starts no earlier than the window opens and is finished by the close.
function twz_call_fits(int $minutes, int $startHour, int $endHour): bool
{
    return $minutes >= $startHour * 60 && $minutes + 60 <= $endHour * 60;
}

// "Fri, Jul 10, 2026 · 4:00 PM"
function twz_format_moment(DateTimeImmutable $dt): string
{
    return $dt->format('D, M j, Y') . ' · ' . $dt->format('g:i A');
}

// Both views of a stored appointment, or null when none is set.
// $utc is "Y-m-d H:i:s" in UTC; $tz is the client's IANA timezone.
function twz_appointment_view(?string $utc, ?string $tz): ?array
{
    if ($utc === null || $utc === '' || $tz === null || $tz === '') {
        return null;
    }
    try {
        $dt = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
        $client = $dt->setTimezone(new DateTimeZone($tz));
    } catch (Throwable $e) {
        return null;
    }
    return [
        'client_time' => twz_format_moment($client),
        'client_tz'   => $tz,
        'ph_time'     => twz_format_moment(twz_to_ph($dt)),
        'utc'         => $dt->format(DateTimeInterface::ATOM),
    ];
}
