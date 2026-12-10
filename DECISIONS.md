# Decisions

## R2 form decisions

- **`monthly_sum(field_key)`** is the cross-form function for quarterly-vs-monthly
  comparisons (church_tithe_q vs district_monthly Section E). It sums the metric
  `field_key` over the subject's submitted `district_monthly` reports whose months
  fall inside the quarterly period. Null when there are none, so checks written as
  `x != monthly_sum(...)` never fire on missing data. Implemented in both the PHP
  and TypeScript evaluators, documented in docs/formula-spec.md and covered by
  shared vectors.
- **No `offset()` function** was added: `prev()` already reads the same field in
  the previous period's submission, which covers "Previous Quarter Total
  Received" (implemented as a `carry_forward` column with `carry_from`, which is
  also how the read-only lock is enforced).
- **Blocks layout (stewardship_q scope switch, spec 9.6):** a `blocks` section
  holds `block_sections` (the mini-form) and `block_checks`. Answers store one
  entry per church (`church_<id>`) plus a `_district` block; `_meta.scope`
  (`per_church`|`district`) records the check boxes. Both modes' entries are kept
  in the stored answers; `Blocks::activeKeys` decides which blocks count for
  completeness, checks, recalculation and metrics. Church blocks carry
  `church_id` on their metrics; the `_district` block sums to the district.
- **`derive_rows`** on a repeating_table makes its rows mirror a source table
  positionally (land_q Section B mirrors Section A). Copied columns are
  server-owned (`read_only`); the rest are reporter input. Blank derived rows are
  kept (not dropped like ordinary repeating rows) so positions stay aligned.
- **`default_expr`** fields (land_q Section F, development_h congregations) are
  editable computed values: recomputed while blank, left alone once typed.
- **`review_panel: true`** sections (land_q "FOR CUC OFFICE USE") are dropped
  from fill payloads in `sanitise`, excluded from completeness and metrics. The
  reviewer UI itself is R3.
- **`visible_to`** per section is data only in R2 (district_monthly section
  sharing rules, spec §10); enforcement is R3.
- **church_tithe_q targets**: `quarterly_target` uses `prefill: "target"`, which
  reads the `targets` table per church row (per year + quarter, falling back to a
  year-wide target). Optional field; typed when no target is set.
- **womens_ministries_q** is one row per zone submission (the departmental
  assembly of the five zone rows into the paper table is a read-side concern);
  modelled as scalar fields.
- **youth_q numbering**: the quarterly items are renumbered 1..n per the build
  prompt's note (the source's "quarterly items printed as 3rd/4th" become 1 and
  2); item 3 (membership matrix) and item 4 (investitures held + persons) keep
  their printed numbers in labels.

## R3a workflow & scope decisions

- **`display_status` order** (ReportScope::displayStatus): returned > submitted/late
  > overdue > due_soon (due within 3 days) > draft > not_started. `late` only
  decorates submitted reports; an unsubmitted past-due draft is `overdue`.
- **Fill ≠ view**: `save`/`submit`/`draft` require `ReportScope::canFill*`
  (active posting, zone leadership or live delegation), while `show`/`preview`/
  `revisions`/`index` require `canView`. Officers can read everything but cannot
  type into a district's report.
- **Delegations as fill grants**: a live (non-revoked, non-expired) delegation is
  itself the right to fill — `subjectFor` resolves a delegated district/zone when
  the user has no posting/leadership. Delegated users hold no `reports.*`
  permissions by design.
- **Departmental return** is restricted to forms whose `department_id` matches a
  `department_users` row of the director; officers/admin (`reports.view.all`)
  return any form.
- **`received` writes a revision too** (`action: 'received'`) even though the
  status stays `submitted`, so the revisions timeline shows the office receipt.
- **`reopen` clears `received_*`** — a reopened report goes back to a fresh draft
  including its receipt stamp; the audit log keeps the history.
- **Church register gate**: pastors write only their posted district's register;
  `users.update` (executive secretary, admin) is the "correct the register"
  permission, mirroring the user-directory correction right. Unique name per
  district is enforced both in code (`church_name_taken`) and by the
  `district_id,name,alive_key` unique index.
- **Overdue sweep** (`reports:notify-overdue`, daily 07:00 Africa/Kampala) covers
  periods due within the last 60 days only, so a fresh install doesn't notify the
  whole history. Idempotency is `app_notifications.data.key` =
  `overdue:{form_key}:{period_id}:{subject_key}`; a `returned` (unresubmitted)
  report still counts as missing.
- **Dashboard `previous` cadence**: membership compares to the previous stats
  period, tithe to the previous quarterly period, baptisms YTD to the previous
  calendar year. Figures come from `metrics` `_totals` rows only
  (`stats.6`, `stats.4a`, `tithe.total_received` — see docs/api.md).
- **`NotificationService::notify`** is the single call site for user-facing
  notifications: dedupes recipients, writes the in-app row via `Notifier`, and
  holds the `dispatchPush()` hook that R4 wires to Expo push.
- **R4 exports**: one `PaperData` normalizer feeds both PDF (dompdf Blade) and Excel
  (maatwebsite view export) — no per-form templates; orientation comes from the
  definition's `print` key (`church_table` → landscape). `womens_ministries_q` has a
  dedicated assembler (five zone rows in zone sort order + totals; "(not submitted)"
  marker for missing zones) because it is zone-subject.
- **ETag poll**: `GET submissions/{id}` ETags `answers_version` + last edit id +
  status; `If-None-Match` → 304. `last_edit {user_name, at}` rides the show payload
  so the app can say "Updated by X" without a second request.
- **Offline merge**: the app's pending `changed_paths` always win locally; remote
  values merge under them on poll. Row deletions travel as paths absent from
  `answers`; `removePath` splices JS arrays and the server reindexes list arrays so
  JSON never encodes a gap as an object.
- **Attachments**: stored under `storage/app/private/attachments/` (the `local`
  disk, never public); download streams through a scope-checked route. jpeg/png/pdf,
  ≤5MB; the app compresses photos to ~1MB on-device before upload. Online-only —
  nothing is queued offline.
- **Backups**: PHP dumper is the default (iFastNet has no shell tools); mysqldump
  is used only when found on PATH. `POST /backups` runs synchronously — the
  conference database is small and the request is permission-gated to
  `backups.manage`. Retention = last 10 (`settings.backups.retention`).
- **Queue/cron**: single every-minute cron runs `schedule:run`, which drains the
  database queue via `queue:work --stop-when-empty` (iFastNet pattern — no daemon).
