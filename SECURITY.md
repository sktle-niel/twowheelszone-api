# TWO WHEELS ZONE API — Security notes & deploy checklist

Public, unauthenticated form endpoints are spam magnets, so the design goal is:
**a blocked request costs one indexed SELECT and writes nothing.** There are no
accounts, sessions, or uploads — the attack surface is two POST endpoints.

## Before going live (do all of these)

1. **Lock CORS to your real domain.** In the production `.env`:
   ```
   ALLOWED_ORIGINS=https://twowheelszone.com
   ```
   (exact origin(s), never `*` — with `*` the Origin check on POSTs is skipped).

2. **Set a strong `IP_SALT`.** Used to hash visitor IPs for rate limiting:
   ```
   php -r "echo bin2hex(random_bytes(32));"
   ```
   Never keep the default `twz-local-dev-salt-change-me`.

3. **Force HTTPS.** `public/.htaccess` already redirects HTTP → HTTPS on
   Apache; make sure the subdomain has an SSL cert in hPanel. The app sends
   `Strict-Transport-Security` once the request is HTTPS.

4. **Turn off error display.** In production `php.ini` (or hPanel):
   ```
   display_errors = Off
   log_errors = On
   ```
   All errors are already caught and logged; clients only get generic messages.

5. **Protect secrets.** `.env` lives at the project root, outside `public/`,
   and is git-ignored. Point the subdomain's **document root at `public/`**
   so `app/`, `bin/`, `database/`, and `.env` are never web-reachable.

6. **Run `database/schema.sql`** on the production database.

7. **Leave `APP_ENV` unset in production** (defaults to `production`) so the
   app warns loudly to the error log if `ALLOWED_ORIGINS` is ever `*`.

8. **Schedule the cron jobs** (hPanel → Cron Jobs):
   - `php /home/.../twowheelszone-api/bin/cleanup.php` — daily. Anonymizes
     `ip_hash` / `user_agent` on rows older than 7 days — leads are kept.
   - `php /home/.../twowheelszone-api/bin/reminders.php` — every 10-15
     minutes. Sends the "call is tomorrow" and "starting soon" reminders
     (both client and owner). Tune via `REMINDER_DAY_HOURS` /
     `REMINDER_SOON_MINUTES` in `.env`.

## Built-in protections (already in the code)

- **Rate limits (per IP, salted-hashed):**
  - Contact: 30 s min gap + 5/hour + 15/day.
  - Franchise: 60 s min gap + 2/hour + 3/day.
  - Status tracker: 30 lookups/minute.
  - Admin API (even with a valid token): 240 reads/min + 60 writes/min.
  - Session checks: 120/min. Login: 10 fails/15 min per IP + 5/30 min on the
    admin account itself + a flat 300 ms delay on every failed attempt.
- **Used-email guard:** an email that already inquired is rejected with a
  friendly 409 — 24 h cooldown for contact, one-application-forever for
  franchise (both tunable in `.env`). Emails are normalized to lowercase.
- **Honeypot:** hidden `hp` field; bots that fill it get a fake success (200)
  and nothing is stored or emailed.
- **Zero-write blocking:** every guard reads the (indexed) lead tables —
  spam floods can't bloat the database.
- **Injection/XSS:** prepared statements everywhere; email HTML escapes all
  user-supplied values; control characters stripped from input.
- **Validation:** the server re-checks everything the frontend checks
  (gibberish heuristics, name/email/mobile formats, franchise minimum of
  PHP 1,200,000, income allow-list) — 422 with per-field messages.
- **CSRF:** JSON-only + Origin allow-list on writes (a cross-site HTML form
  can't send `application/json` without a CORS preflight), with a startup
  warning if `ALLOWED_ORIGINS=*` reaches a non-development environment.
- **Request size cap:** JSON bodies over 32 KB are rejected (413).
- **Headers:** `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`,
  `Cross-Origin-Opener-Policy`, `Cross-Origin-Resource-Policy`,
  `Permissions-Policy`, a deny-all `Content-Security-Policy` (JSON-only API),
  `Strict-Transport-Security` (over HTTPS); `X-Powered-By` removed. Every
  JSON response is `Cache-Control: no-store` so tokens/lists never land in
  shared caches. The frontend serves `robots.txt` disallowing `/admin` and
  the dashboard page injects `noindex, nofollow`.
- **Privacy:** raw IPs are never stored — only salted SHA-256 hashes, and even
  those are wiped by the daily cleanup after 7 days.

## Optional future hardening

- CAPTCHA (e.g. Cloudflare Turnstile) if honeypot + limits ever prove
  insufficient.
- Move rate limiting to APCu/Redis if traffic grows enough that even the
  SELECT matters (it won't at inquiry-form volumes).
