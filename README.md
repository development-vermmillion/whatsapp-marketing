# WhatsApp Campaign Manager

Multi-client admin panel for bulk WhatsApp Business messaging (official **WhatsApp Cloud API**).
Built with **Laravel 12 + Filament 3 + MySQL**, designed for **shared hosting** (no queue worker, no Node, no Redis, one cron entry).

## What you manage from the admin (no code changes needed)

| Area | What you can do |
|---|---|
| **Clients** | One record per client: their WhatsApp credentials (Phone Number ID, WABA ID, access token, app secret), webhook URL + verify token, batch size / pause / delay / daily limit / send-hours. "Test connection" and "Sync templates" buttons. |
| **Users** | Super admins (all clients) and client users (see only their own client's data). |
| **Audiences** | Per-client lists. Add contacts manually, or **import a CSV** (resumable, any extra columns become custom fields). Opt-out / opt-in status per contact. |
| **Templates** | Draft templates (header, body variables, footer, buttons), **submit to Meta**, refresh approval status, or sync templates created in Meta Business Manager. Test-send an approved template to any numbers. |
| **Campaigns** | Pick client → audience → approved template → map each `{{n}}` to name / phone / CSV column / fixed text (with fallback). Schedule, set batch size and pause per campaign. Start / pause / resume / cancel / retry failed / duplicate. |
| **Reports** | Live per-campaign sent / delivered / read / failed with percentages, failure reasons, per-recipient table and CSV export. Test-send log. |
| **Settings** | Global batch size, pause, delay, retries & retryable error codes, default country code, API version, opt-out/opt-in keywords and auto-replies. |

## How sending works (batches on shared hosting)

1. Pressing **Start** snapshots all *subscribed* contacts of the audience into the campaign.
2. A cron job runs `php artisan schedule:run` **every minute**. Each run sends one batch per running campaign
   (batch size → campaign, else client, else Settings), waits the configured delay between messages and stops before the
   time limit (`max_run_seconds`). Optional pause between batches (minutes) and per-client daily limit / send window.
3. Failures that are temporary (network, rate limit, 5xx, codes you list in Settings) are retried with back-off; others fail
   permanently with Meta's error code and message. A bad token (code 190…) pauses the campaign instead of failing everything.
4. Meta's **webhook** updates each message to delivered / read / failed, stores replies, and handles STOP / START keywords.
5. Everything is stored in the database, so a crash or restart resumes exactly where it stopped. Nothing is sent twice.

Throughput example: batch 100 + 1-minute cron ≈ 6,000 messages/hour. Raise the batch size or lower the delay for more —
stay within your Meta messaging tier (250 → 1K → 10K → 100K unique customers per 24h).

## Install

> Windows `cmd` swallows the `^` character, so version constraints in this project use `~` (e.g. `~3.3`). If Composer ever says it found `3.3.0 (exact version match)`, that is why.

Requirements: PHP 8.2+ (extensions `intl mbstring pdo_mysql zip curl openssl`), Composer, MySQL.

```bash
git clone https://github.com/development-vermmillion/whatsapp-marketing.git
cd whatsapp-marketing
./install.sh                 # downloads Laravel 12, installs Filament, creates .env + app key
# edit .env: APP_URL, DB_*  (APP_TIMEZONE defaults to Asia/Kolkata)
php artisan migrate --force
php artisan wa:make-admin you@example.com --name="Your Name"
```

Open `https://your-domain/admin` and log in.

### Cron (required for sending and CSV imports)

cPanel → Cron Jobs → every minute:

```
* * * * * /usr/local/bin/php /home/CPANELUSER/whatsapp-marketing/artisan schedule:run >> /dev/null 2>&1
```

If your host only allows URL cron, set `CRON_TOKEN` in `.env` to a long random string and call
`https://your-domain/cron/YOUR_TOKEN` every minute; also lower **Max seconds per scheduler run** in Settings to ~20.

### Shared hosting layout (cPanel)

* Upload the project **outside** `public_html` (e.g. `/home/USER/whatsapp-marketing`).
* Point the domain/subdomain document root to the project's `public/` folder (cPanel → Domains), **or** copy the contents of
  `public/` into `public_html/` and change the two paths in `public_html/index.php` to `/home/USER/whatsapp-marketing/vendor/autoload.php`
  and `/home/USER/whatsapp-marketing/bootstrap/app.php`.
* No SSH? Run `./install.sh` + `php artisan migrate` on your computer against the remote MySQL (or import the schema), then upload
  everything including `vendor/` and `.env`.
* Make `storage/` and `bootstrap/cache/` writable (chmod 775).
* Production: `php artisan config:cache && php artisan route:cache` (re-run after changing `.env`).

## Connect a client's WhatsApp number (once per client)

1. In Meta Business Suite create/choose a **WhatsApp Business Account**, add the phone number, create a **System User**
   and generate a **permanent token** (permissions `whatsapp_business_messaging`, `whatsapp_business_management`).
2. Admin → **Clients** → create the client and paste: Phone Number ID, WABA ID, (Meta App ID), access token, app secret.
3. In the Meta app → WhatsApp → Configuration → **Webhook**: paste the client's *Callback URL* and *Verify token* shown in the
   client form, then subscribe to **messages** and **message_template_status_update**.
4. Click **Test connection**, then **Sync templates**.

## Rules to keep in mind

* Business-initiated messages must use a **Meta-approved template**; only contacts who **opted in** should be messaged.
* Phone numbers are stored as digits with country code (`919876543210`). Numbers without a country code get the default one from Settings.
* Template variables: Meta forbids newlines/tabs in values; the app cleans them automatically. Empty values are replaced by the fallback (or `-`).
* Templates with dynamic URL-button suffixes and carousel/location headers are not supported yet.
