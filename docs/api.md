# CUC Reporting API

Base URL `/api/v1`. Auth: Sanctum bearer token. Errors: `{ "error": { "code", "message", "details" } }`.
Submission `status` is `draft` | `submitted` | `returned`. `display_status` is the viewer-facing state:
`returned` | `submitted` | `late` (submitted after the due date) | `overdue` (not submitted, past due) |
`due_soon` (not submitted, due within 3 days) | `draft` | `not_started` (no row exists).

## Submissions

### `GET /submissions`
Scoped list (data scope per role, build prompt 11.2). Query filters: `form` (key), `period` (id),
`year`, `zone` (id), `district` (id), `status`, `late` (bool). Paginated 25.

```json
{ "data": [{ "id": 12, "reference_no": "CUC-2026-Q1-DISTRICT-0001",
  "form": {"key": "sabbath_school_q", "title": "Sabbath School Quarterly Report"},
  "period": {"id": 5, "label": "Q1 2026", "due_on": "2026-04-15"},
  "district": "Makerere", "zone": "Central Kampala Zone", "status": "submitted",
  "display_status": "late", "is_late": true, "completeness_pct": 100,
  "submitted_at": "2026-04-20T09:00:00+00:00", "received_at": null,
  "pastors": [{"name": "J. Pastor", "phone": "+2567…", "email": "p@cuc.org"}] }],
  "meta": {"current_page": 1, "last_page": 1, "per_page": 25, "total": 1} }
```
`pastors` appears only for viewers with `reports.view.all` or `reports.view.owned_forms`.

### `GET /submissions/{id}` · `PUT /submissions/{id}` · `POST /submissions/{id}/submit`
Show (with `answers` + `definition`), autosave draft, submit
`{acknowledged_warnings?, warning_notes?}`. Save/submit require fill rights on the subject
(own district posting or live delegation), not just view.

Save body: `{answers, na_flags?, changed_paths?, base_version?}`.
- Without `changed_paths`: full-replace (the payload is the whole answers document).
- With `changed_paths` (dot paths like `a.a1`, `stats.church_12.4a`, `media.0.organisation`):
  only those paths are taken from `answers` and written onto the stored answers — the basis
  of the shared district draft (two authors editing different fields don't clobber each
  other) and of R4 offline sync. One `draft_field_edits` row is recorded per path.
  A listed path **absent** from `answers` removes that node — that is how a repeating_table
  row is deleted (paths address the stored positional row index, `media.0` = first row).
- `base_version`: the `answers_version` the editor started from (echoed back; reserved for
  the R4 conflict UI — the server does not reject on mismatch, last write wins per path).
Response: `{submission}` with full `answers` and `answers_version` — the server's
recalculated values are authoritative.

### `POST /submissions/{id}/preview`
No state change. Returns what submit checks:
```json
{ "answers": {…}, "completeness": {"pct": 96.5, "missing": ["a.a4"]},
  "violations": [{"id": "ss-j4", "severity": "error", "message": "…", "row": null}] }
```

### `POST /submissions/{id}/return` — `{note}` (required)
Permission `reports.return`; departmental directors only for forms their department owns.
submitted → returned, opens a `corrections` row, lifts carry-forward locks, notifies the
submitter and the subject's reporters.

### `POST /submissions/{id}/received`
Permission `reports.mark_received`. Only when submitted; sets `received_at`/`received_by`.

### `POST /submissions/{id}/reopen` — `{note?}`
Permission `reports.reopen` (admin). submitted → draft, clears `received_*`, audit-logged.

### `GET /submissions/{id}/revisions`
```json
{ "data": [{"version": 2, "action": "return", "actor": {"id": 4, "name": "E. Secretary"},
  "note": "Fix section b.", "created_at": "…"}] }
```
Actions: `submit`, `resubmit`, `return`, `received`, `reopen`.

### `GET /submissions/mine`
The caller's own submissions (legacy list for the My Data screen), newest first.

## `GET /my/forms`
Everything the caller can fill now: per fillable form the started periods (newest first, max 4),
sorted returned → overdue → due_soon → draft → not_started → submitted.
```json
{ "data": [{"form": {"key": "sabbath_school_q", "title": "…"},
  "period": {"id": 5, "label": "Q1 2026", "due_on": "2026-04-15"},
  "submission_id": 12, "display_status": "returned", "completeness_pct": 61.5}] }
```

## `GET /dashboard`
```json
{ "role_view": "district|zone|conference|department|delegated",
  "period_summaries": [{"form_key", "form_title", "period_label", "due_on",
    "expected", "submitted", "late", "overdue"}],
  "kpis": [{"key": "membership|baptisms_ytd|tithe_received_quarter",
    "label": "…", "value": 170, "previous": 150, "unit": "UGX|null"}],
  "districts": [{"id", "name", "submitted", "expected", "overdue"}],
  "peers": [{"district": "Wakiso", "membership": 210}] }
```
`districts` on zone/conference views; `peers` on the district view. KPI sources (metrics table
`_totals` rows): membership `stats.6`, baptisms `stats.4a` (calendar year), tithe
`tithe.total_received` on church_tithe_q's current quarter. `previous` is the previous period
of the same cadence.

## Notifications (own inbox only)
- `GET /notifications?unread_only=1` — paginated, newest first.
- `GET /notifications/unread-count` → `{"unread": 3}`
- `POST /notifications/{id}/read`, `POST /notifications/read-all`

Types: `registration_pending`, `posting_conflict`, `account_approved`, `account_rejected`,
`report_submitted`, `report_returned`, `report_resubmitted`, `report_overdue`.
`data` carries `submission_id` and, for `report_overdue`, a dedupe `key` plus `pastors`
contacts on officer/department copies.

## Churches
- `GET /churches?district=&active=` — pastors see their district by default;
  `users.update`/`reports.view.all` may filter by district.
- `POST /churches` `{district_id, name, type: organised|company|branch, active?, sort?}` → 201.
- `PUT /churches/{id}` `{name?, type?, active?, sort?}`.

Writers: pastors only for their posted district; `users.update` for any district (register
correction). `church_name_taken` (422) when the name repeats in one district.

## Push devices

### `POST /devices`
Register a push token. Body `{token, platform: ios|android|web, endpoint?, keys?}`.
For `platform: web` the subscription `endpoint` is the unique token and `keys` is
`{p256dh, auth}` from `PushSubscription.toJSON()`. Response 201 `{device:{id,platform}}`.

### `DELETE /devices/{id}`
Removes the device (own devices only; others → 404).

### `GET /push/config`
`{web_push: {enabled, vapid_public_key}}`. `enabled` is false when the gmp
extension or the VAPID keys are missing — the client then skips Web Push
registration and relies on the in-app inbox.
