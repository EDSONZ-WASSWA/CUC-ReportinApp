# Hosting checklist (iFastNet / shared cPanel PHP + MariaDB)

The app is built to run on plain shared hosting — no websockets, no supervisor, no
queue daemon, no Node on the server. Everything that would need a worker is either
synchronous or drained by one cron line.

## Server requirements

- PHP 8.3+ with extensions: `pdo_mysql`, `mbstring`, `openssl`, `zip`, `gd`,
  `fileinfo`, `ctype`, `json`, `curl` (`gmp` only for Web Push — optional).
- MariaDB/MySQL 10.6+ / 8.0+, one database + user.
- Composer (run locally and upload `vendor/`, or via cPanel SSH if available).

## Install

1. Upload the `api/` tree to `~/app/api` (keep `public/` as the only web-visible dir —
   point the domain docroot at `api/public`).
2. `cp .env.example .env` then set:
   - `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://your-domain`
   - `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT=3306`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
   - `QUEUE_CONNECTION=database` (already the default)
   - `SESSION_DRIVER=database`, `CACHE_STORE=database`
   - `MAIL_*` (a real mailbox — notifications are in-app, mail only if you add it)
3. `php artisan key:generate`
4. `php artisan migrate --force` then `php artisan db:seed`
5. `php artisan storage:link` if you serve any public files (exports/backups stream
   through the API, so this is optional).
6. `php artisan config:cache route:cache view:cache`

## The one cron line

Add a single system cron in cPanel running every minute:

```
* * * * * cd /home/USER/app/api && php artisan schedule:run >> /dev/null 2>&1
```

That one line covers everything:

- every minute: `queue:work --stop-when-empty` — drains push-notification jobs and
  any queued exports (database queue driver, no daemon).
- daily 07:00 EAT: `reports:notify-overdue` — missed-due-date notifications.
- daily 08:00 EAT: `backup:remind` — stale-backup reminder to admins.
- weekly Sunday 02:00 EAT: `backup:run` — PHP dumper backup to `storage/app/backups/`
  (mysqldump is used automatically if it exists; on iFastNet it doesn't).

## Push notifications

- In-app inbox always works.
- Native push (Expo): nothing to configure server-side; `EXPO_ACCESS_TOKEN` only if
  Expo rate-limits.
- Web Push: needs PHP `gmp` (usually absent on shared hosting) — if it's missing the
  feature self-disables and logs once. To enable: `php artisan push:vapid-keys`, put
  the keys in `.env` (`VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT`).

## Storage & uploads

- Attachments and backups live under `storage/app/` — **outside** `public/`. Do not
  symlink them; downloads stream through permission-checked API routes.
- Keep `storage/` and `bootstrap/cache/` writable by PHP.

## Exports

PDF (dompdf) and Excel (maatwebsite/excel) render synchronously on request — no
queue needed. Large list exports are chunked server-side.

## Verification after deploy

- `GET /api/v1/push/config` → `{"vapid_public_key": null}` when Web Push is off.
- `php artisan backup:run` → a `.sql.gz` appears in `storage/app/backups/`.
- Log in as the seeded conference admin → Backups screen lists it.
