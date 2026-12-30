# Phase 10 design: the system owner portal

The goal (`docs/AGENT_PROMPT.md`, phase 10): the system owners see what they need to keep the platform healthy, find bugs and fix them, without touching church data.

The gap map of 29 December 2026 (read-only, on `p9/admin-console`) found:
- the health, release, audit, security, backup and support data of phase 9 can be reused (`SystemHealth`, `ScheduledTasks`, `Releases`, `AuditReader`, `OwnerAlerts`, `BackupService`, `AccountControl`, `SupportIssue`);
- the portal itself (D48) does not exist: no owner host, no owner guard, no request log, no log viewer, no crash reporting, no app version, no maintenance switch, no forced update, and no alerts for an outage, an error spike or a full disk.

The "Ask first" items:
- **Libraries:** answered by D90. Sentry, `expo-application` and `expo-local-authentication` are approved. Pulse and Telescope are not added.
- **Who gets which alert:** decided in L276.
- **Q33, signing in as a user:** decided in L274.5. It is not built.
- **The D48 owner account names:** not needed to build. The accounts are created at go-live with `users:privileged create` (L275.4).

L-numbers L266–L299 are kept for phase 10. Phase 11 uses L300 onwards, so the two phases, built at the same time, never take the same number.

## 1. What exists and what changes

| Duty | What exists (phase 9) | What phase 10 adds |
|---|---|---|
| The portal | Nothing | An owner host with its own guard, sign-in, short sessions, an IP allow-list and an audit of every page (L266, L267) |
| Health | `SystemHealth::report()`: versions, DB size, disk, queue, failed jobs, scheduler, tasks, last backup | Response times, error rate, server load and memory, slow queries, storage per disk, and history over time (L268) |
| Logs | One `single` log file, no viewer | Daily JSON logs, a masking processor, a request id, a viewer with filters, and a sampled request log (L268, L269) |
| Mobile app health | Nothing | Sentry for app and API errors, app versions in use, offline queue health per device, and failed sends with their error code (L270) |
| Audit and security | `AuditReader`, the security page, two warnings | Every conference, five suspicious-activity rules, and the breach checklist with incident records (L271) |
| Platform information | Versions and the release history | The migration list, environment keys with secrets hidden, drivers, and checks of mail, PDF and Excel (L272) |
| Backups | The list and restore tests, already open to `system.portal` | An owner view (L273) |
| Support tools | The support log (IT admin) | User lookup, retry of failed jobs, maintenance mode with a message, forced update (L274) |
| Privileged accounts | `users:privileged` at the server's console only | The same actions in the portal, for IT admins, officers and other owners (L275) |
| Alerts | A failed backup and an escalated support issue (L264) | An outage, an error spike, a nearly full disk and a stopped scheduler (L276) |
| The app | 30-day phone sessions with no idle limit | The app lock, app version headers, maintenance and update screens, sync health, and Sentry (L270, L274, L279) |

## 2. Lead decisions (D89: decided by the Lead, for the owner's review)

**L266. Where the portal lives: server-rendered pages on the owner host (D48).**
1. **The address.** The portal is served by the same Laravel application at a separate host, set as `OWNER_PORTAL_HOST` (for example `owner.cucreports.org`).
   - On cPanel, the owner subdomain's document root is the same `api/public` folder as the API. `docs/deployment.md` explains this.
   - Its routes are in `api/routes/owner.php`, registered with `Route::domain(config('cuc.owner_portal.host'))`.
   - Any portal path on the main host answers 404, and so does every portal path when `OWNER_PORTAL_HOST` is empty.
   - Tests use `owner.localhost`.
2. **Why server-rendered.** The pages are Blade views with plain HTML forms and one small stylesheet, not part of the Expo app.
   - D48 says "web only, never shipped inside the Android or iOS app". A route inside the Expo app would ship in the phone bundle even if it were hidden.
   - A session cookie, CSRF tokens and a strict CSP with no inline script are Laravel's standard tools and need no new library.
   - Blade has stayed stable across Laravel versions, which suits a 20-year system (D55).
   - The pages need no JavaScript. Filters are GET forms, and actions are POST forms with a confirm step page. A chart is a server-drawn SVG.
3. **Its look.** It uses the app's tokens (colours, type scale, spacing) copied into `api/resources/css/owner.css`, with a light and a dark theme that follow `prefers-color-scheme`. It is plain and dense, like an admin page, and it is readable at 390 px.
4. **The language.** English only. The owners are technical staff, and D43's Luganda covers the people who report. The page texts are in `api/lang/en/owner.php`, so a translation can be added later without code.

**L267. The portal's guard, sign-in and session (D48, D46).**
1. **The guard.** A new `owner` guard, using the session driver and the `users` provider.
   - The `EnsureSystemOwner` middleware lets in only an approved, unsuspended account holding `system.portal`.
   - It uses its own session cookie (`cuc_owner_session`): host-only, `Secure`, `HttpOnly` and `SameSite=Strict`.
   - Sanctum tokens are never accepted on the portal, and the portal's cookie is never accepted by `/api`.
2. **Sign-in.** A password, then the second step, every time.
   - The second step uses an authenticator app or a recovery code. The email code is not offered on the portal, because a mailbox is a weaker factor and the portal is the highest-privilege door.
   - An owner with no authenticator app is sent to set one up in the app first, so the portal has no enrolment flow of its own.
   - Failed attempts count towards the same lock as the app (L240).
3. **The session.** 15 minutes idle and 8 hours at most.
   - The session id is regenerated at sign-in and at the second step.
   - Signing out ends the session at once.
   - A password change or a suspension ends every portal session of that account.
4. **The IP allow-list.** The setting `portal.ip_allowlist` holds a list of addresses or CIDR ranges. Empty means any address is allowed.
   - Only the portal can change it.
   - A change that would shut out the address the owner is using now is refused (`would_lock_out`).
   - `php artisan owner:allowlist --clear`, run at the server's console, empties it if the owners are ever locked out.
5. **Every page is audited.**
   - Every GET writes `portal.view` with the page name and its filters, never the values found.
   - Every POST writes its own action (`portal.job_retry`, `portal.maintenance_on` and so on).
   - Owners are 2 or 3 people, so the number of rows stays small.
6. **Headers.** The security headers of L240, plus a strict CSP (`default-src 'self'`, no inline script, `frame-ancestors 'none'`) and `Cache-Control: no-store` on every page.

**L268. Health and the request log, without Pulse or Telescope (D90).**
1. **The request line.**
   - A middleware on `/api` appends one JSON line per request to `storage/logs/requests-YYYY-MM-DD.jsonl`, opened in append mode with a lock.
   - The line holds: time, request id, method, route pattern (`/api/v1/submissions/{submission}`, never the URL or the query), status, the error code from the error envelope, duration in ms, peak memory, user id, conference id, client, app version and the app screen.
   - It never holds a body, a header value other than these, an IP address or a token.
   - D90 rules out a database write on every request; an append to a file is far cheaper and needs no daemon.
2. **Aggregation.**
   - Every 5 minutes, `requests:aggregate` reads the new lines, from an offset it keeps, into `request_stats_hourly` (route pattern, hour, count, 4xx, 5xx, total and maximum duration, and a duration histogram with buckets of 100, 250, 500, 1000, 2500 and 5000 ms, plus more).
   - It also copies into `request_samples` every 5xx, every 4xx other than 401 and 404, every request over 1 second, and 1 in 20 of the rest. That is D90's sampled request log.
3. **What is kept.** The daily files 14 days, `request_samples` 30 days, and `request_stats_hourly` 400 days, pruned daily.
4. **Response times and error rate.** The portal's Health page shows, from `request_stats_hourly`:
   - the 50th and 95th percentile times, read from the histogram;
   - the error rate;
   - the busiest and slowest routes, for the last hour, day and 30 days, each with an SVG line.
5. **Server load, memory and disk.**
   - `server:sample` runs every 5 minutes and stores `sys_getloadavg()`, memory from `/proc/meminfo`, the free and total space of each disk the app writes to, the database size (hourly), and the size of `storage/app`.
   - The rows go to `server_samples`, kept 400 days.
   - If the host disables a function or a file, the value is stored as null and the page says "not available on this server". It is never an error.
6. **Slow queries.**
   - `DB::listen` records a query that took longer than `health.slow_query_ms` (default 500) to `storage/logs/slow-queries-YYYY-MM-DD.jsonl`.
   - It stores the SQL with its `?` placeholders, never the bindings, plus the time, the route pattern and the request id.
   - A query under the limit costs one comparison.
7. **The scheduled tasks** come from `ScheduledTasks` (phase 9), with each task's last run, result and duration.

**L269. Application logs.**
1. **The log files.**
   - Production logs go to the `daily` channel, kept for 14 days.
   - They are written with Monolog's JSON formatter, so the viewer can filter them without guessing at text.
   - `LOG_STACK=daily` goes into the env templates.
2. **Masking.**
   - The `MaskSensitive` processor runs on every record before it is written, on every channel.
   - It replaces with `[hidden]`:
     - any context or extra key in a deny list (`password`, `token`, `secret`, `code`, `answers`, `values`, `amount`, `name`, `email`, `phone`, `note`, `body` and others);
     - emails, phone numbers, bearer tokens and long digit runs in messages.
   - A `QueryException` is logged with its SQLSTATE, its driver code and its SQL with placeholders, never its bindings. Laravel's own message puts the bound values into the text, so it is not used.
   - Unit tests feed it real exception shapes.
3. **A request id.**
   - Every API answer carries `X-Request-Id`, and every log line and request line has it.
   - The app shows it as "Reference" on an error message, so a user can quote it to support (L274.1).
4. **The viewer.** It reads the daily files, newest first.
   - Filters: time range, level, user id, route pattern, request id, app screen and text.
   - Output: 100 lines a page, each opening to its masked context and its stack trace.
   - It reads the files backwards, so a large day does not load into memory.

**L270. Mobile app health (D49, D90).**
1. **Sentry in the app.** `@sentry/react-native` ~8.28.1, set up as the Expo SDK 58 docs show, with the config plugin and source maps uploaded at build time.
   - `sendDefaultPii` is off, and tracing is off (`tracesSampleRate: 0`) to keep within the free plan.
   - `beforeSend` and `beforeBreadcrumb` remove:
     - request and response bodies;
     - query strings;
     - form answers;
     - names, emails, phone numbers and amounts (one shared scrubber with unit tests);
     - every breadcrumb that is not navigation or an HTTP status.
   - The user is set as an id only.
   - With no `EXPO_PUBLIC_SENTRY_DSN`, Sentry is not started.
2. **Sentry in the API.** `sentry/sentry-laravel` 4.x.
   - `send_default_pii` is false, and `before_send` runs the same deny list as `MaskSensitive`.
   - It reports only exceptions, not performance.
   - With no `SENTRY_LARAVEL_DSN`, it is off.
3. **The portal links to Sentry**, using the setting `portal.sentry_url`. It does not copy Sentry's data, because that would need a stored Sentry token, and a link does the job.
4. **The free plan.** Sentry's free Developer plan allows about 5,000 errors a month and one user (checked on 29 December 2026 from third-party summaries; the owner confirms on sentry.io before signing up).
   - One user means one owner holds the Sentry login.
   - Duplicate events are grouped, and the app sends at most one copy of an error per session.
   - This is listed for the owner.
5. **App versions.**
   - The app sends `X-App-Version` (`nativeApplicationVersion` and `nativeBuildVersion` from `expo-application` on a phone, the release id on the web) and `X-App-Client` on every request.
   - Sign-in stores them on the token row: new columns `app_version` and `app_build` on `personal_access_tokens`.
   - They are updated only when they change, so there is no write on every request.
   - The portal counts the people on each version from the tokens used in the last 30 days.
6. **Offline queue health.**
   - The app posts `POST /me/sync-health` with these fields only: queued count, the oldest queued item's age, failed count, the last error code, and the last successful sync.
   - It never sends what is queued.
   - It posts at start-up and when a value changes, at most once an hour.
   - The values are stored per device token in `device_sync_states`.
   - The portal lists devices whose oldest item has waited more than 24 hours, or that have failed items.
7. **Failed sends.** These come from `request_samples`: submission and attachment routes that answered 4xx or 5xx, with the error code, the app version, the user id and the request id. No content is involved.

**L271. Audit and security in the portal.**
1. **The audit log.** The full audit log of every conference, through `AuditReader` (owners already read every conference), with the phase 9 filters.
   - Sign-ins, failed sign-ins, locked accounts, interventions and views of members' giving are the categories that already exist, each as a preset filter.
   - The portal shows who viewed giving and when, never the giving itself.
2. **Suspicious activity.** `security:scan` runs hourly. Each rule is a setting with its threshold:
   - 10 or more failed sign-ins for one account within an hour;
   - failed sign-ins for 5 or more accounts from one shortened IP within an hour;
   - a second-step lock;
   - a privileged account signing in from a new device;
   - one person opening the giving of 30 or more churches in a day.

   Each finding is stored once in `security_findings`, with its rule, account id and time. An owner marks it reviewed, with a note. The rules only flag: they never lock an account by themselves.
3. **The breach checklist (D47).** An "Incidents" page records an incident:
   - when it was found;
   - what was affected, picked from categories, never the data itself;
   - who handled it.

   The steps are: contain it, assess the risk, notify the Personal Data Protection Office, tell the people affected if the risk calls for it, and review. Each step has a tick, a date and a note.
   - The checklist's wording is a setting, `privacy.breach_steps`, because the owner's legal advice (Q29) may change it.
   - The page says that the law expects the Office to be notified at once, and it shows the hours since the incident was found.
   - Incidents are never deleted.

**L272. Platform information.**
1. **Versions.** PHP, Laravel, MariaDB, the release (from `release.json`), and the Expo SDK and app builds in use (from L270.5).
2. **Migrations.** Every migration, with its batch, or "pending". This is read-only: the portal never runs a migration.
3. **The environment.**
   - These keys are shown with their values: `APP_ENV`, `APP_DEBUG`, `APP_URL`, `LOG_CHANNEL`, `LOG_STACK`, `LOG_LEVEL`, `QUEUE_CONNECTION`, `CACHE_STORE`, `SESSION_DRIVER`, `MAIL_MAILER`, `FILESYSTEM_DISK`, `DB_CONNECTION` and `OWNER_PORTAL_HOST`.
   - Every other key in `.env.production.example` shows only "set" or "not set".
   - A value is never shown for a key that is not on the list.
4. **Services.** Each check runs only when an owner presses it, and is audited:
   - mail: the phase 9 test, sent to the owner's own address;
   - PDF: renders a one-page test document in memory and reports the time taken;
   - Excel: writes a one-sheet test file in memory and reports the time taken.
5. **The release and deployment history** from `Releases` (phase 9).

**L273. Backups.** Every backup, with its size, result and checksum, and the last restore test, using the phase 9 routes that already accept `system.portal`. Recording a restore test moves to the portal; the app keeps its read-only view. Downloads are as in phase 9 (sealed files only).

**L274. Support tools.**
1. **User lookup.** Search by email, phone or account id. The page shows:
   - the account's status, roles and postings (place names);
   - the second step (on or off, never its secret);
   - devices: label, client, app version and last seen;
   - the sync health from L270.6;
   - the last 20 failed requests from `request_samples`: route, status, error code, request id and time.

   It never shows a report or a figure. Each lookup is audited as `portal.user_lookup`, with the account id.
2. **Failed jobs.** The page lists each failed job's id, queue, job name, time, and the first line of its error, masked. It never shows the job's payload.
   - Retry and Forget each have a confirm step and are audited.
3. **Maintenance mode with a message.**
   - `artisan down` is not used: it would stop the portal and the scheduler too, and the app is served as static files that it does not reach.
   - Instead, a switch is kept in the database (`maintenance_windows`), holding the message in English and Luganda, its start, and its expected end. It is cached for 30 seconds.
   - While it is on:
     - `/api/v1` answers `503` with the code `maintenance` and the message, except `GET /config`, `GET /health` and sign-out;
     - the app shows a maintenance screen with the message and checks again every minute;
     - the IT admin and the system owners can still sign in and use the app, so they can check a fix before turning it off;
     - offline drafts stay queued on the device and are sent once it is off.
   - Turning it on or off is audited, and the IT admins are told.
4. **Forced update.**
   - The settings `app.min_version.android` and `app.min_version.ios`, plus `app.store_url.android` and `app.store_url.ios`, are served by `GET /config`.
   - A phone app below the minimum shows a blocking "Update the app" screen with the store link.
   - The API also answers `426 update_required` to a phone request whose `X-App-Version` is below the minimum, so an old build cannot keep writing.
   - The web app compares its release id with the server's release in `/config` and reloads once when they differ.
   - The minimum versions are changed in the portal only, audited.
5. **Signing in as a user (Q33): not built.**
   - The brief's default stands: it is not allowed.
   - The lookup, the request id and the reference shown to the user give support what it needs without seeing a report.
   - Q33 stays open for the owner. A yes later would need consent, read-only access, a time limit and an audit, and would be a separate piece of work.

**L275. Privileged accounts in the portal (Q2's second half, D37).**
1. **What it does.** The portal does what `users:privileged` does, for IT admins, officers and other system owners:
   - create (IT admins and officers only);
   - ~~approve a pending IT admin registration~~ (struck out by L283.11: IT admins never register themselves);
   - reset to a temporary password (D76) and reset the second step;
   - suspend and unsuspend, deactivate and reactivate;
   - post and end a posting;
   - change the email;
   - close an account after a deletion request.
2. **The same service and rules.** It runs through `AccountControl`, with the phase 9 rules: never your own account (`self_action`), never the last system owner (`last_system_owner`), the holder emailed, and the action shown in the officers' account-changes feed.
3. **Recovery.** One owner can reset another owner's password and second step. D48 says one owner can always recover another.
4. **Owner accounts are created only at the console.** Creating a system owner stays with `users:privileged create`, so the 2 or 3 named owners of D48 stay the owner's own choice. `users:privileged` stays for recovery.
5. **Confirm and audit.** Every action has a confirm page that names the account and the change. It is audited as `portal.account.<action>`, with the owner who did it.

**L276. Alerts, and who gets them (D48).**
1. **Recipients.** Every alert goes through `OwnerAlerts` (L264): `OWNER_ALERT_EMAILS`, else the system owners' accounts, else the IT admins.
   - One chain is simpler to set up and test.
   - An alert that nobody receives is worse than one that reaches the IT admin.
2. **An outage.**
   - The portal cannot report its own server being down, so a free external uptime check is set up by the owners, as D48 says.
   - It watches the new route `GET /health`. That route answers 200, or 503 when the database cannot be reached or the scheduler's last tick is older than 10 minutes. Its body holds no detail.
   - This way the external check catches a stopped cron line as well as an outage.
   - `docs/deployment.md` gives the setup.
   - Choosing and signing up for the service is the owner's step. It must be free (D89).
3. **An error spike.** Checked by `requests:aggregate`: 20 or more 5xx answers within 15 minutes that are also 5% or more of the requests.
   - The thresholds are settings.
   - It is sent at most once an hour, and the email names the top routes and error codes.
4. **A nearly full disk.** Checked hourly by `server:sample`, when a disk is at least `alerts.disk_used_pct` full (default 90).
   - If `alerts.disk_quota_mb` is set, the app's own storage plus the database size is compared with it instead, because shared hosting's quota is often smaller than the disk the server reports.
   - It is sent at most once a day.
5. **A failed backup** and **an escalated support issue**, as in phase 9.
6. **Records.** Each alert sent is stored in `owner_alerts_sent`, with its kind and time, and listed in the portal. It holds the time, never the content of the email.

**L277. The rule: no report content in the portal.**
1. **Data.** The portal reads only:
   - accounts, roles and postings;
   - the audit log, with the phase 9 redaction;
   - logs and request lines, masked;
   - health, backups, jobs and settings.

   It has no route to a submission, an answer, a figure or a giver.
2. **Tests.**
   - The phase 9 route sweep (`Phase9NoContentTest`) gets a portal twin. It signs in as an owner and walks every portal page with seeded reports and giving, then fails if a seeded figure, member name or answer appears in any page.
   - Masking tests cover `MaskSensitive`, the request line, slow queries, failed-job errors and the Sentry scrubbers in PHP and TypeScript.
3. **No figures in Sentry.** The app sends no form answers to Sentry, and a test of the scrubber pins it.

**L278. Settings added.** All are in the registry, with defaults:
- **Portal:** `portal.ip_allowlist`, `portal.sentry_url`, `portal.uptime_url` (a link to the owners' uptime page).
- **Health:** `health.slow_query_ms`.
- **Alerts:** `alerts.error_spike_count`, `alerts.error_spike_pct`, `alerts.disk_used_pct`, `alerts.disk_quota_mb`.
- **Security scan:** the five `security.scan.*` thresholds.
- **App:** `app.min_version.*`, `app.store_url.*`.
- **Privacy:** `privacy.breach_steps`.

These are system settings, editable in the portal only, except `app.store_url.*`, which the IT admin can also edit.

**L279. The app lock, and what it changes (L237.2, L265.3, D90).**
1. **When the app locks.** On a phone, `expo-local-authentication` asks for the fingerprint, face or device PIN in two cases:
   - when the app returns after `security.app_lock_minutes` in the background (default 5);
   - when the app starts with a saved session.
2. **Who must use it.**
   - Required for officers, the IT admin, system owners and anyone who can see members' giving (D2).
   - Optional, on by default, for everyone else, who can switch it off in Profile.
3. **A phone with no screen lock.**
   - A required account is told to set up a screen lock, and is signed out until it does.
   - An optional account is warned once.
4. **Too many failed attempts.** After 5 failed attempts the app signs out, and the next sign-in needs the password and the second step.
5. **What it changes on the server.** Once the app lock exists, phone sessions get a server idle limit of 14 days, set by `session.phone_idle_days`.
   - This narrows L265.3's known limit: a browser that claims to be the phone app no longer keeps a session open for 30 days without use.
   - The claim itself still cannot be proved without the stores' device attestation, which would need a further library. It stays listed as a known limit.
6. **Encrypted local drafts (L237.3) stay deferred.** A phone has no built-in AES. `expo-crypto` offers only digests and random bytes, so encrypting drafts on a phone needs a further library and the owner's yes. Until then, the drafts rely on the app lock and the device's own encryption. This is listed for the owner.

**L280. The backend's build choices, accepted (its report B1–B23, 29 December 2026).**
- **Routes and the guard:**
  - The owner routes load first, and with `OWNER_PORTAL_HOST` empty no portal route exists.
  - `api/*` on the owner host answers a 404 page.
  - The portal's sign-in challenge lives only in the server session, so it can never become an API token.
  - `not_owner` counts towards the password lock.
  - A fingerprint of password, status, second step and deletion ends a portal session when any of them changes.
- **Settings and health:**
  - System settings are stored once, on the home conference, each with who may edit it.
  - The health ranges are an hour, a day and a month, and the percentiles are the histogram's bucket bounds.
  - One request in 20 is sampled, plus every 4xx, 5xx and slow one.
  - `/health` writes no request line.
  - Security findings are kept once an hour (once a day for the giving rule) and never lock an account.
- **The portal pages:**
  - Times typed in portal forms are conference-local and stored in UTC.
  - Restore tests and downloads made from the portal are audited with `via: portal`.
  - The portal creates only IT admins and officers.
  - The environment page lists the template's keys with their values hidden.
  - `/users` finds an account by id, email or phone, never by name.
  - `owner.php` is English only.
- **The build:**
  - The build exports the web app afresh, unless `--reuse-dist` is given and the export was built from the same commit.
  - The Expo SDK version is read from the installed package.

**L281. What a portal page records of its search box.**
- `portal.view` records the filters of a page, but never free text, because a search can hold a member's name, an email or a phone number. The audit log must not become a copy of the personal data it guards.
- **On `/users`,** the search is recorded as the ids of the accounts it found, so each lookup can still be traced to the people it touched.
- **On `/logs`, `/requests` and any other page with a text box,** the entry records only that a text search was made, with its length.
- **Other filters** (dates, levels, routes, ids) are recorded as typed.

**L282. Reusing a migrated test database while building (with D94).**
- Every `php artisan test` rebuilds its test database, and on this machine a rebuild took up to an hour. While building, `CUC_TEST_REUSE_DB=1` lets a run reuse a test database that is already migrated and seeded.
- It takes effect only when the `migrations` table lists exactly the migration files in the tree. If any differ, the run rebuilds as usual.
- Each test still runs in its own rolled-back transaction.
- It is off by default. The final full run of every suite, and any run before a pull request's proof, rebuilds from scratch.
- `TestCase` documents it, and so does `CLAUDE.md`'s command list.

**L283. After the independent review (technical-reviewer, 29 December 2026: 3 major, 10 minor, nits).**
1. **A failed job shows no value from its error (M1, L277).**
   - The jobs page's summary does not rely on the pattern mask:
     - an error line holding `SQLSTATE[` shows only the exception class, the SQLSTATE and the driver code;
     - any other line shows the class, with every quoted literal (`'…'`, `"…"`) replaced by `[value]` and the ` in <path>:<line>` tail removed;
     - the mask still runs after that.
   - The no-content sweep adds a failed job whose error line holds the sentinel member name and a 5-digit amount.
2. **An expected refusal is not an error (M2, L269, L270).**
   - An `AppException` below 500, and the 503 `maintenance` answer, are never reported: not to the log at error level, and not to Sentry.
   - Any other 5xx `AppException` is still reported, because it is a fault.
   - This keeps Sentry's free tier for real errors and keeps `/logs` readable.
3. **What a system owner does to a content account is shown (M3). L275.2 holds and the contract follows it.**
   - When an owner changes a content account in the portal or at the console, the officers' "Account changes" feed gets an `account_changed_by_owner` entry with the owner's name. A content account is an officer, an officer assistant, or anyone who reads reports or giving. The changes covered are:
     - the email;
     - a temporary password;
     - a second-step reset;
     - an officer posting;
     - reactivation.
   - The other system owners are told through `OwnerAlerts`, and the holder is emailed as today. One owner alone cannot quietly take over an officer's account and read reports, which is the same rule phase 9 set for the IT admin (L241).
   - `security:scan` gets a sixth rule: one person changes the email or password of an account and also resets its second step within 24 hours. A finding is raised to the owners.
4. **The mask also hides amounts (minor 1, D49).**
   - Numbers with thousands separators (`250,000`) are masked, and so are decimals with 2 to 4 places (`45000.0000`).
   - The structured fields that the request line writes itself (status, duration, ids) are kept.
   - The backup failure log passes the exception itself, so it goes through the QueryException rule.
5. **Maintenance answers are not server errors (minor 2).** The error-spike count and the request samples leave out lines whose `error_code` is `maintenance`.
6. **The aggregator works in batches (minor 3).**
   - Each `requests:aggregate` run reads at most 20,000 lines or 8 MB, and saves its offset after each batch.
   - A long cron outage is caught up over several runs, within shared hosting's memory limit.
7. **The portal checks the permission (minor 4).** `AccountsController` checks `accounts.privileged.manage` (team 0) on every action, as the contract and RBAC_MATRIX say.
8. **Confirm pages are audited (minor 5).** Every confirm page writes `portal.view`, as L267.5 says for every page read.
9. **A required account on a phone with no screen lock is signed out (minor 6).**
   - L279.3 holds. The app shows why ("Set up a screen lock on this phone, then sign in again") and signs out, without waiting for a tap.
   - No screen behind it renders or fetches.
10. **A new web release does not interrupt work (minor 7).**
    - On the web, a new release shows a banner: "A new version is ready", with a Reload button.
    - The app reloads by itself only at a cold start, or when the user next goes to Home.
    - A forced update (426) still blocks at once (L274).
11. **There is no "approve an IT admin registration" (minor 8).** IT admins never register themselves: the system owners create them (D37). L275.1's line "approve a pending IT admin registration" is struck out, and the contract stands.
12. **Saving app versions keeps the fields not sent (minor 9).** Only the keys present in the form are saved.
13. **Test reuse is safer (minor 10, L282).**
    - The reuse check also compares a hash of `database/seeders` and `database/forms`, and each migration file's content, not only its name.
    - Any difference rebuilds the test database.
    - `CLAUDE.md` documents the switch.
14. **Nits, fixed:**
    - `/health` checks the database before the throttle, so a database that is down answers 503, as the contract says.
    - The allow-list treats only a missing table as "no list"; any other error fails closed with a 500.
    - The IT admins receive alerts without portal links they cannot open.
    - `Maintenance::on()` is removed if unused.
    - The exception's driver code is logged under `driver_code`, since `code` stays a denied key for sign-in codes.
    - `/owner.css` is served without a session, and may be cached.
    - The disk walk of `ServerSampler` is cached for an hour.
    - An incident's `conference_id` must exist.
    - `ReverseLines` reads CRLF files correctly.
15. **Nits, kept as they are:**
    - The migration dates (`2026_12_30_1xxxxx`) are the phase order of the parallel branches, not the calendar.
    - During maintenance, a sign-in POST is refused before the 426 check; both answers stop it.
    - The phone's app-switcher snapshot stays an owner item (`expo-screen-capture`, a library).
16. **The portal pages after the screenshots** (the first set of portal screenshots):
    - A privileged account's page offers only the actions its state allows, and none on your own account, which says so.
    - "Post to an office" appears only for a conference account that is not an IT admin or a system owner.
    - Roles and statuses show their labels, not their keys.
    - The incident form's checkboxes sit beside their labels.
    - A refused maintenance form names the field in words ("the message in English").

**L284. L283 as built, and the last gap in a failed job's summary (29 December 2026).**
1. **The backend's choices are accepted:**
   - Incidents have no conference. The rule on an unknown conference id is applied to security findings instead: the id is set to null, so a finding is never dropped silently.
   - Ending an officer's office posting in the portal is also listed as `posting_changed`.
   - The `reset_pair` rule counts the two changes in either order, within `security.scan.reset_pair_hours` (default 24) of each other. Changes a person makes to their own account do not count.
   - The amount mask leaves times and IP addresses alone.
2. **The app engineer's choices are accepted:**
   - A release learned within 15 seconds of the app starting reloads at once, as a cold start. A later one shows the banner. Each release is acted on once.
   - The officers' list is titled "Account changes", since it now lists the system owners' changes too.
3. **A failed job's summary shows no message text at all (closes L283.1).**
   - Taking quoted text out still let an unquoted name through.
   - The summary is the exception's class, plus the SQLSTATE and driver code for a database error, and the job's name, queue and time.
   - The message itself is never shown. The job's own class and the server's log are enough to find the fault, and the no-content rule (L277) holds as a guarantee, not a pattern.
4. **The pages that change are photographed again** at 1440 px and 390 px, in light and dark, after this fix.

**L285. After the re-check (technical-reviewer, 29 December 2026: approved with nits).**
1. **Every finding of the first review is fixed or settled,** and the merge of phase 9 (873671b) kept both sides.
2. **The portal's labels follow the organisation's words (rule 10, D29):**
   - A role is named from the conference's terminology (`Terms`, `role.<name>`), as the app names it, falling back to `Access::ROLES`.
   - The postings table on a user's page shows the position and status labels, not their codes.
3. **Nits:**
   - Fixed:
     - the comments and the deployment notes say six scan rules;
     - the aggregator's comment says a run stopped between saving figures and saving its place may count one batch (at most 2,000 lines) twice;
     - the IT admin's Home (`/admin`) also reloads by itself for a new web release.
   - Accepted, as negligible:
     - a made-up word containing a backslash could pass as a class on `/jobs`;
     - the allow-list could fail open if the database broke between two queries of one request.
4. **`/logs` and Sentry stay masked, not class-only.**
   - Database errors are cut to their codes, every log message in the code is a fixed string, and lines are masked when written and when read.
   - Hiding every message there would hide what support needs to find a fault.
   - `/jobs` is class-only because its messages come from outside the code.

## 3. Contract and data changes (for `API_CONTRACT.md`, `DATABASE_SCHEMA.md`, `RBAC_MATRIX.md`)

**New tables**, each with `conference_id` where it holds tenant rows:
- `request_stats_hourly`
- `request_samples`
- `server_samples` (system-wide, no conference)
- `device_sync_states`
- `security_findings`
- `incidents` and `incident_steps`
- `maintenance_windows`
- `owner_alerts_sent`

**Changed tables:**
- `personal_access_tokens` gains `app_version` and `app_build`.
- None of the new tables has soft deletes. They are logs or records that are never deleted by users, like `audit_logs`, and they are pruned only by age, as L268.3 says.

**New API routes** (Sanctum, under `/api/v1`):
- `POST /me/sync-health`.
- `GET /health`, with no auth.
- `GET /config` gains `min_version`, `store_url`, `release` and `maintenance`.
- The `503 maintenance` and `426 update_required` envelopes.
- `X-Request-Id` and `X-App-Version` are documented.

**Portal pages** (owner guard, web only, in `api/routes/owner.php`):
- sign-in;
- health;
- logs;
- requests;
- app health;
- audit;
- security findings;
- incidents;
- platform;
- backups;
- users (lookup);
- privileged accounts;
- jobs;
- maintenance;
- app versions;
- settings;
- alerts.

They are listed in the contract as pages, not JSON.

**Permissions:** none new. `system.portal` (held by system owners) guards the portal. `accounts.privileged.manage` guards L275.

## 4. Who builds what

**Branch:** `p10/owner-portal`, in its own worktree, from the end of phase 9, with its own test database, `cuc_v3_testing_p10`.

**backend-engineer (p10):**
- the owner host, guard and sign-in;
- the Blade pages and `owner.css`;
- the request line and aggregation, server samples and slow queries;
- the daily JSON logs, `MaskSensitive` and the viewer;
- Sentry for Laravel;
- app version capture, `sync-health` and `device_sync_states`;
- the security scan and incidents;
- the platform information and service checks;
- maintenance mode, forced update and `/health`;
- the privileged accounts in the portal;
- the alerts;
- the portal's no-content sweep and the masking tests;
- the deployment notes.

Order: contract first, then the guard and the request line, then the rest.

**frontend-engineer (p10):**
- Sentry for the app, with the shared scrubber and its tests;
- the `X-App-Version`, `X-App-Client` and `X-App-Screen` headers;
- "Reference" on error messages;
- the maintenance and "Update the app" screens;
- the web release reload;
- sync-health reports from the offline queue;
- the app lock with its Profile switch;
- the IT admin's store-link settings.

It works from the contract once the backend has written it.

**technical-reviewer:** an independent review of each side, then a re-check of the fixes.

**Proof (D85):**
- the Pest files that changed, run on `cuc_v3_testing_p10`;
- `tsc`, lint and Vitest;
- portal screenshots at 1440 px and 390 px, light and dark;
- the app screens that changed, at both widths and in both themes;
- a real-API check of the maintenance, update and reference flows.

## 5. For the owner (listed, not blocking)

- **The external uptime check:** sign up for a free service and point it at `/health` and the owner host. The steps are in `docs/deployment.md`.
- **Sentry:** create the free account and the two projects, then put the two DSNs in the env. The free plan has one user, so one owner holds the login.
- **The owner host:** set up the subdomain in cPanel and put `OWNER_PORTAL_HOST` in the env.
- **Q33:** signing in as a user stays not allowed unless the owner says otherwise.
- **Encrypted local drafts** need a further library (L279.6).
- **Device attestation**, which would prove that the phone app is the phone app, would need a further library (L279.5).
- **The D48 owner account names**, at go-live.
