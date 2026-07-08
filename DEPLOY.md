# Deploying the Two Wheels Zone API to Hostinger

This API runs on standard **Hostinger shared hosting** (PHP 8 + MySQL +
phpMyAdmin). PHPMailer is bundled, so there is nothing to `composer install`.

Your subdomain's root is `public_html/twz_api/`. The plan: upload the whole
project there, but point the subdomain's **document root** at
`public_html/twz_api/public` — that keeps `app/`, `.env`, and `database/`
outside the web-reachable folder even though they physically live under
`public_html`.

---

## 1. Create the database (hPanel → Databases → MySQL Databases)

1. Create a new database + user. Hostinger prefixes them, e.g.
   `u123456_twowheelszone` (DB) and `u123456_twzuser` (user). Note the password.
2. Open **phpMyAdmin** for that database → **Import** tab → import
   `database/schema.sql` (this one file includes every migration; you do not
   need to run the files under `database/migrations/` separately on a fresh
   install).

## 2. Upload the files

Using **hPanel → File Manager** or **FTP**, upload the entire project into
`public_html/twz_api/` so the layout on the server is:

```
public_html/twz_api/
├─ app/            (never web-served once step 3 is done)
├─ bin/
├─ database/
├─ public/          ← this becomes the document root
├─ .env             (create this — see step 4)
└─ .env.example
```

Make sure `app/PHPMailer/` comes along inside `app/` — it's the vendored
mail library.

## 3. Point the subdomain's document root at `public/`

hPanel → **Domains → Subdomains** → find your `twz_api` subdomain → edit its
**document root** to:

```
public_html/twz_api/public
```

(Not `public_html/twz_api` itself — that would expose `app/` and `.env` to
the web. The `public/.htaccess` file is a safety net, but the document-root
setting is the real boundary.)

## 4. Configure `.env` on the server

Create `.env` at `public_html/twz_api/.env` (same level as `app/`, `bin/`,
`public/` — NOT inside `public/`) with the real values:

```ini
DB_HOST=localhost
DB_PORT=3306
DB_NAME=u123456_twowheelszone
DB_USER=u123456_twzuser
DB_PASS=your-db-password

ALLOWED_ORIGINS=https://twowheelszone.com
SITE_URL=https://twowheelszone.com

IP_SALT=paste-a-long-random-string-here
# Generate one with: php -r "echo bin2hex(random_bytes(32));"

ADMIN_EMAIL=niel.ladica07@gmail.com
ADMIN_PASSWORD_HASH=paste-the-bcrypt-hash-here
# Generate: php -r "echo password_hash('yourpassword', PASSWORD_DEFAULT);"
# Or just log in once with the .env values, then change it from the
# dashboard's Account tab — that writes straight to the database and
# takes over from .env automatically.

WORK_START_HOUR=7
WORK_END_HOUR=21
CLIENT_CALL_START_HOUR=6
CLIENT_CALL_END_HOUR=20

REMINDER_DAY_HOURS=24
REMINDER_SOON_MINUTES=90

CONTACT_EMAIL_COOLDOWN_HOURS=24
FRANCHISE_EMAIL_COOLDOWN_HOURS=0

MAIL_ENABLED=true
SMTP_HOST=smtp.gmail.com
SMTP_PORT=465
SMTP_SECURE=ssl
SMTP_USER=niel.ladica07@gmail.com
SMTP_PASS=your-gmail-app-password
MAIL_FROM=niel.ladica07@gmail.com
MAIL_FROM_NAME=Two Wheels Zone Website
MAIL_TO=niel.ladica07@gmail.com
```

> **Do not set `APP_ENV`** in production (leave it unset — it defaults to
> `production`). That's what makes the app warn loudly in the error log if
> `ALLOWED_ORIGINS` is ever left as `*`.

> `ALLOWED_ORIGINS` and `SITE_URL` must be the frontend's real origin, exact
> scheme + host (e.g. `https://twowheelszone.com`, no trailing slash). This is
> what every "Track it anytime" and Google-Meet-style link in emails is built
> from, and what the Origin/CSRF check compares against.

## 5. Email is already set up (reusing your local setup)

You've already got a working Gmail App Password locally — same values go
into the production `.env` above. If you'd rather use a domain mailbox
instead:

1. hPanel → **Emails** → create a mailbox, e.g. `no-reply@twowheelszone.com`.
2. Swap in:
   ```ini
   SMTP_HOST=smtp.hostinger.com
   SMTP_PORT=465
   SMTP_SECURE=ssl
   SMTP_USER=no-reply@twowheelszone.com
   SMTP_PASS=the-mailbox-password
   MAIL_FROM=no-reply@twowheelszone.com
   ```

If SMTP is misconfigured, submissions are still saved to MySQL — only the
email is skipped (`"emailed": false` in the API response).

## 6. Schedule the cron jobs (hPanel → Advanced → Cron Jobs)

Two jobs, both pointing at the PHP binary and the script's full path:

```
php /home/u123456/public_html/twz_api/bin/cleanup.php
```
Run **once a day**. Anonymizes `ip_hash` / `user_agent` on rows older than
7 days (leads themselves are kept).

```
php /home/u123456/public_html/twz_api/bin/reminders.php
```
Run **every 10-15 minutes**. Sends the "call is tomorrow" and "starting
soon" appointment reminders to both the client and the owner.

(Replace `u123456` with your actual Hostinger username — check any existing
cron job or File Manager path for the exact value.)

## 7. Test the live API

- Visit `https://api.twowheelszone.com/` → should return the health-check JSON.
- Log in at `https://twowheelszone.com/admin` with `ADMIN_EMAIL` +
  the password you hashed in step 4.
- Submit the Contact or Franchise form on the live site. Check:
  - phpMyAdmin → `contact_messages` / `franchise_applications` has a new row.
  - Your inbox received the notification + confirmation emails.
  - `/status` on the live site finds the new reference.

## 8. Point the frontend at this API

See the frontend repo's own `DEPLOY.md` — it sets `VITE_API_URL` to
`https://api.twowheelszone.com` at build time.

---

## Troubleshooting

| Symptom | Fix |
| --- | --- |
| `Something went wrong` / 500 on every request | Check `.env` DB credentials; confirm `schema.sql` was imported. |
| Forms fail with "Request blocked." (403) | `ALLOWED_ORIGINS` doesn't match the frontend's real origin exactly (scheme + host, no trailing slash). |
| `emailed: false` always | Check `SMTP_USER` / `SMTP_PASS` in `.env`; for Gmail, confirm it's an **App Password**, not the account password. |
| Admin login always "Wrong email or password" | `ADMIN_PASSWORD_HASH` wasn't set, or has stray whitespace/quotes around it in `.env`. |
| 404 on every request to the subdomain | Document root is still `public_html/twz_api` instead of `public_html/twz_api/public`. |
| Reminders never send | Confirm the cron job path and that `bin/reminders.php` runs without error manually via SSH/hPanel's "Run Now": `php bin/reminders.php`. |

See `SECURITY.md` for the full pre-launch security checklist (HTTPS, error
display, IP salt, etc.) — go through it once before announcing the site live.
