# Phase 9 design: IT admin console

The goal (`docs/AGENT_PROMPT.md`, phase 9): the IT admin runs the platform, the CUC settings and the form builder, and does not read report content.

The two gap maps of 28 December 2026 (API and app, read-only, at `78a2256`) found two things:
- most of the console's API was built in phases 1, 2, 2B and 5;
- the screens, the second sign-in step and the no-content guarantee are what is missing.

Q3 is answered by D62 and D69. The other "Ask first" item (which parts of backup, monitoring and deployment exist, and the owner's tools) is answered by the maps and by L242 and L252. Q38 and Q50, both marked phase 9, are decided in L254 and L255.

## 1. What exists and what changes

| Duty | What exists | What phase 9 adds |
|---|---|---|
| Accounts | Create, update, move a pastor, deactivate, reactivate, reset to a temporary password (D76); registrations; teams | The D25 cascade everywhere, a pager, treasurer accounts, suspend, last activity, the user's security panel, the privileged-account guard (L241, L246) |
| Forms | Builder, request queue, versions, audiences (phase 5) | Queue counts on the console (L250) |
| Postings | API: list, to fix, transfer, end | Screens; vacant includes a deactivated or suspended holder (L247) |
| Edit requests | API: list, grant, refuse | Queue screen, paging, early revoke, notification to the IT admin (L247) |
| Structure and reference | Structure tree with history, settings, currencies, translations, terminology | Departments retire and history, settings history, currency edit (L248) |
| Configuration | Settings registry, reporting policies API with preview | Policies screen with an approval reference (L248) |
| Security | Fixed 15-minute lockout, one idle timeout | The second step, sessions and devices, sign-in audit, growing lockouts, headers, breached-password check, security page (L238–L240, L251) |
| Backup | Weekly plaintext dump, download, count retention, manual restore | Daily encrypted backups, status and failure alerts, checksums, restore-test records (L242) |
| Monitoring | `/up`, disk and last backup on the overview | System status page from one `SystemHealth` service shared with phase 10 (L252) |
| Audit | `GET admin/audit-logs`, about 75 actions | Conference scope, filters, export, redaction, missing actions (L243) |
| Support | Nothing | Support issue log (L253) |
| Integrations, deployment | Build and post-deploy scripts, docs | Status, mail test, release history (L252) |
| Interventions (D62) | Complete API, no screens | Request, decide and view screens, API additions (L245) |

## 2. Faults found by the gap maps (fixed, not decided)

- **G1.** The backup download is a plaintext dump of the whole database, so the IT admin gets every report and every member's giving outside any intervention (`BackupService.php:132-181`). It is closed by L242.
- **G2.** The IT admin can create or reset an officer's account and sign in as that person (`UserAdminController.php:80-93, 160, 244-260`). It is closed by L241 and L238.
- **G3.** An IT admin can reset or deactivate another IT admin (`UserAdminController.php:217, 244`). Closed by L241.
- **G4.** Reactivate sets `approved` from any status, so it skips approval of a pending or rejected registration (`UserAdminController.php:231-238`). It is allowed only from `deactivated` or `suspended`.
- **G5.** `audit_logs` has no conference scope (`AuditLog`), and its `action like` filter is not escaped. The raw `meta` includes free-text return notes and edit reasons. Closed by L243.
- **G6.** Failed sign-ins, sign-outs and lockouts are not audited, against D46 (`LoginService`). Closed by L240.
- **G7.** The `targets` table is never read: the API writes no church rows, and the only reader looks for church rows (`ReferenceAdminController.php:92`, `SubmissionService.php:236-266`). The Targets tab is unreachable for the IT admin. Closed by L249.
- **G8.** The users list has no pager, so only the first 25 accounts show (`users.tsx:44`).
  - Change posting offers only the first 40 districts (`users.tsx:172`).
  - Create lays out every district as chips, against D25 (`users.tsx:253, 312`).
  - Church treasurers cannot be created (`users.tsx:28`).
- **G9.** Intervention notifications open the wrong place or nowhere (`features/notifications/href.ts:17`).
- **G10.** The "Postings to fix" list does not count a deactivated holder as vacant (`PostingRules::toFix`).
- **G11.** No security headers or HSTS are sent, against D46.
- **G12.** The IT admin's Home is an empty report dashboard (`dashboard.tsx:388, 469`). Its `returned_open` card needs a permission the IT admin lacks.
- **G13.** The app sends `device_name: 'app'` on web and phones alike (`lib/auth.tsx:197`), so sessions cannot be told apart.
- **G14.** `user.update` audits field names without before and after values, and an email change does not tell the old address.

## 3. Lead decisions (D89: decided by the Lead, for the owner's review)

**L237. What phase 9 builds, and what waits.** Phase 9 builds every duty in the table in section 1. These wait:

1. **Passkeys.** D46 says "where the platform supports them". The current Laravel package, `laravel/passkeys`, is at 0.3.1. It is pre-1.0 and pulls in about ten packages. D55 asks for long-supported tools, so passkeys wait for a 1.0 release and the owner's yes.
2. **The app lock** (fingerprint, face or PIN when the app reopens, D46). It needs `expo-local-authentication`, which is not installed. Its size is measured and put to the owner before it is added. Until then, phones rely on the device's own screen lock.
3. **Encrypted local drafts and offline queue** (D46). They need a key kept by the app lock, so they go with item 2.
4. **To phase 10:** Pulse, Telescope, crash reporting (D49), the external uptime check, the log viewer, the maintenance switch, forced app updates, and device diagnostics (stuck offline queues, failed uploads). Phase 10 reads the same `SystemHealth` service (L252), so it is built once.
5. **To phase 11:** the fund columns (Q20) and the targets screen (L249).

**L238. The second step at sign-in (D46).**
1. **Methods:**
   - authenticator-app codes (TOTP, RFC 6238: 6 digits, 30-second step, one step either side, a used step refused);
   - ten one-time recovery codes, shown once and stored hashed;
   - an email code as a fallback (6 digits, 10 minutes, 5 tries).
   No new library is needed:
   - TOTP and base32 are written in PHP with `hash_hmac` and tested against the RFC 6238 and RFC 4648 vectors;
   - the enrolment QR uses `chillerlan/php-qrcode` (D86);
   - the app draws it with the installed `react-native-svg`.
2. **Who must use it:** system owners, IT admins, the three officers, and everyone who can see giving by name (D2, D24, D51: district pastors, associates, church treasurers and assistants, auditors).
   - A setting, `security.second_step_extra_roles`, can add roles but never remove these.
   - Everyone else may turn it on in Profile.
3. **Sign-in:**
   - For a user who must use it, or has turned it on, the right password returns a short challenge (10 minutes, 5 tries), never a token. The code then returns the token.
   - No bearer token exists before the second step.
4. **Enrolment** is forced in the same way as D76's password change.
   - A required user who has not enrolled gets a restricted session. It can do only three things: enrol, change the password and sign out. Everything else answers `403 second_step_enrolment_required`.
   - Enrolment needs the current password, and ends by showing the recovery codes, with "I have saved them" to confirm.
   - Enrolling signs out the account's other devices.
5. **Order with D76:**
   - An enrolled user with a temporary password passes the second step first, then changes the password.
   - So an IT admin who sets a temporary password still cannot get past the user's authenticator.
   - A new account enrols after the password change.
6. **No grace period.** The system is not live yet. From launch, every required user enrols at their first sign-in.
7. **Email fallback:**
   - It is used only for an account that has an email.
   - After anyone other than the user changes that email, it stays off for 72 hours, and the old address is told.
   - This closes the path "change the email, then use the email code".
8. **Limits and audit:**
   - Limits: 5 tries per challenge; 10 failed codes in 15 minutes lock the second step, and repeated locks grow (L240); an email code can be sent at most once a minute and 5 times an hour.
   - Audit entries: `auth.second_step.success|failed|locked` with the method, `auth.second_step.enrolled|reset`, `auth.recovery_code.used` with how many are left, `auth.recovery_codes.regenerated` and `auth.email_code.sent`.
   - No code, secret or QR is ever logged. The answers that carry them are `no-store`.

**L239. Sessions and devices (D46).**
1. **The app sends two values:** the client (`web`, `ios` or `android`) and a random device id kept on the device. The server keeps only the device id's hash.
2. **Limits, all IT admin settings with D46's defaults:**
   - web: 15 minutes idle for officers, admins and owners, 30 minutes for others, and 12 hours in any case;
   - phones: 30 days.
   - The single `session.idle_timeout_minutes` setting (120) is replaced by these.
3. **Devices:**
   - Profile lists the user's devices (client, rough place from the browser or device name, last used) and can sign out one device or all others.
   - The IT admin can see a user's devices and sign the user out everywhere.
4. **A sign-in from a device the account has not used before:**
   - tells the user in the app, and by email when they have one;
   - writes `auth.new_device`.
5. **No "remember this device" skip.** The second step is asked at every password sign-in. A phone stays signed in for 30 days, so it is rarely asked there.

**L240. Sign-in protection.**
1. **Audit:** every failed sign-in, sign-out and lockout is audited (`auth.login_failed`, `auth.logout`, `auth.lockout`). A failure records the user when the name is known, else a hash of what was typed.
2. **Growing lockouts:** after 5 failures, the lock grows from 15 minutes, doubling up to 24 hours. The IP budget (40 in 15 minutes) stays. The IT admin can unlock an account (audited).
3. **Headers:** the API and the web app send the security headers (nosniff, frame deny, no-referrer, a content security policy on the web app) and HSTS over HTTPS.
4. **Breached passwords:** a new password is checked against breached passwords with Laravel's `Password::uncompromised()`, as D46 asks.
   - It sends only the first 5 characters of the password's hash.
   - When the check cannot be reached, the password is accepted and the miss is logged.
   - D79's 8–12 characters still apply.

**L241. Account control must not open report content (G2, G3).** An account that can read reports is a key to report content, so the IT admin's control of accounts is limited.
1. **Privileged accounts:**
   - The three officers' accounts, IT admins and system owners are created, reset, suspended, deactivated, re-posted and second-step-reset only by system owners (`accounts.privileged.manage`).
   - The IT admin cannot change them.
   - Until the owner portal exists (phase 10), system owners use an audited artisan command (`users:privileged`).
2. **Other accounts that can read content:** pastors, associates, zone leaders, directors, treasurers and auditors.
   - The IT admin keeps D37's rights, but every create, password reset, second-step reset, email change and posting change on such an account:
     - tells the account holder, in the app and by email when they have one;
     - is listed for the officers on the Staff page under "Account changes by the IT admin" for the last 30 days.
   - A second-step reset needs a reason and signs the account out everywhere.
3. **The account holder notices.** After a password or second-step reset, the holder's own sign-in fails, they are told, and the officers see the change. Together with L238.5, this means the IT admin cannot quietly sign in as anyone.

**L242. Backups are encrypted, daily and watched (G1).**
1. **Encryption:**
   - Every backup is encrypted with libsodium (`secretstream`), using a new random key per backup.
   - That key is sealed to the system owners' public key (`BACKUP_PUBLIC_KEY` in `.env`).
   - The server and the IT admin hold only ciphertext. The IT admin may still run and download backups, to keep an off-site copy, but cannot read them.
   - Only the system owners decrypt, offline, with `php artisan backup:decrypt` and their private key.
2. **No plaintext in production.** Production refuses to write a plaintext backup.
   - If the key is missing or `ext-sodium` is absent, the run fails with `backup_key_missing` or `encryption_unavailable` and raises an alert.
   - Local and test runs use a generated test key.
   - `ext-sodium` is added to `docs/hosting-checklist.md`.
3. **Schedule and records:**
   - Backups run daily (the work list says daily) instead of weekly.
   - Each run records its status, finish time, duration, error code, SHA-256 and a manifest (rows per table).
   - A failed run alerts the IT admins (in the app and by email) and the system owners (email, `OWNER_ALERT_EMAILS`).
4. **Retention:** keep the newest 14, plus the newest of each month for 12 months. Both numbers are settings.
5. **Restore tests:**
   - The owners record each restore test (date, result, notes) with the backup it used.
   - The console shows the last one and warns after 90 days without one.
   - The restore steps stay a runbook in `docs/backup-restore.md`, updated for decryption.
6. **The hosting account is a key too.** Anyone who holds the hosting account (cPanel) or the database password can read everything, whatever the app does. The deployment guide recommends that the system owners hold them, not the IT admin. This is the owner's choice and is listed in section 6.

**L243. The audit log (G5).**
1. **Scope and filters:**
   - The log is scoped to the conference; system owners see every conference.
   - Filters: person, action, category (sign-in, accounts, roles and permissions, configuration, forms, reports, giving views, interventions, backups), subject, IP and dates.
   - The text filter is escaped.
   - Export to Excel, which is itself audited.
2. **Actions added:**
   - every role grant and removal (`role.grant`, `role.revoke`);
   - PDF and Excel exports of a report (`submission.export`);
   - the sign-in entries of L240.
3. **No report content in the log for non-recipients.** For readers who do not receive the report concerned, free-text notes and reasons on report actions (returns, edit requests) are replaced by "(note hidden)". The IT admin sees that a report was returned and when, not what the note says.
4. **Readable names.** The app shows plain-language action names, not keys.

**L244. Proving the no-content rule.** Three tests:
1. **A route sweep:**
   - seed a sent report with a sentinel member name and a sentinel amount;
   - call every GET route the IT admin role can reach, including the backup download, the audit log and its export, the overview and the system status;
   - assert that neither sentinel appears in any answer.
2. **Interventions:** every step is audited, a view after revoke or expiry is refused, and names are hidden.
3. **Sign-in:** for every required role, the password alone never returns a token.

**L245. Technical interventions (D62, D69).**
1. **API additions:**
   - `GET interventions/{id}`;
   - `scope=to_decide|mine` and paging in SQL;
   - the report's subject (church or district) and period, `decided_by`, `decision_note`, `grant_hours`, the number of views and the last view on each answer;
   - `GET interventions/{id}/views`;
   - `POST interventions/{id}/withdraw` for the requester;
   - a nightly `interventions:expire` that marks and audits expired grants.
2. **The IT admin's side, in the console:**
   - find a report by its metadata;
   - ask with a reason;
   - follow the requests;
   - open a live grant.
3. **The view is the paper view** (D9, D30). A technical problem is often in the layout itself.
   - A new `GET interventions/{id}/paper` reuses the paper builder, with members' names hidden (D69).
   - It is read-only and `no-store`, with no print, PDF or export, and the time left is shown.
4. **The recipient's side** is outside the console, because directors and officers never enter it: "Access requests" (`/access-requests`, needs `interventions.decide`).
   - It shows the requester, reason, form, place, period and reference.
   - Actions: approve for 1–72 hours (default 24), refuse with a note, or revoke a live grant.
   - It is reached from the notification and from a card on My Reports when requests wait.
5. **Notifications open the right place (G9):** a request opens the decision, and a decision opens the requester's request.

**L246. Accounts in the console.**
1. **Screens:** users are split into a list, a person and a new-account screen.
   - The list has a pager, filters, last sign-in and last activity (the newest token use).
2. **D25's cascade, everywhere:** one `CascadePicker`.
   - The steps are role, then zone or station, then that zone's districts, then that district's churches, and only the steps the role needs.
   - It is a searchable list, shown as a sheet on phones.
   - It is used on new account, change posting, teams, the transfer tool and self-registration.
   - `GET admin/users/form-options` says which steps and positions each role needs.
3. **Church treasurers and assistants** (D63) can be created.
4. **Suspend** is a new state, distinct from deactivate.
   - It runs until a date, with a reason.
   - Sign-in answers `account_suspended`.
   - All devices are signed out and the phone's local data is wiped, as L207 does for deactivation. The dialog warns that reports not yet sent from that phone are lost.
   - An hourly task lifts suspensions that have ended.
5. **Roles follow postings.** A pastor's or zone leader's role changes with the posting (transfer tool). Department and assistant roles change in Teams. Every grant and removal is audited (L243).
6. **The person's security panel:** lockout state with unlock, devices with "sign out everywhere", the second step's state with reset (L241), and recent sign-ins.
7. **Smaller fixes:**
   - Teams uses the user picker instead of typed ids, and departments can be renamed.
   - Approvals ask for a reason on reject.
   - A posting change shows D31's warning and asks for confirmation.
   - `user.update` audits before and after values, and an email change tells the old address (G14).

**L247. Postings and edit requests.**
1. **Postings** (`/admin/postings`):
   - "To fix" shows every post with no holder or more than one. A deactivated or suspended holder counts as vacant (G10).
   - "All postings" has filters.
   - The transfer dialog ends a posting on a date, starts the next one, and hands over drafts and pending edit requests. It uses the cascade and D31's warning.
2. **Edit requests** (`/admin/edit-requests`):
   - pending, granted, refused and expired, paged;
   - grant for 1–168 hours, or refuse with a note;
   - a live grant can be ended early;
   - the answer shows who decided and the note;
   - a new request notifies the IT admins.
   - Metadata only, as D35 says.

**L248. Configuration and reference data.**
1. **Reporting policies** (`/admin/reporting`): cycles, due rules, reminders and the edit window per cycle or form (D35), with a preview before saving.
   - The IT admin configures approved policy and does not set it. Every policy change must therefore name who approved it (body or officer), the reference (minute or letter number) and the date, kept in its audit entry.
2. **Departments** can be retired and restored, with a history.
3. **Settings** show each key's history: who changed it, from what, to what and when, read from the audit log.
4. **Currencies** can be edited, including decimals.
5. **"Report categories"** are the forms' department and cycle, which the builder already manages. No new list is added: the paper forms have none (Never do: invent no field).
6. **"Financial setup"** is currency and note denominations now. The fund columns come with the treasurer work in phase 11 (Q20).
7. **Reporting periods** are generated by the scheduler from the policies and have no editing screen.

**L249. Targets (G7, Q43 and L223.4).**
- The table stays, because the church tithe form prefills its quarterly target from it.
- The API is fixed:
  - church targets can be stored;
  - the form, field and place are checked;
  - the amount has a currency (`DECIMAL(20,4)` plus a currency) and cannot be negative;
  - changes are audited before and after.
- Setting targets is a policy, so it belongs to the officers (they keep `targets.manage`). The IT admin does not set them.
- The screen is built in phase 11 inside the Executive Treasurer's workspace (D39). The unreachable Targets tab leaves the console.

**L250. The console is the IT admin's Home (G12).**
1. **Work queues first:**
   - registrations waiting;
   - edit requests waiting;
   - posts to fix;
   - form requests;
   - interventions waiting or live;
   - backups failed, overdue or without a restore test for 90 days;
   - open support issues;
   - locked accounts.
2. **Then the sections:** Accounts, Postings, Edit requests, Forms, Structure, Configuration, Security, Audit, Backups, System, Support, Interventions.
3. **The IT admin's menu** becomes Home (the console), Churches, Staff and Announcements. Approvals and Backups move inside the console. This fits the phone's tab bar with no "More".
4. **Navigation and styling:**
   - Inside the console, wide screens show the sections as a side list; phones show a back link.
   - Teams, reference and system are restyled to the design system so they work at 390 px.
   - The overview shows no report content.

**L251. The security page.**
1. **Sign-in events:** failures, lockouts, new devices and second-step failures.
2. **Two warnings for unusual activity:** 20 or more failures from one address in an hour, and one account signing in from more than 3 new devices in a day.
3. **The session and second-step settings** (L238, L239).
4. **A read-only view** of roles and what each may do.
5. **Investigations** are support issues with the category "security" (L253).

**L252. System status, integrations and deployment.**
1. **`GET admin/system/status`**, from one `SystemHealth` service that phase 10 reuses. It reports:
   - the app, PHP, Laravel and database versions;
   - database size and free disk;
   - queue backlog and failed jobs;
   - each scheduled task's last run and result, from a small `scheduled_task_runs` table filled by the scheduler's success and failure hooks;
   - the last backup's state;
   - pending migrations;
   - whether mail, push, PDF, Excel and file storage are set up.
   Secrets are never shown.
2. **Mail test:** the IT admin can send a test email to their own address.
3. **Release history:** the build writes a release file (version, commit, date), the deploy script appends it to the release history, and the page shows it.
4. **Staging** is documented in `docs/deployment.md` as a second subdomain with its own database. It is not built.
5. **SMS** is listed as future work (D14).

**L253. The support log.**
1. **A `support_issues` list** under a new `support.manage` permission (IT admin):
   - the person reporting and the account concerned;
   - the category: sign-in, submission, upload, offline sync, security or other;
   - the state: open, in progress, escalated to the system owners, or resolved;
   - the resolution, and dates.
2. **No report content in issues.** The form warns: "Do not copy report figures or members' names here."
3. **Help for sign-in problems:** the account's security panel (L246.6) next to the issue.

**L254. Store rules: privacy notice and account deletion (Q38).**
1. **Privacy policy:**
   - Its text is a setting, with a public page and a link on the sign-in screen and in Profile.
   - The owner supplies the approved text: the Lead does not write legal text (D47).
   - Until then the page says "The privacy notice will be published here."
2. **Deleting an account:**
   - Profile has "Ask to delete my account", which needs the password and a reason. It joins the console's queue.
   - The IT admin closes the account: it is deactivated, and the person's name, email and phone are replaced, so they can no longer be identified.
   - Their reports, sign-offs and church records stay, as the law and D29 allow, under "Former user #id".
   - The request and the closing are audited.
   - A privileged account is closed by a system owner (L241).

**L255. Help contact (part of Q50).**
- The support contact (name, phone, email) is a setting, shown on the sign-in screen's help link and in Profile.
- The pilot zone, the Luganda user guide and the videos are the owner's launch plan, not code. They are listed in section 6.

**L256. The contract as written (7ee75e9): the backend's points, settled.**
1. `client` and `device_id` are optional on sign-in.
   - Without `client`, the session is treated as `web`, the strictest class.
   - Without `device_id`, every sign-in counts as a new device.
   - The app always sends both.
2. Phone sessions last 30 days at most and have no idle limit until the app lock exists (L237.2).
3. The "rough place" of a device is its browser or device label and a shortened IP address. No location database is added.
4. The officers' "Account changes by the IT admin" feed is guarded by a new permission, `account_changes.view`, held by the three officers.
5. Officer assistants and people with a delegation (D67) read reports. They count as content accounts and get L241.2's notices.
6. The IT admin may still sign out and unlock a privileged account.
   - Both protect the account and open nothing.
   - Both are audited and tell the holder.
7. `users:privileged` runs where a shell exists (cPanel Terminal, or a one-off cron line) and takes `--by`, the operator's name. `docs/deployment.md` explains both. Phase 10's portal replaces it.
8. **Changed from the contract.** `user.update` records name, email and phone as "changed" only, with no old or new value. Other fields keep before and after.
   - Reason: the audit log is never edited, so values kept there would outlive an account closed under L254.
   - The old email address is still told of the change (G14).
9. A deletion request can be refused, with a reason. One case is a pastor still holding a posting, who hands over first. The person is told (`account_deletion_decided`).
10. The intervention paper view leaves out the QR and the verify code. Either would let the view be opened again outside the grant.
11. `intervention_decided` is also sent when a grant is revoked.
12. Plaintext backups made before phase 9 answer `409 backup_not_encrypted` on download.
    - No code deletes them, because deleting is destructive. The normal retention sweep removes them in time.
    - The ones on the development machine are left alone.
13. Restore tests are recorded by the system owners (`system.portal`), who hold the key.
14. **Redacted audit fields** come back as `null`, and the hidden keys are listed in `redacted`. The app shows "(note hidden)" in the user's language.
15. Every route that writes a reporting policy requires the approval reference (by, reference, date). That includes the `PUT /admin/settings` shortcuts and the builder's `due_offset_days`. The reference is also stored on the policy row.
16. **Retiring departments.** A department cannot be retired while it has members, or while it owns or receives a form that can still be filled. The officers' offices cannot be retired at all.
17. Unsetting the only default currency answers `422 default_currency_required`.
18. The email sign-in code is sent at once, not through the queue, because the queue drains only once a minute.
19. System status is read with `settings.manage`. Phase 10's portal has its own.

### L257 After the security core (part 2)

1. **Dependency advisories.** On 2026-12-28 `composer audit` reported four advisories in libraries that other packages pull in:
   - `egulias/email-validator` 4.0.5: two high. Fixed in 4.0.7.
   - `league/commonmark` 2.11.1: medium. Fixed in 2.12.0.
   - `masterminds/html5` 2.13.0: medium. Fixed in 2.14.0.

   They are updated with `composer update` named to these three packages only, so nothing else moves. These are patch and minor updates of libraries already in the tree, so no size question arises. The email and PDF tests are run after the update.
2. **The sign-in tables have no global scope and no soft deletes.** These are `login_challenges`, `sign_in_devices` and `sign_in_locks`. This is accepted as an exception to the tenant and soft-delete rules, for three reasons:
   - they are read before the person, and so the conference, is known;
   - they hold only hashes;
   - pruning must remove spent secrets for good.

   They keep `conference_id`. `DATABASE_SCHEMA.md` records the exception.
3. **Which locks a password change clears.** A person's own password change or email reset clears the sign-in lock only. The second-step lock stays, so a reset cannot be used to keep guessing codes. The IT admin's reset clears both. Accepted.
4. **When a lock doubles.** It doubles when it starts within 24 hours of the end of the one before. Accepted.
5. **Timestamps rewritten on update.** On MariaDB with `explicit_defaults_for_timestamp` off, the first NOT NULL timestamp of a table gets `ON UPDATE CURRENT_TIMESTAMP`. So any update, a soft delete included, would rewrite these four columns:
   - `submission_signoffs.signed_at`
   - `submission_receipts.received_at`
   - `form_version_approvals.decided_at`
   - `revoked_tokens.revoked_at`

   This breaks the sign-off record. The fix comes now, in part 3:
   - a new migration gives these columns an explicit definition with no `ON UPDATE`;
   - a guard test checks `information_schema` and fails if any column other than `updated_at` has `ON UPDATE`;
   - a test soft-deletes a sign-off and checks that `signed_at` is unchanged.

   The production server's MariaDB version is not known yet. The fix is correct on every version, and `docs/deployment.md` names the setting.
6. **The `roles` setting type.** The settings screen renders the new type `roles` (`security.second_step_extra_roles`) as a multi-select of its `options`. This is in frontend part 6.
7. **Real-API end-to-end runs.** These need a second-step fixture: on the scratch database only, the e2e accounts are enrolled with a fixed test secret. The secret never reaches `cuc_v3` or a seeder that production runs.

### L258 After the intervention screens (frontend part 4)

1. **When the Access requests card shows.** The card on My Reports and the officer Home shows while any request is waiting, and also while any grant on the person's reports is live. Without this, the only way to revoke a live grant would be an old notification. The card names the count of each.
2. **The lock message on the locking failure.** When a failed code answers with `locked_until`, the sign-in screen shows the lock message on that failure, not on the next try. It does not show the tries left.
3. **The API sends what the screens read.** The intervention object carries:
   - `submission.subject`, `zone` and `district`;
   - `views`;
   - `can {approve, refuse, revoke, withdraw, open}`.

   In `GET /admin/report-index`, `period` and `subject` stay plain strings. Backend part 4 builds to this.

### L259 After the account screens (frontend part 5)

1. **Posting warnings are confirmed before saving.**
   - Two routes now work like `POST /admin/postings`: `POST /admin/users` and `POST /admin/users/{id}/posting`. Each takes `acknowledge_warnings`. Without it, a post that breaks the usual pattern answers `409 posting_warnings {warnings}`, and nothing is saved.
   - The app shows the warnings and sends the request again with the flag once the person confirms.
   - Reason: transfer and assign already work this way. One rule for every posting route means that no warning can be passed by without anyone seeing it.
2. **Where the remaining screens go.**
   - Renaming departments (L246.7) and retiring them (L248) go in frontend part 6.
   - The account-deletion screens (L254.2) also go in part 6.
   - Self-registration keeps the directory reads it uses now, and reuses only the `CascadePicker` component, with a fixed list of roles. `GET /admin/users/form-options` stays behind `users.manage`, because it is a list for the admin.
3. **Shapes settled.**
   - `posting.target` in `GET /staff/account-changes` is always an object, `{type, id, name}`, where `type` is `zone`, `district`, `church` or `department`. It is never a string.
   - "To fix" rows always carry `postings`, as an empty array when there are none.
   - `GET /admin/postings` rows keep the shape that `PostingAdminController` gives today, and the contract writes it down.
4. **Reactivate works only from `deactivated`.** A suspended account answers `409 invalid_status {status}`, and the only way out is `unsuspend`.
   - Reason: one way out of each state means that lifting a suspension always records the end of the suspension and its reason.
   - This changes the contract's G4 line, which also allowed reactivating from `suspended`.

### L260 After the no-content rule and the interventions API (backend parts 3 and 4)

1. **`nette/utils` 4.1.6 → 4.1.7** (GHSA-hccp-p4jh-xqp3, low severity, a slowdown). It is updated on its own, as in L257.1: a patch update of a library already in the tree, which reaches production through `league/commonmark`.
2. **Retention never deletes plaintext backups.** This replaces L256.12's "the sweep removes them in time". No code ever deletes a backup with `encrypted: false`, and removing those is the owners' choice.
   - Production goes live after phase 9, so none will exist there. The only copies are on the development machine.
3. **`AuditLog` has no global scope.** Every reader adds the conference itself, for two reasons:
   - the tenancy trait would fill in a conference on system-wide entries as they are written;
   - the audit log is never edited.

   The reviewers check every reader of `audit_logs` for that filter.
4. **System owners do not get `users.manage`.** Until phase 10's portal, they manage privileged accounts through `users:privileged`.
5. **What `users:privileged` refuses:**
   - `not_privileged` (except `post`);
   - `last_system_owner`, which stops anyone deactivating the last system owner who can sign in;
   - `email_taken`;
   - `ambiguous_target`.
6. **Seeders write no role audit entries**, and `seeder` is not a `via` value.
7. **The intervention status filters.** `status=approved` lists only live grants. `status=expired` also takes in approved grants past their end.
8. **The intervention paper view hides members' names only (D69).** Staff names (the sender, the sign-offs) still show, as in the JSON view.
9. **The audit `from` and `to` filters** are conference calendar days, and both are included.

### L261 After the console and configuration screens (frontend part 6)

1. **The approval on the settings shortcuts is one field:** `approval: {by, reference, on}`. It is the same object as on `PUT /admin/reporting-policies` (L256.15). The contract names it on every route that writes policy.
2. **The send gate's monthly forms are policy.** `send_gate_monthly_forms` decides which monthly reports must be in before a quarterly report can be sent.
   - It is edited on the reporting screen with the other policy keys, and it needs the same approval.
   - Reason: the setting changes what every pastor must send, so it is the officers' decision, as due rules are.
3. **Recording restore tests in the app.**
   - The Backups screen gets "Record a restore test" (`POST /backups/{id}/restore-tests`), shown only with `system.portal`. The IT admin reads the tests but does not record them.
   - Reason: the 90-day warning (L242) cannot be cleared without a way to record a test, and phase 10 is a phase away.
4. **`GET /admin/overview` drops three fields.**
   - `attention.returned_open` is report content (L250.4).
   - `duplicate_pastor_districts` and `pending_approvals` are replaced by the work queues.

   The contract lists all three as removed.

### L262 After the app review (technical-reviewer, 2026-12-29)

There were no blockers. These are the decisions on what the review found.
1. **Restore tests can be recorded (major).** System owners hold `system.portal`, but not `backups.manage`. So the "Record a restore test" button of L261.3 showed for no real account.
   - `GET /backups`, `GET /backups/{id}` and `GET /backups/{id}/download` accept `backups.manage` OR `system.portal`.
   - Downloading is safe for both: the file is sealed, and only the owners hold the key.
   - The app opens Backups, and its console link, for either permission.
   - The IT admin still records no test.
2. **Fixed in the app:**
   - the missing key `admin.posting_moved`;
   - "Email me a code" now removes local data when the account is suspended or deactivated, as the other sign-in steps do;
   - the missing cache refreshes (console counts, devices, department and settings history);
   - stations are marked in the cascade (D38);
   - the second-step nits: tries at zero go back to sign-in, the email code button is off after `method_unavailable`, and the temporary-password message is in the person's language;
   - the withdraw spinner shows on its own card;
   - the holder search waits for typing to pause;
   - the system-status keys get their own namespace.
3. **Which sign-out notice shows.** `401 session_expired` gains `details {reason: idle|absolute}`.
   - The app shows "after a time without use" only for `idle`.
   - For `absolute`, or with no reason, it shows "Your session ended. Please sign in again."
4. **The users list filters by zone.** `GET /admin/users` takes `zone`. It lists the accounts posted to that zone, or to any district or church in it.
5. **Posting actions follow `can`.** `GET /admin/postings` rows carry `can {end, transfer}`, so the IT admin is not offered actions on an officer's posting that the server would refuse. Choosing the new holder with `UserPicker` in a transfer is right: that step picks a person, not a place.
6. **The Teams delegations tab:**
   - districts are picked with the cascade, not chips;
   - the form comes from a list of forms;
   - the expiry uses the date picker;
   - "today" is the conference's date (D82), not UTC.
7. **The e2e step memory keeps one file per account,** written atomically. Parallel workers cannot lose an update.
8. **The fixture's guard (`tools/e2e-enrol-second-step.php`)**:
   - it reads the database name from the live connection;
   - it refuses when `DB_URL` is set.

   It was tested against `cuc_v3`, `cuc_v3_demo` and a `DB_URL` pointing at `cuc_v3`, and refused all three.

### L263 After API parts 5 and 6

1. **System owners see `queues.backups` on the overview.** They are the ones who clear `restore_test_due`, because they hold the key and record the test (L262.1). A system owner's console shows the backups queue, and the queue links to Backups.
2. **The answers of the posting routes carry `can {end, transfer}`.** These routes are create, end, transfer and assign, and the answers use the same rule as the lists. The app can then update a row from the answer without reading the list again.
3. **`can` on "To fix" rows is set per posting.** It sits on each entry of a row's `postings`, not on the row. A vacant or over-filled row can hold several postings, each with its own answer.
4. **Where the API's shapes differ from the app's mocks, the API's shape stands.** The app's mocks are brought into line:
   - deletion close and refuse answer `{ok: true}`;
   - `GET /me/deletion-request` adds `decided_at` and `note`;
   - `current_password_wrong` has `details {field}`;
   - department rows add `sort`, and POST and PUT answer the full row;
   - `GET /privacy` gives `lg: null` when there is no Luganda text, and the app then shows the English text;
   - the users list's `zone` means a current posting.

### L264 After API part 7

1. **When `OWNER_ALERT_EMAILS` is empty,** a backup failure or a support escalation is emailed to the system owners' own accounts: approved, active accounts with the `system_owner` role. If there are none, the alert goes to the IT admins.
   - Whatever the fallback, the issue is still marked escalated.
   - Console → System status warns that "Owner alert emails are not set".
   - Reason: an escalation that reaches no one looks handled when it is not.
2. **The production env template** (`deploy/.env.production.example`) gains `BACKUP_PUBLIC_KEY`, `OWNER_ALERT_EMAILS` and `CUC_APP_VERSION`, each with a comment.
   - Reason: `post-deploy.sh` makes `.env` from that template. Without the key there, a new server would refuse every backup.
3. **The runbooks:**
   - `docs/backup-restore.md` is rewritten for sealed backups. It covers the key pair, decryption, the restore test every 90 days, and a real restore.
   - `docs/deployment.md` now lists the daily schedule, the new `.env` keys, the release history and the phase 9 checks.

### L265 After the API review (technical-reviewer, 2026-12-29)

The review found 2 major and 14 minor findings. These are the decisions on each.

1. **Publishing a form needs the policy approval when its due rule changes (major; follows L256.15).** `POST /design/forms/{key}/publish` answers `422 policy_approval_required` when two things are true:
   - the version's due rule differs from the rule in force;
   - no `approval {by, reference, on}` is sent.

   The approval is stored on the policy row and in its audit entry. The version's own approval (L148) records the form's content, not a change of due date for every reporter. The builder's publish dialog asks for the approval when the API says it is needed.
2. **An officer assistant's seat and a delegation take effect only when the officer named in them confirms (major).**
   - An officer assistant reads every report, and a delegation opens a district's reports. So an IT admin alone must not be able to create a key to report content (L241, D62).
   - D67 already says a delegation is granted "when an officer asks". Under this rule the asking is done by that officer in the app, instead of being typed by the IT admin.
   - The IT admin still prepares the seat or the delegation. It stays `pending` and grants nothing: the assistant role already fails closed without a live seat. The named officer is told, and confirms or declines it in the app.
   - A request still pending after 7 days lapses.
   - Confirmed seats and delegations appear in the officers' "Account changes" feed, and the holder is told (L241.2).
   - Each step is audited.
3. **A session's `client` is taken on trust until the app lock (L256.2).** A browser that claims to be the phone app gets the phone's session class: 30 days, with no idle limit. The second step still guards every sign-in. The contract names this as a known limit, and a test pins the behaviour. The app lock (L237.2) closes the gap.
4. **Fixed in the API:**
   - the development backup key is used only when `APP_ENV` is `local` or `testing`;
   - an intervention on a draft is refused (`422`);
   - every reader of `audit_logs` filters by conference, including `viewsOf` and `givingReadSince`;
   - the N+1 queries on the users list, the posting rights and the account-changes feed;
   - an index on `audit_logs (subject_type, subject_id)`;
   - code checks made inside a session (start, regenerate, disable) count towards the second-step lock;
   - the two races: deciding an intervention, and claiming a challenge before a recovery code is spent;
   - the mysqldump options file is created private before anything is written, and the password is quoted;
   - the entries of the account-close cascade name the person who closed the account;
   - Pint on `tests/Pest.php`.
5. **What L260.2 covers.** "Never delete plaintext backups" is about backup files. A failed run's row has no file, and retention may soft-delete it after 90 days, as built.
6. **`users:privileged email {user} --to=`.** This adds the missing way to change a privileged account's email address. It calls `SecondStep::emailChangedByOther`, which tells the old address and sets the 72-hour block.
7. **Tests added for:**
   - the enrolment state, with every route called;
   - a spoofed `client`;
   - publishing without the approval;
   - an intervention on a draft;
   - the officer's confirmation of seats and delegations, and their place in the feed.
8. **Approving a registration is announced like any account the IT admin opens (the re-review's N1, major).**
   - The reviewer found that `ApprovalService::approve` activated the claimed posting, granted its role and told nobody. So an IT admin could register an account under a mailbox they control, approve it, and read a district's reports and giving.
   - D37 says the IT admin approves every account except treasurers, so the approval stays theirs. The fix is the one L241.2 already applies when the IT admin creates or posts a content account: nothing is opened in silence.
     - An approval goes onto the officers' "Account changes" feed as `registration_approved`, with the posting.
     - The zone-leadership posting's notice is turned on.
     - The district pastor and the associates of the district are told in the app when an account is approved into their district. They know their colleagues, and an unknown name reaches the officers at once.
   - A confirmation step before access, like the one for treasurers (D37) and seats (L265.2), would change who approves pastors. That is the owner's choice. It is listed for the owner, with the same question for an account the IT admin creates or posts.
9. **Minor findings of the re-review.**
   - A publish sending `approval: {}` answers `422`, not `500`.
   - Publishing writes a form-level due rule only when `FormImpact::dueRule()` says it changes, reusing that result. It never writes over an existing row's approval.
   - `GET /me/confirmations` writes nothing. It leaves out pending rows that are past their 7 days, and lapsing stays with the hourly command and the answer routes.
   - A delegation lapses by the conference's date (`ConferenceClock::today()`), not by UTC.
   - Two doc comments are moved back above their functions.
   - `GET /staff/account-changes` returns `confirmed_by`, so the officers see which officer confirmed.
10. **The same rule for auditors (phase 11).** An auditor assignment made by the IT admin opens giving by name, so it waits for the Executive Treasurer's confirmation, as seats do here (`docs/p11/DESIGN.md` L310.2).
11. **A second person confirms a posting that reads giving by name (D95, the owner's answer to the question of 8).** The IT admin may prepare such a posting, but it grants nothing until someone else confirms it. Removing access never waits.
   - **The postings it covers:** district pastor, associate pastor, church treasurer and assistant treasurer (D2, D24). This applies whenever the IT admin:
     - approves a registration (D37);
     - opens an account with one of these postings;
     - adds a posting;
     - transfers a posting to another district or church.
   - **Covered elsewhere:** officer accounts are made only by the system owners (L241). Officer assistants and delegations wait for their officer (2 above). Auditors wait for the Executive Treasurer (10 above). A treasurer's registration is already approved by the district's pastor or associate (D37), so that approval is the second person.
   - **Who confirms:**
     - A district pastor's posting: any of the three officers.
       - Pastors are appointed by the conference, and the officers know those appointments.
       - The officers already read giving by name (D2), so confirming shows them nothing new.
     - An associate pastor's posting: the district's pastor or any officer. When the district has no active pastor, any officer.
     - A church treasurer's or assistant treasurer's posting: the district pastor or an associate of that church's district, as D37 has them approve treasurer registrations. When the district has no active pastor or associate, any officer.
     - The confirmer must hold an active posting or office, and must not be:
       - the person who prepared the posting;
       - the account that would hold it.
     - The first answer stands; the others who could have confirmed are told it was decided.
   - **Waiting:**
     - The posting is `awaiting_confirmation`. It is not active, gives no role or scope, and the person is not counted as the district's pastor or the church's treasurer.
     - An account whose only posting is waiting can sign in, change its temporary password and enrol the second step. Its Home says who it is waiting for, and nothing else opens.
     - A registration is still "approved" by the IT admin under D37: the account is approved and its posting waits.
   - **Transfers:**
     - The old posting stays active until the new one is confirmed, then ends that day.
     - If the new posting is declined or lapses, the old one carries on. A pastor is never left with no access while the officers decide.
     - Ending a posting, suspending or deactivating an account stays immediate.
   - **Lapse, withdraw and decline:**
     - A waiting posting lapses after 7 days, as the seats in 2 above.
     - The IT admin can withdraw it before then, and prepare it again later.
     - A decline takes an optional reason, as for seats.
   - **Notices:**
     - The confirmers are told in the app, and the posting is on their "Waiting for your confirmation" card. Officers already have the card; pastors and associates now get it on their Home, next to the treasurer approvals.
     - The holder is told when the posting is confirmed (L241.2).
     - The confirmed posting goes onto the officers' "Account changes" feed with `confirmed_by`, replacing the `registration_approved` entry of 8 above for these postings.
     - Every step is audited: prepare, confirm, decline, withdraw and lapse.
   - **Unchanged:** active postings are not touched, and seeders and console commands keep opening postings directly (they are not the IT admin's routes).

## 4. Work order

The work is done in parts, each with its Pest files, Vitest and screens, and a pull request every five commits (D88).

1. **Contract (backend):** the phase 9 section of `API_CONTRACT.md`, covering L238–L255. The frontend builds against it.
2. **Security core:** the second step (API and app sign-in, enrolment, Profile), sessions and devices, sign-in audit and lockouts, headers, the breached-password check.
3. **No-content:** encrypted daily backups with status, the privileged-account guard and notices, audit scope and redaction, the route sweep.
4. **Interventions:** API additions, the IT admin's screens, the paper view, the recipients' Access requests.
5. **Accounts and postings:** users screens with the cascade, suspend, security panel; postings; edit requests.
6. **Console and configuration:** the console Home and menu, reporting policies, departments, settings history, currencies, targets API, privacy and deletion, help contact.
7. **Operations:** security page, audit page, system status, integrations and mail test, releases, support log.
8. **Proof:** two independent reviews, a real-API check, screenshots at 1440 px and 390 px in light and dark, status, and the final PR.

## 5. Tests the acceptance needs

- **No report content for the admin:**
  - the route sweep of L244;
  - the backup file holds no readable sentinel;
  - the privileged-account guard;
  - the audit redaction.
- **Every intervention is logged:**
  - request, approve, refuse, revoke, withdraw, view and expire, each with its entry;
  - no answers in any entry;
  - refused after revoke or expiry;
  - names hidden in the paper view.
- **The second step:**
  - **Required roles:** a matrix of every required role (owner, IT admin, the three officers, district pastor, associate, treasurer) showing that the password alone gives no token.
  - **Enrolment:** a route sweep in the enrolment state.
  - **Codes:** wrong code, reused step, expired challenge, lockout; a recovery code works once; the email fallback and its 72-hour block.
  - **Who it applies to:** an optional role signs in without it, and the extra-roles setting adds one.
  - **The order with D76.**
  - **The RFC 6238 and RFC 4648 vectors.**
- **Sessions:** idle and absolute limits per class, device list and sign-out, the new-device alert.
- **The app:** Vitest for the cascade, the sign-in steps and the console queues; e2e with mocks for every new screen; a real-API run of sign-in with the second step.

## 6. For the owner

- **Libraries:**
  - `expo-local-authentication`, for the app lock (L237.2). Its size will be measured and reported before anything is added.
  - Passkeys wait for a 1.0 release (L237.1).
- **Hosting:** who holds the cPanel and database passwords. The recommendation is the system owners (L242.6).
- **Backups:** the system owners' backup key pair has to be made. `php artisan backup:keypair` prints the public key for `.env`; the private key is kept offline by the owners. The owner alert email addresses (`OWNER_ALERT_EMAILS`) are also needed.
- **Text and launch:** the privacy notice text (L254), the help contact (L255), and the launch plan (Q50: pilot zone, Luganda user guide, videos).
