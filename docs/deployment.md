# Deployment — iFastNet shared hosting (cPanel)

This guide takes the zip produced by `deploy/build-package.sh` to a working
CUC Reporting installation on iFastNet (or any cPanel host with Apache +
PHP 8.3 + MariaDB). No composer, Node, queue daemon or websockets are needed on
the server — everything runs through one cron line.

For the API-only variant (no SPA, docroot pointed straight at `api/public`),
see `docs/hosting-checklist.md` — the package layout below is the recommended
one because it also serves the web app.

## 1. What the package contains

`cuc-reporting-<date>.zip` extracts to a folder with:

```
api/           Laravel code + production vendor/ (composer install --no-dev
               --optimize-autoloader already run — no composer needed on server)
public_html/   upload CONTENTS into the domain's public_html:
                 index.html, _expo/, assets/, favicon.ico, push-sw.js  → SPA at /
                 api/    → Laravel front controller (index.php pre-patched)
                 .htaccess → SPA fallback + /api passthrough
               The Laravel code stays in ~/api, OUTSIDE the web root.
docs/          all documentation
deploy/        README.md, post-deploy.sh, .env.production.example
```

The web build resolves its API base as `<same-origin>/api/v1`, so the same zip
works on any domain — no rebuild needed when the domain changes.

## 2. Server requirements

In cPanel → **Select PHP Version** / **MultiPHP INI Editor**:

- **PHP 8.3+** (the app requires `^8.2`; 8.3 is what it was built/tested on).
- Extensions: `pdo_mysql`, `mbstring`, `openssl`, `zip`, `gd`, `fileinfo`,
  `ctype`, `json`, `curl`, `intl`, `bcmath`.
- **`gmp`** — only for Web Push to browsers. iFastNet usually lacks it; the
  feature self-disables and the in-app notification inbox still works.
- **MariaDB/MySQL** — create one database + one user in cPanel → MySQL
  Databases, and note the four values (host is normally `localhost` or
  `127.0.0.1` on cPanel, not the DB name prefix you type).
- **SSL** — enable AutoSSL/Let's Encrypt in cPanel → SSL/TLS Status. The app
  works over HTTP but push notifications and secure storage require HTTPS.
- Cron access — cPanel → **Cron Jobs**.
- **Database memory** — the Home figures read a lot of report data, so the
  database's InnoDB buffer pool should be at least **128 MB** (MariaDB's own
  default). Check it in cPanel → phpMyAdmin → SQL:
  `SELECT @@innodb_buffer_pool_size / 1024 / 1024 AS mb;`. On shared hosting
  the pool is the host's: if it is below 128 MB, ask the host (L214).
- **MariaDB version and timestamps.** MariaDB 10.4 or later, or MySQL 8. Check the
  version in phpMyAdmin → SQL with `SELECT VERSION(), @@explicit_defaults_for_timestamp;`
  and write it in the release notes. Either value of the setting works, because every
  migration defines its timestamps in full (L257.5).
- **Security headers (L240.3).** The package's `public_html/.htaccess` sends
  `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`,
  `Referrer-Policy: no-referrer`, HSTS (over HTTPS only), and this content security
  policy:
  `default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; worker-src 'self'; manifest-src 'self'; media-src 'self' blob:; object-src 'none'; frame-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'`.
  - Styles are allowed inline because React Native Web writes them at run time. Scripts
    are not.
  - When the package is built with `--api-url` on another origin, that origin is added to
    `connect-src` and `img-src`.
  - Answers under `/api` carry Laravel's own headers and no policy.
  - The host needs `mod_headers`. It is on by default on cPanel hosts.

## 3. Upload

1. Download `deploy/dist/cuc-reporting-<date>.zip`, extract it locally.
2. In cPanel **File Manager** (or FTP/SFTP), upload:
   - the contents of `public_html/` → into `public_html/` (merge; the folder
     already contains `cgi-bin` — leave it)
   - `api/` → into the home directory, i.e. `~/api` (a **sibling** of
     `public_html`, NOT inside it)
   - `deploy/` and `docs/` → anywhere outside `public_html` (e.g. `~/deploy`,
     `~/docs`) — optional but useful.
3. Resulting layout:

   ```
   /home/USERNAME/
     api/            ← Laravel code
     public_html/
       index.html    ← SPA
       api/          ← Laravel front controller
       .htaccess
     deploy/ docs/
   ```

## 4. Configure `.env`

```bash
# cPanel Terminal (or run deploy/post-deploy.sh which does this for you):
cd ~/api
cp .env.production.example .env
nano .env        # or edit in File Manager
```

Set at minimum:

| Key | Value |
|---|---|
| `APP_NAME` | `CUC Reporting` |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` — **never true in production** |
| `APP_URL` | `https://your-domain` (no `/api`, no trailing slash) |
| `FRONTEND_URL` | **required:** the web app's public address, `https://your-domain` when the app is served from the domain root (no trailing slash). Email links and the verify link and QR code printed on every report (`FRONTEND_URL/verify/{code}`, D13, L132) use it; a wrong value prints a QR code that opens nothing. |
| `DB_CONNECTION` | `mysql` |
| `DB_HOST` / `DB_PORT` | `localhost` / `3306` (cPanel) |
| `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | the cPanel MySQL values |
| `MAIL_*` | a real cPanel mailbox SMTP, or `MAIL_MAILER=log` to disable mail (in-app notifications still work) |
| `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY` / `VAPID_SUBJECT` | only for Web Push — see §7 |
| `BACKUP_PUBLIC_KEY` | **required:** the system owners' public key from `php artisan backup:keypair`, run on the owners' own computer. Without it, every backup is refused (L242). The secret key never goes on the server. See `docs/backup-restore.md`. |
| `OWNER_ALERT_EMAILS` | The owners' addresses, separated by commas. They are told when a backup fails or a support issue is escalated. |
| `CUC_APP_VERSION` | Optional. The version shown when no release file exists (default `1.0.0`). |

Leave `QUEUE_CONNECTION=database`, `SESSION_DRIVER=database`,
`CACHE_STORE=database`, `FILESYSTEM_DISK=local` as shipped — they are the
shared-hosting-safe defaults.

Then:

```bash
php artisan key:generate
```

`deploy/post-deploy.sh` automates §4–§6 (it creates `.env` from the template
if missing, generates the key only when empty, migrates, seeds, links storage
and prints the cron line). It is safe to re-run.

## 5. Database

```bash
cd ~/api
php artisan migrate --force     # creates all tables incl. forms/permissions
php artisan db:seed             # roles, conference, admin user, form definitions
```

- `--force` is required outside local env; migrations are idempotent.
- The seeder creates the initial conference admin
  (`conference.admin@example.test`, phone `+256700000001`). Set `SEED_PASSWORD`
  in `.env` **before** seeding to choose the password; otherwise a throwaway
  default is used — change it immediately after first login. The seeder prints
  the credentials it created.
- Re-running `db:seed` does **not** clobber edited data (seeders are
  create-if-missing), but do not re-seed casually on a live system.
- **Updating a live site with a data migration** (for example `2026_12_30_200008`
  and `200009`, which give stored report rows and audit findings their row ids,
  L336, L337): put the site in maintenance mode first, so no screen saves an
  old copy while the data changes, and send the new app only after the migration:
  ```bash
  php artisan down          # the app shows 'offline' and keeps unsent work on the phone
  php artisan migrate --force
  # then upload the new app bundle (public_html), then:
  php artisan up
  ```
  Take a verified backup before the migration (§10). A data migration changes
  only the shape data is kept in, never a figure, and can be run again safely.

## 6. Storage link & permissions

The app serves `/api/storage/*` (uploaded conference logo etc.) through a
symlink that `artisan storage:link` cannot create in this layout (the served
front controller is `public_html/api/`, not `api/public/`). Create it manually:

```bash
ln -sfn ../../api/storage/app/public ~/public_html/api/storage
```

`post-deploy.sh` attempts this automatically and prints the copy fallback if
your host disables `ln -s`.

Permissions: PHP only writes inside `~/api/storage/` and
`~/api/bootstrap/cache/`. `755` usually suffices; use `775`/`777` only if the
host's PHP user differs from the FTP user. **Never** make `public_html/`
writable.

## 7. Push notifications (optional)

- In-app inbox always works.
- **Native app push (Expo)** — nothing server-side; `EXPO_ACCESS_TOKEN` only if
  Expo rate-limits.
- **Web Push (browsers)** — needs the `gmp` PHP extension (usually absent on
  iFastNet → feature self-disables; `GET /api/v1/push/config` returns
  `vapid_public_key: null`). To enable where gmp exists:

  ```bash
  php artisan push:vapid-keys     # prints a VAPID key pair
  # paste into .env, then:
  php artisan config:clear        # only if you ran config:cache (see §9)
  ```

## 8. The one cron line

cPanel → **Cron Jobs** → add (every minute):

```
* * * * * cd /home/USERNAME/api && php artisan schedule:run >> /dev/null 2>&1
```

That single line covers everything (`api/routes/console.php`):

- every minute — `queue:work --stop-when-empty`: drains push-notification jobs
  and queued exports (database queue; no daemon needed);
- daily 00:15, 00:20 and 00:30: `postings:expire`, `forms:apply-versions` and `interventions:expire`;
- daily 02:00: `backup:run`, which writes an encrypted backup to `storage/app/backups/*.sql.gz.enc` (L242);
- daily 03:00 and 03:10: pruning of failed jobs and of spent sign-in records;
- daily 06:30 and 07:00: `reports:notify-reminders` and `reports:notify-overdue`;
- daily 08:00: `backup:remind`, which reminds the IT admins when no backup has succeeded in 26 hours;
- hourly: `structure:apply-moves`, `users:lift-suspensions` and `auth:clear-resets`;
- monthly: `periods:generate`.

Daily times are in the conference time zone (setting `calendar.timezone`, D82).

To check that it fires, open Console → **System status**. Each scheduled task shows its last run and result, and the scheduler is marked as not running if it has not ticked in 5 minutes (L252).

## 9. Optional optimisations (do AFTER go-live, not before)

- `php artisan config:cache route:cache view:cache` — faster, but **bakes
  `.env` values**: any later `.env` edit requires re-running `config:cache`.
  The package deliberately ships without it.
- `php artisan queue:restart` after each deploy that changes code (the
  scheduler-driven worker picks it up automatically each minute anyway).

## 10. Backups, restore and the release history

- **Backups** are made daily and encrypted, and only the system owners' secret key opens them.
  - Retention keeps 14 daily and 12 monthly backups.
  - They are listed in Console → **Backups**.
  - Making the key pair, decrypting, the restore test every 90 days and a real restore are all in **docs/backup-restore.md**.
- A cPanel-level backup of `~/api/storage/app/backups/` is a useful second copy. It holds only sealed files.
- **Release history (L252.3):**
  - The build writes `api/release.json` into the package: the version from `app/package.json`, the short commit hash (null when built outside git) and the build time in UTC. Don't edit or delete it on the server.
  - `deploy/post-deploy.sh` runs `php artisan release:record` after the migrations and seeders. It appends the release, and the time of the deploy, to `storage/app/releases.json`, and keeps the newest 200.
    - Running it again for the same release adds nothing.
    - Without `release.json`, it prints a warning and exits 0, so a deploy never fails on it.
  - Console → **System status** and its release list read these two files.
  - `storage/app` must be writable by PHP. The history survives deploys because the package's storage folder holds no files. Upload over the existing storage folder; never replace it.
  - If the history file is lost, it starts again at the next deploy. Nothing else depends on it.

## 11. The official SDA logo

Two layers:

1. **Runtime (no deploy needed):** Admin → Settings accepts a
   PNG, JPEG or WebP logo of 1 MB or less (SVG is refused since phase 2: it could carry script); it replaces the placeholder in the app header
   and generated PDFs immediately.
2. **Before release:** the placeholder files must be replaced with the real
   artwork — `app/assets/brand/sda-logo.placeholder.{png,svg}` (app bundle)
   and `api/resources/brand/sda-logo.placeholder.{png,svg}` (PDFs/exports).
   This is a code change → rebuild `app/dist` (`npx expo export`) and re-run
   `build-package.sh --rebuild`.


### 11a. Build-time brand file (`app/brand.json`, phase 2, L15)

The native app's name, slug and URL scheme cannot change at run time, so they are build
configuration, read by `app/app.config.ts` from `app/brand.json`:

| Key | CUC value | Notes |
|---|---|---|
| `name` | `CUC Reporting` | Name under the icon on the phone |
| `slug` | `cuc-reporting` | Expo project slug |
| `scheme` | `cucreporting` | Deep-link scheme. Set once per deployment: changing it after release breaks links already sent |
| `splashBackgroundColor` | `#003365` | Copy of the navy brand token in `app/src/constants/theme.ts`; change both together |
| `adaptiveIconBackgroundColor` | `#e8ebf7` | Copy of the `neuBase` token |

A copy of the app for another field edits only this file before building. Everything else the
user sees (conference name, app name inside the app, logo, letterhead, level names, currency,
timezone, translations) is a setting the IT admin edits in the app, with no build.

## 12. Verification checklist

- [ ] `https://your-domain/` loads the login screen (SPA)
- [ ] `https://your-domain/api/v1/push/config` returns JSON (API alive)
- [ ] Log in as seeded admin → dashboard loads real data
- [ ] `BACKUP_PUBLIC_KEY` is set, and Console → Backups lists an **encrypted** backup after the 02:00 run (or after `php artisan backup:run`, run once by hand)
- [ ] The system owners have decrypted that backup on their own computer and recorded a restore test (`docs/backup-restore.md`)
- [ ] `php artisan schedule:list` shows the scheduled commands of §8, and Console → System status shows the scheduler running
- [ ] Console → System status shows the release that was just deployed
- [ ] Console → System status → mail test reaches your own mailbox
- [ ] Submit a test report as a pastor → officer can review it
- [ ] `SELECT @@innodb_buffer_pool_size / 1024 / 1024;` shows 128 or more (L214)
- [ ] `curl -sI https://your-domain/` shows `Content-Security-Policy` and
      `Strict-Transport-Security` (L240.3)
- [ ] Sign in as an officer: the second step is asked for, and the
      authenticator app enrols (L238)
- [ ] A director's Home opens in under 2 seconds after the first visit
- [ ] Admin → Settings → **Reporting starts on** is set to the go-live date, so earlier periods are not counted as missing (L215.2)
