<?php
// Email notifications via PHPMailer (vendored under app/PHPMailer — no Composer).
// The submission is always saved to MySQL first; sending the email is a
// best-effort step, so a missing/invalid SMTP config never breaks the API.

use PHPMailer\PHPMailer\PHPMailer;

require __DIR__ . '/PHPMailer/Exception.php';
require __DIR__ . '/PHPMailer/PHPMailer.php';
require __DIR__ . '/PHPMailer/SMTP.php';

// A PHPMailer instance pre-configured for SMTP, with the brand "From" set.
function twz_smtp_mailer(array $mail): PHPMailer
{
    $mailer = new PHPMailer(true);
    $mailer->isSMTP();
    $mailer->Host       = $mail['host'];
    $mailer->SMTPAuth   = true;
    $mailer->Username   = $mail['user'];
    $mailer->Password   = $mail['pass'];
    $mailer->SMTPSecure = $mail['secure'] === 'tls' ? 'tls' : 'ssl';
    $mailer->Port       = $mail['port'];
    $mailer->CharSet    = 'UTF-8';
    $mailer->setFrom($mail['from'], $mail['from_name']);
    return $mailer;
}

function twz_income_label(string $id): string
{
    return [
        'business-owner'        => 'Business Owner',
        'employed-professional' => 'Employed / Professional',
        'ofw'                   => 'OFW / Overseas Income',
        'other'                 => 'Other',
    ][$id] ?? ($id !== '' ? $id : '—');
}

// Render an associative array as an email-safe two-column table.
// All user-supplied values are HTML-escaped here.
function twz_render_rows(array $rows): string
{
    $out = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">';
    foreach ($rows as $k => $v) {
        $out .= '<tr>'
            . '<td style="padding:10px 0;border-bottom:1px solid #efeee9;color:#6f6f6a;'
            . 'font-size:13px;width:160px;vertical-align:top;">' . htmlspecialchars((string) $k) . '</td>'
            . '<td style="padding:10px 0;border-bottom:1px solid #efeee9;color:#131410;'
            . 'font-size:14px;font-weight:600;vertical-align:top;">'
            . nl2br(htmlspecialchars((string) $v)) . '</td>'
            . '</tr>';
    }
    return $out . '</table>';
}

// Brand shell: near-black header with the yellow-accented wordmark.
function twz_email_shell(string $headline, string $inner): string
{
    return '
<div style="background:#f4f4f2;padding:28px 12px;font-family:Arial,Helvetica,sans-serif;">
  <table role="presentation" align="center" width="600" cellpadding="0" cellspacing="0"
         style="max-width:600px;width:100%;background:#ffffff;border:1px solid #eceae5;border-radius:14px;border-collapse:separate;overflow:hidden;">
    <tr>
      <td style="background:#131410;padding:20px 28px;">
        <span style="font-size:17px;font-weight:800;letter-spacing:0.5px;color:#ffffff;">
          TWO WHEELS <span style="color:#F7E332;">ZONE</span>
        </span>
        <p style="margin:4px 0 0;color:#9a9a96;font-size:11px;">Alagang Casa Para sa mga Motorista</p>
      </td>
    </tr>
    <tr>
      <td style="padding:24px 28px 6px 28px;">
        <h2 style="margin:0;color:#131410;font-size:19px;">' . $headline . '</h2>
      </td>
    </tr>
    <tr><td style="padding:8px 28px 24px 28px;">' . $inner . '</td></tr>
    <tr>
      <td style="background:#faf9f6;border-top:1px solid #eceae5;padding:14px 28px;color:#9a9a96;font-size:12px;">
        Two Wheels Zone · 329 Malvar Road, Puerto Princesa City, Palawan
      </td>
    </tr>
  </table>
</div>';
}

// The "xxx-yyyy-zzz" meeting code out of a Meet URL — the part people can
// type into the Meet app directly instead of clicking the link.
function twz_meet_code(string $link): ?string
{
    $path = trim((string) parse_url($link, PHP_URL_PATH), '/');
    return preg_match('/^[a-z]{3,4}-[a-z]{4}-[a-z]{3,4}$/i', $path) ? $path : null;
}

// Email block for the meeting type: a big tappable Google Meet button (plus
// the plain meeting code, for typing into the Meet app directly) for online
// calls, or the branch address for face-to-face meetings.
function twz_meeting_html(?string $type, ?string $link): string
{
    if ($type === 'online' && $link) {
        $code = twz_meet_code($link);
        return '<p style="margin:14px 0 4px;">'
            . '<a href="' . htmlspecialchars($link) . '" '
            . 'style="display:inline-block;background:#1F8E16;color:#ffffff;padding:11px 24px;'
            . 'border-radius:6px;text-decoration:none;font-weight:700;font-size:14px;">'
            . 'Join Google Meet</a>'
            . ($code
                ? '<br><span style="font-size:11px;color:#9a9a96;">or enter this code in the Meet app</span><br>'
                    . '<span style="display:inline-block;margin-top:4px;padding:4px 10px;background:#f4f4f2;'
                    . 'border-radius:4px;font-family:ui-monospace,Consolas,monospace;font-size:15px;'
                    . 'font-weight:700;letter-spacing:0.5px;color:#131410;">' . htmlspecialchars($code) . '</span>'
                : '<br><span style="font-size:12px;color:#9a9a96;">' . htmlspecialchars($link) . '</span>')
            . '</p>';
    }
    if ($type === 'inperson') {
        return '<p style="color:#3f3f3a;font-size:14px;line-height:1.6;">This is a '
            . '<strong>face-to-face meeting</strong> at our branch: 329 Malvar Road, '
            . 'Puerto Princesa City, Palawan.</p>';
    }
    return '';
}

// "Online (Google Meet)" / "In-person (branch)" for the owner's detail rows.
function twz_meeting_label(?string $type): string
{
    return $type === 'online' ? 'Online (Google Meet)'
        : ($type === 'inperson' ? 'In-person (branch)' : '—');
}

function twz_rows_as_text(array $rows): string
{
    $lines = [];
    foreach ($rows as $k => $v) {
        $lines[] = $k . ': ' . $v;
    }
    return implode("\n", $lines);
}

// New-lead notification to the owner inbox. Reply-To is set to the visitor
// so the owner can answer straight from their mail client.
function twz_send_owner_email(
    array $mail,
    string $subject,
    string $headline,
    array $rows,
    string $replyTo,
    string $replyToName
): bool {
    if (empty($mail['enabled']) || $mail['user'] === '' || $mail['pass'] === '') {
        return false;
    }
    try {
        $mailer = twz_smtp_mailer($mail);
        $mailer->addAddress($mail['to']);
        if ($replyTo !== '') {
            $mailer->addReplyTo($replyTo, $replyToName);
        }
        $mailer->isHTML(true);
        $mailer->Subject = $subject;
        $mailer->Body    = twz_email_shell($headline, twz_render_rows($rows));
        $mailer->AltBody = $headline . "\n\n" . twz_rows_as_text($rows);
        $mailer->send();
        return true;
    } catch (Throwable $e) {
        error_log('TWZ mail (owner) failed: ' . $e->getMessage());
        return false;
    }
}

// Best-effort confirmation to the visitor's own inbox.
function twz_send_client_confirmation(
    array $mail,
    string $to,
    string $name,
    string $subject,
    string $headline,
    string $bodyHtml
): bool {
    if (empty($mail['enabled']) || $mail['user'] === '' || $mail['pass'] === '') {
        return false;
    }
    try {
        $mailer = twz_smtp_mailer($mail);
        $mailer->addAddress($to, $name);
        $mailer->isHTML(true);
        $mailer->Subject = $subject;
        $mailer->Body    = twz_email_shell($headline, $bodyHtml);
        $mailer->AltBody = strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $bodyHtml));
        $mailer->send();
        return true;
    } catch (Throwable $e) {
        error_log('TWZ mail (client) failed: ' . $e->getMessage());
        return false;
    }
}
