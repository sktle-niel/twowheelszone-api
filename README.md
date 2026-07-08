# TWO WHEELS ZONE API

A tiny PHP + MySQL REST API for the Two Wheels Zone website's **Contact** and
**Franchise** forms. Each submission is **saved to MySQL** and **emailed** to
the owner (`niel.ladica07@gmail.com`), with a confirmation to the visitor.

No framework, no Composer — PHPMailer is vendored under `app/PHPMailer/`, so it
runs on plain Hostinger shared hosting.

## Endpoints

| Method | Path             | Description                                        |
| ------ | ---------------- | -------------------------------------------------- |
| GET    | `/`              | Health check / endpoint list                       |
| POST   | `/contact.php`   | Contact-us message (JSON body)                     |
| POST   | `/franchise.php` | Franchise application (JSON body)                  |
| GET    | `/status.php`    | Public tracker: `?ref=TWZ-XXXXXX` → status         |
| POST   | `/login.php`     | Admin login → bearer token                         |
| GET    | `/session.php`   | Admin whoami (DELETE = logout)                     |
| GET/POST | `/admin.php`   | Admin: list inquiries, set status, schedule calls  |

Admin scheduling is timezone-aware: the owner enters the **client's local
date/time + IANA timezone** (OFW-friendly); the server converts it, rejects
anything outside PH work hours (`WORK_START_HOUR`–`WORK_END_HOUR`, default
7:00–21:00 Asia/Manila), stores UTC + the client zone, and emails the client
the schedule in their own time.

Both POST endpoints validate server-side (same gibberish rules as the
frontend), rate-limit per IP, block reused emails, and return:

```json
{ "ok": true, "reference": "TWZ-7G2K9Q", "emailed": true }
```

Error shapes: `{ "errors": { field: msg } }` (422), `{ "error": msg }`
(409 used email, 429 rate limited, 4xx/5xx everything else).

## Anti-spam / limits

| Guard             | Contact                  | Franchise               |
| ----------------- | ------------------------ | ----------------------- |
| Honeypot (`hp`)   | yes (fake 200)           | yes (fake 200)          |
| Min gap per IP    | 30 s                     | 60 s                    |
| Per IP hourly     | 5                        | 2                       |
| Per IP daily      | 15                       | 3                       |
| Used-email guard  | 24 h cooldown (default)  | once, forever (default) |

Cooldowns are configurable via `CONTACT_EMAIL_COOLDOWN_HOURS` /
`FRANCHISE_EMAIL_COOLDOWN_HOURS` in `.env` (0 = never again).

All guards are single indexed SELECTs against the lead tables themselves —
blocked/spam requests never write to the database.

## Project layout

```
twowheelszone-api/
├─ app/                 # application code (never web-served)
│  ├─ PHPMailer/        # vendored PHPMailer
│  ├─ bootstrap.php     # loads .env + helpers, returns config
│  ├─ config.php        # env-driven configuration
│  ├─ countries.php     # ISO -> dial map (mirror of frontend countries.ts)
│  ├─ db.php            # PDO singleton
│  ├─ guard.php         # per-IP rate limit + used-email guard
│  ├─ http.php          # CORS, security headers, JSON I/O
│  ├─ input.php         # field cleaning, reference generator
│  ├─ mailer.php        # branded owner + client emails
│  └─ validation.php    # server-side mirror of src/lib/validate.ts
├─ bin/cleanup.php      # daily cron: anonymize ip_hash/user_agent after 7 days
├─ bin/reminders.php    # 10-15 min cron: "tomorrow" + "starting soon" call
│                       #   reminders to both the client and the owner
├─ database/schema.sql
├─ public/              # web root (point the subdomain's docroot HERE)
└─ .env                 # secrets (git-ignored; see .env.example)
```

## Local development

1. Start Laragon (MySQL) and create the database + tables:
   ```
   mysql -u root -e "CREATE DATABASE IF NOT EXISTS twowheelszone"
   mysql -u root twowheelszone < database/schema.sql
   ```
2. `copy .env.example .env` (the defaults fit Laragon).
3. Double-click `start-api.bat` → API at `http://localhost:8001`.
4. In the frontend, set `VITE_API_URL=http://localhost:8001` (`.env.local`).

## Deploy (Hostinger)

See `SECURITY.md` for the full checklist. Short version: upload everything,
point the subdomain docroot at `public/`, create the DB and run
`database/schema.sql`, fill in `.env` (real `ALLOWED_ORIGINS`, random
`IP_SALT`, SMTP mailbox), and add a daily cron for `bin/cleanup.php`.
