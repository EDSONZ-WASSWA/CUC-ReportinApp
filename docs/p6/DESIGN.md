# Phase 6 design: pastor, associate, zone leader and station director screens

Branch `p6/district`, stacked on `p5/finish`. Requirement: `docs/AGENT_PROMPT.md` phase 6, with D3, D24, D26, D35, D37, D38, D41, D53, D65, D81 and D82. Under D89 the Lead decides every open point (L168–L181, section 9). Gap maps: the API one and the app one (Lead's scratchpad, summarised here).

## 1. What exists and what changes
Much of phase 6 exists from phases 1–5. The work is mostly:
- fixing what is wrong;
- adding ranges, grouping and the colour rule;
- giving the zone leader and station director their own views;
- one real security fix.

| Area | Exists | Phase 6 work |
|---|---|---|
| Home header | District · Zone, welcome line, quarter chip | Keep. |
| Due now | First unsent form | Replace with the reminders list (L172). |
| KPIs | 4 cards, each a different fixed range | Month / quarter / year-so-far per card, default year so far (L169). The server sends the 4th card and translated labels. |
| Line chart | 6 quarters | Range filter and earlier years (L170). |
| Submission donut | On time / late / missing; the district footer is progress bars per form | By department, no progress bars, "missing" only once past due (L171). |
| Tithe per church, membership pie | Exist | Keep. |
| Extra statistics (Q12) | None | Three cards (L168). |
| My Forms | One card per form by cycle; the phone has a cycle filter | Monthly / Quarterly / Biannual at every width, department cards with counts, the colour rule, the quarter-end marker, monthly forms under Quarterly in the quarter's last month; never hide the report that is now due (L173). |
| Filling | Phase 4–5 fill screen; a section-level church switch | Form-level switch from `entry_mode`, a church list with statuses, church rows filled automatically, the paper view by default in Preview & submit, D24 who filled, sent and when (L174). |
| Treasury sign-off | API only, no form uses it, no list | A "Waiting for your confirmation" list, paper view, Confirm or Return (L175). |
| Reports | Tabs Churches / Quarterly / History; no edit window | One list by department with a month strip and a year; Edit with time left, then "Ask to edit" (L176). |
| Zone leader | Home switch only | District / Zone switch for Home and Reports; a zone Home with per-district figures and which forms each district has sent; no filling in the zone view (L177). |
| Station director | Gets the zone view; can fill | Station view only, labelled "Station", no fill rights (L177, D38). |

## 2. Fixes found by the gap map (not decisions; they are bugs)
- **F1. Security.** `GET /districts/{id}/quarter` does not check that the caller may see that district: a pastor reads another district's report statuses. Add the `canSeeDistrict` check and a test. Sweep every `districts/{id}/…` and `churches/{id}/…` route for the same gap.
- **F2.** `GET /me/summary` counts a report sent late as still due, and `submitted_ytd` counts the user's own sends instead of the district's. Fix both, with tests.
- **F3.** `GET /churches?district=` is not scoped. It returns structure only, but scope it to what the caller may see anyway.
- **F4.** Untested blocks: a pastor's `POST /backups`, the backup download, and `POST` approve or reject on a non-treasurer registration. Add the tests.
- **F5.** API_CONTRACT.md's baseline still mentions `peers` and "max 4 periods". Correct it.

## 3. API changes (contract first)
- **`GET /dashboard`:**
  - `range=month|quarter|ytd` (default `ytd`) and `month=YYYY-MM`, alongside `period`;
  - `kpis` gains `reports_submitted`, and every KPI carries `{value, range, as_of, source_cycle}`;
  - `trend` takes `trend_range=4q|8q|year:YYYY`;
  - `submission_status.by_department[]` holds `{key, name, on_time, late, missing, not_due}`;
  - the zone view gains `tithe_by_district`, `membership_by_district` and `district_status[]` `{district, forms:[{key, title, status}]}`;
  - `extra` holds the three L168 cards;
  - labels are translated through `locale`.
- **`GET /my/forms`:** every item gains:
  - `department {key, name}` (null for officer forms);
  - `days_left`, counted in the conference timezone (D82), negative when overdue;
  - `send_open` (the send gate);
  - `quarter_end: bool`.

  The default list follows L173.
- **Submissions:** list rows gain:
  - `edit_window_ends_at`;
  - `can {edit, request_edit}`;
  - `edit_request {status, requested_at}`;
  - `sent {by, at}`;
  - `filled_by[]`.

  `GET /submissions` gains `month=YYYY-MM` (the month the period ends) and `department=`.
- **Sign-off:** `GET /sign-offs/pending` lists the sent reports of the caller's district's churches that wait for the pastor's confirmation (`requires_sign_off`, not yet confirmed, not returned). A `sign_off_waiting` notification goes to the district's pastor and associates when such a report is sent.
- **church_monthly row status:** derived on save (L174). The church-grid endpoints stay for old monthly data.
- **`/me`:** each `zone_leaderships[]` entry gains `type: zone|station`. The dashboard context gains `zone.type`.

## 4. App changes
- **Home:**
  - reminders list;
  - KPI cards with a range menu;
  - line chart with a range menu;
  - donut with department chips;
  - tithe per church, membership pie;
  - the three extra cards;
  - no form list and no progress bars.
- **My Forms:**
  - the filter control;
  - department cards (expand downwards; count = forms still to send);
  - the colour rule (pure module + Vitest);
  - the quarter-end marker;
  - the reminders panel, kept, with `ordinal()` translated.
- **Fill:**
  - a form-level "Whole district / Church by church" switch when `entry_mode` is `both`;
  - the church list with a status per church;
  - "Filled by … · Sent by … on …" in the header (D24);
  - Preview & submit opens on the paper view.
- **Sign-off:** a "Waiting for your confirmation" screen (menu entry for pastors and associates when the list is not empty), paper view, Confirm, and Return with a reason.
- **Reports:**
  - one list: month strip January to December with a year chip, default the current month;
  - grouped by department;
  - each row shows Edit with time left while the window is open, then read-only with "Ask to edit" (or "Edit asked on …");
  - an empty month says no report has been submitted yet;
  - the old tabs and `PastorReports` go.
- **Zone and station:**
  - the shell switch "My district / My zone" for a zone leader who has a district (Home and Reports follow it; My Forms shows only in the district view);
  - a station director gets the station view only, labelled "Station", with the menu Home, Reports and Announcements.
- **Menus (L23):** update `nav.ts` and its tests for zone leader and station director.

## 5. Tests the acceptance needs
- **Pest:**
  - a pastor cannot reach another district on every district and church route (F1 included);
  - submitted reports are read-only outside the edit window;
  - sign-off works through the pending list (a test forces `requires_sign_off` as Phase1RulesTest does), and Return clears it;
  - My Forms never hides the report that is due;
  - days_left in the conference timezone;
  - `me/summary` counts;
  - the station director cannot fill and sees only the station;
  - the zone view's per-district figures.
- **Vitest:**
  - the colour rule (sent, not sent, 7 days or fewer, overdue);
  - the quarter-end marker and the monthly-in-last-month rule;
  - the month strip (which month a report belongs to, empty months, the year switch);
  - the KPI range menu;
  - nav per role.
- **Playwright:**
  - mocked shots at 1440 and 390, light and dark: pastor Home, My Forms, fill with the church switch, Preview & submit, Reports, sign-off list, zone Home, station Home;
  - one real-API pass on a scratch database: pastor Home, My Forms, Reports, a station director.

## 6. Work order
1. Backend:
   - F1–F5;
   - `/me` zone type;
   - `my/forms` (L173);
   - dashboard ranges and departments (L169–L171);
   - extra statistics (L168);
   - submissions list fields and filters (L176);
   - sign-off pending list and notification (L175);
   - church_monthly row status (L174);
   - zone view per-district (L177);
   - fill rights (L177);
   - contract.
2. Frontend, in parallel against the contract:
   - Home;
   - My Forms;
   - fill;
   - sign-off;
   - Reports;
   - zone and station;
   - nav;
   - Vitest;
   - mocks.
3. Prove: e2e and screenshots.
4. Review, verify and fixes.
5. Status, then the last pull request (D88: a pull request every five commits along the way).

## 9. Lead decisions (D89: decided by the Lead, for the owner's review)

**L168. Extra statistics on the pastor's Home (Q12).** A pastor uses Home to see whether the district is growing, keeping its people and supporting the work. Three cards, from data already collected and already flattened into metrics:
1. **Membership growth:** net change over the range (closing membership against opening, `stats.6` against `stats.3c`), with gains (baptism, profession of faith, letters in) and losses (letters out, deaths, apostasy, missing) side by side.
2. **Tithe per member by church:** tithe received in the range ÷ the church's membership, one bar per church, with the district average marked. It shows which churches to visit about stewardship, without showing any member's giving (D2: church totals only).
3. **Tithe sent on and target:** tithe remitted ÷ received, and received ÷ the quarterly target where a target is set.

Their sources are new `dashboard.figures` settings (D81), so other conferences can change them. Before wiring each field, the engineer checks its label in `docs/paper-forms/INVENTORY.md`. Attendance figures are left out because the 3a/3b and 16a/16b pairs need their labels confirmed. Nothing is counted twice: departmental baptism figures are not added to `stats.4a`.

**L169. KPI ranges.** Each KPI card has its own menu: This month, This quarter or Year so far (the conference's fiscal year), with Year so far as the default.
- Membership is the latest reported figure up to the end of the range.
- Baptisms, tithe and reports submitted are sums over the range.
- A figure collected quarterly with no monthly detail (membership, baptisms) shows the quarter that holds the chosen month, marked "quarterly figure".
- Tithe has monthly detail (`m1`–`m3`), so a month shows that month.

**L170. Line chart range.** Membership and baptisms are collected quarterly, so the chart is by quarter. Its menu offers Last 4 quarters (the default), Last 8 quarters, or any year with data, shown by its quarters. "Past month" from the requirement is the month menu of L169; the chart cannot invent monthly points for quarterly data.

**L171. Submission donut.** One donut for the district and the chosen range, with on time, late and missing. Missing counts only reports past their due date and not sent; reports not yet due are left out and named in a small "not due yet" line. Department chips under it filter the donut, each showing its counts. There are no progress bars.

**L172. Reminders on Home.** "Due now" becomes a list of every report of the current and open periods that is not yet sent, sorted by due date, coloured by the L173 rule. Tapping a reminder opens the report. Nothing to send: "Everything is sent."

**L173. My Forms rules.**
- **Filters:** Monthly, Quarterly and Biannual at every width. Another cycle appears as one more filter only when the user has such a form.
- **Never hide the report that is due.** The list shows the current period's report and every earlier report that is not yet sent, up to 4 periods back. The report that can be sent is never hidden when a period ends.
- **Monthly forms under Quarterly.** In the last month of a quarter, the monthly forms also appear under Quarterly, because they close the quarter.
- **Quarter-end marker:** a dot on the Quarterly filter while a quarter-end report is not yet sent.
- **Department cards:** one per department (officer forms under "Officers"). The count is the forms still to send; a card expands downwards to list them.
- **Colour rule:**
  - green with a tick when sent;
  - red when not sent and 7 days or fewer are left, or it is overdue;
  - orange when not sent and more than 7 days are left.

  `days_left` comes from the server in the conference timezone. The server's `due_soon` (3 days) stays for notifications.

**L174. Filling.**
- **Form-level switch.** "Whole district / Church by church" shows when `entry_mode` is `both`, and nowhere else. Church by church lists every church with its status (not started, started, filled), filled one at a time.
- **church_monthly row status is derived.** A church row counts as filled when all its required cells hold a value (0 allowed) after a save. The manual "mark filled" step is no longer needed, so the generic fill screen can send church_monthly.
- **D24.** The fill screen and the report screen show "Filled by …" (the contributors) and "Sent by … on …". For this the app always sends `changed_paths` on save.
- **Preview & submit** opens on the paper view.
- **Sending needs a connection,** because the server runs the checks. Drafts keep queueing offline.

**L175. Treasury sign-off.**
- A "Waiting for your confirmation" screen lists the district's church treasury reports that wait for the pastor or an associate (D3, D24). Each opens in paper view with Confirm, or Return with a reason.
- A `sign_off_waiting` notification is sent.
- Until phase 11 brings the treasury forms, the list is empty in real use. The screen is proven with tests that force `requires_sign_off` and with mocked screenshots.

**L176. Reports.**
- One list of the district's submitted and returned reports.
- A month strip January to December with a year chip, default the current month. A report sits under the month its period ends (a quarter under its last month).
- Grouped by department.
- While the edit window is open (D26, D35), a row shows Edit and the time left. After it, the report is read-only with "Ask to edit", or "Edit asked on …" while a request waits.
- An empty month says "No report has been submitted for {month} yet."
- The Churches, Quarterly and History tabs go.

**L177. Zone leader, station director and zone fill rights.**
- **Zone leader with a district:** a "My district / My zone" switch in the shell. Home and Reports follow it; My Forms shows only in the district view.
- **The zone view:**
  - the zone's KPIs, trend and donut;
  - tithe and membership per district;
  - for each district, which forms are sent and which are missing for the period;
  - no filling.
- **Station director:** only the station view, labelled "Station", with every district of the station. No district view and no fill rights (D38).
- **Zone fill rights:** `reports.fill.zone` stays only for a zone leader of a zone (type `zone`), only for zone-level forms that are still open: the Women's Ministries Q4 2026 zone report under D65, which appears in My Forms. It is never offered in the zone view. A station director never fills. If a station still needs a zone-level report, the IT admin delegates it (delegations are fill grants).

**L178. "Cannot approve registrations"** means every registration except the treasurers of the district's own churches, which the pastor and associates approve under D37.

**L179. The old church grid.** Its endpoints stay so the old monthly data (before D70) can still be read. The app's route and the Churches tab go; church_monthly is filled in the generic fill screen (L174).

**L180. Charts.** The existing `ChartCard` (react-native-svg) draws every phase 6 chart, so no library is added. The line chart gains point markers and a value axis label, so a reader can see each quarter.

**L181. Reminder ordinals** ("First", "Second") come from i18n, not hard-coded English.

### Decisions after the app review (27 December 2026)

**L182. Editing a sent report when its checks give warnings.**
- `POST /submissions/{id}/edits` takes `dry_run: true`. It merges and recalculates exactly as a real edit does, and checks completeness and every check. It saves nothing and writes no audit row.
- The dry run answers 200 with `{missing: [...], errors: [{id, message}], warnings: [{id, message}], changes: [{path, old, new}]}`.
- The app's "Save changes" first runs the dry run, then shows one sheet with:
  - what changes, old to new;
  - each warning with "I have checked this" and the optional note, as at the first send.
  
  Only then does it send the edit with `acknowledged_warnings`.
- The 422 `warnings_unacknowledged` details, on a send and on an edit, also list every unacknowledged warning as `warnings: [{id, message}]`. The old `warning` message stays.
- Why: an edit is a new version of a sent report, so the pastor confirms its warnings again, the same way as at the first send. Seeing the changes before saving also stops slips.

**L183. The Reports list comes from the server, not from one page.**
- `GET /submissions` rows carry `period.starts_on` and `period.ends_on`.
- `?year=` adds `meta.months`: the count of matching reports for each month, by the month the period ends. It counts the whole result, not the page, and follows the same filters.
- `status` accepts a comma list, such as `submitted,returned`. `month=YYYY-MM` (the month the period ends) and `department=` filter the list.
- Reports lists only sent and returned reports; drafts stay in My Forms.
- A returned report shows "Fix and resend". It opens the normal fill screen, not the edit mode.
- The app never parses a period label.

**L184. Editing after an Ask to edit is granted.**
- List rows and the full report carry `edit_request {status: pending|granted|refused, requested_at, grant_ends_at}`.
- `can.edit` is the truth. The app shows Edit when it is true, with the time left until the later of `edit_window_ends_at` and `grant_ends_at`.

**L185. My Forms follows the view.**
- **District view:** My Forms lists the district and church reports.
- **Zone view:** My Forms lists only zone-level reports, such as the D65 Women's Ministries zone report. It shows only when that list has an item, so a zone leader with no district posting still reaches that report.
- **Station view:** never shows My Forms.
- The phone's continue button follows the same list.
- The "My district / My zone" switch shows only on Home and Reports.
- In the district view, Reports asks the server for the pastor's own districts only.

**L186. One rule for a church's status, the server's.**
- **Which columns count:** required columns that are not calculated and not read-only. Carry-forward columns count.
- **Status:**
  - nothing in those columns: not started;
  - some of them filled: started;
  - all of them filled: filled.
- **A table with no required columns:** a row is filled once any writable cell holds a value. Before, such a row could never be filled and would block the send.
- **Saved and unsaved:** after each save, the app shows the server's `church_rows`. While the user types, it applies the same rule.

**L187. Dates and "today".**
- Every date and time the app shows is formatted in the app's language and the conference time zone. This covers due dates, sent dates, reminder dates and month names.
- "Today", the current month and days left come from the conference time zone. The server's `days_left` is used where it is sent. The device clock's time zone never decides a date.

**L188. Home windows.**
- When the user picks a past period, that period anchors every card: the app sends no `month`, and the server uses the period's last month.
- The status donut gets the same range menu as the KPI cards (This month / This quarter / Year so far).
- Every card names its window from `from` and `to`.
- The tithe-per-member chart marks the district average as a line. A church with no membership figure shows "No figure", not a zero bar.

**L189. "Sent by"** names the latest sender. "First sent by" is added only when it is a different person or date.

**L190. "Not applicable" is stored.**
- **Before:** the server took `na_flags` on a draft save and used them only for that save's completeness. It never stored them. The send and the edit measured completeness without them, so a required field marked "not applicable" blocked the send. The fill screen also lost the marks on reload.
- **Stored:** the submission keeps `na_flags`, keyed by field key or by the block path. Only a field whose definition has `na: true` may carry a mark, and any other key is dropped.
- **Returned:** the full payload returns the marks.
- **Completeness:** every completeness measure counts a marked field as filled: the save, the send, the edit dry run and the edit.
- **Edit:** an edit may change the marks, and each change is listed among the changes as `na_flags.<key>`, old to new.
- **Print:** the paper prints "N/A" where a marked field's value would go.
- Why: `docs/form-definition-v2.md` says a field marked not applicable "counts as filled". No seeded form uses `na` today, but builder forms can (phase 5).

**L191. Contract details the app needs.**
- **`district=`** on `GET /submissions` takes one id or a comma list. Every id must be one the caller may see; otherwise the answer is 403, as F3.
- **Warning notes:** `POST /submissions/{id}/edits`, with or without a dry run, takes `warning_notes` as the send does. The notes are kept with the edit.
- **Card ranges:** on `GET /dashboard`, a card without `range_<kpi>` follows `range`, and with neither it shows the year so far.

**L192. What the backend's final report left open.**
- **The paper after an edit:** it prints the warnings and notes of the latest version, from the latest edit if there is one, otherwise from the send. This overrules the backend's call that the paper keeps the send's warnings. Why: the paper shows the latest figures, so the warnings beside them must belong to those figures. An edit that raises no warning prints none.
- **The export:** `GET /submissions/export.xlsx` takes `district=` the same way as the list (L191): one id or a comma list, 403 for a district the caller may not see.
- **The backend's other calls under D89 stand:**
  - when a field has both a mark and a leftover value, the mark wins and the print shows N/A;
  - marks are returned only for sections the viewer may see;
  - a dry run that shows giving is audited as a giving view (D2 comes before "the dry run writes nothing");
  - on an edit, an error wins over a warning;
  - a grant that has ended still reads `granted`, with `can.edit` false;
  - directors with `reports.view.seen_by` may name any district.
- **Tests to add:** N/A marks across a version move, and N/A printed inside a block.

### Decisions after the API review (27 December 2026)

**L193. Fixes from the API review.**
1. **"Not applicable" marks merge by path, like answers.**
   - A mark is the path `na_flags.<key>`.
   - A draft save or an edit changes a mark only when `changed_paths` names that path. The value in `na_flags` (true or false) sets the mark or lifts it.
   - Marks go through the same conflict check and the same field-edit rows as answers.
   - Keys in `na_flags` that `changed_paths` does not name are ignored, and so is an `na_flags` sent without any such path. A save from an old client therefore keeps the stored marks.
   - The fill screen's poll refreshes the marks along with the answers.
   - Why: two fillers and the offline queue must never undo each other's marks. Before, the whole object replaced the stored one on every save.
2. **A field marked "not applicable" has no value.**
   - When a field is marked, the app empties it, and the server drops its value on save and on edit.
   - So the figures, checks, Home statistics and the paper all agree. Before, the paper printed N/A while the statistics used the old number.
3. **Edits check `base_version`.**
   - Under the edit's lock, a `base_version` that is not the report's `answers_version` answers 409 `edit_conflict`, with the paths changed since that version.
   - The app then runs the dry run again and shows the sheet again. An edit is never made on figures the user did not see.
4. **Warning notes are checked everywhere.**
   - On the send, the church-grid send and the edit, each note is a string of at most 2000 characters.
   - Only the notes of warnings actually raised are kept, trimmed.
   - The paper reads a note only if it is a string. Before, a malformed note made the paper, PDF and Excel answer 500.
5. **Giving in answers to saves and other actions is audited.**
   - Any response that carries members' giving records `giving.view` with the action as its context. This covers save, send, edit, sign-off, return, received and review.
   - For autosaves, one row per user and report every 30 minutes is enough, because they repeat every few seconds and would flood the audit log.
   - Reads (show, paper, PDF, Excel, history) still record every view.
6. **The edit dry run** shows only the missing fields, errors and warnings that belong to sections the editor may see, the same as Preview.
7. **The fiscal year starts on a quarter** (January, April, July or October).
   - The setting refuses any other month. The paper forms report in quarters, so a year starting mid-quarter would split a quarter's figures.
   - CUC uses January.
8. **Every 403 uses the error envelope** `{error: {code: "forbidden"}}`, including `abort(403)` everywhere. A test checks `error.code`.
9. **Tests for the dry run and giving.**
   - The dry run records the `edit_preview` audit when it shows giving.
   - A viewer outside D2 gets no giving changes.
10. **Smaller fixes.**
    - The settings answer sends one shared list of eligible fields, and each figure source names it, so the answer does not repeat 300 fields 16 times.
    - `can.request_edit` is false while a request is pending, and one helper builds `can` for rows and the full payload.
    - Zone status gives `submission_id` only when the caller may open that report.
    - The month counts and the `month=` filter both use the year the period ends.
    - `church_rows` lists the same churches as the send check, the churches of the district on the period's start.
    - A row status of `needs_correction` is kept when statuses are worked out again.
    - The doc for migration 600001 says what `down()` really does.
11. **One rule for a church's status (this amends L186).**
    - A church row's status counts exactly the columns completeness requires for that row: required and not calculated, with read-only columns included, because completeness counts them too.
    - So a church shown as filled never blocks the send.
12. **Stays as it is.** A zone leader names districts by the zone they are in now. Older reports of a district that has since moved out of the zone stay readable in the zone's lists, through the zone the report was made under.

### Decisions after the real-API pass (27 December 2026)

The app was run against the real API on a scratch database (`app/e2e/p6-real.spec.ts`, gated by `P6_E2E=1`). All ten flows pass. The pass fixed seven app bugs (commit 0613825) and found eleven API and data issues. The decisions on them follow.

**L194.**
1. **The demo data creates the accounts it names.**
   - Kireka is kept for the showcase pastor `pastor@cuc.org` (with `associate@cuc.org`). The zone leader of its zone takes the next district of that zone.
   - Reason: the owner and testers try the system through the demo accounts, and an account the seeder names but never creates wastes their time.
2. **A zone leader who also pastors a district holds both roles** (the removal rule is amended by L195.1).
   - The seeder gives the dual-hat zone leaders the `district_pastor` role as well.
   - In the system, saving a current pastorate posting (district or associate pastor) adds the matching role if the user lacks it. The role is never taken away automatically: filling also needs a current posting (ReportScope), so a role left behind grants nothing.
   - Reason: an IT admin who posts a zone leader to a district should not need a second, easily forgotten step before that person can fill the district's reports (D31, D38).
3. **List rows keep only the latest sender.**
   - "First sent by" shows only on the report page. This amends L189 for lists.
   - Reason: the list answers who sent the report. The first sender is history, and adding it would cost a version lookup on every row.
4. **The dry run's errors and warnings have the same shape as Preview's violations:** `id`, `severity`, `message`, `code`, `path` and `row`.
   - The edit sheet names the churches a warning fires on (for example "Kireka, Matugga"). When `row` is null it falls back to the count "(×4)".
5. **Derived values in the dry run are marked.**
   - The dry run keeps the totals and defaults the server works out, as the contract says (the real edit records them). Each such item carries `derived: true`.
   - The sheet lists derived items after the typed changes, under "Worked out from your changes", labelled as totals (for example "Membership (total)").
   - Reason: before this, a total showed under the same label as the field, so a single change looked like two edits of one field.
6. **"Missing" only after the due date, everywhere (L171).**
   - The API's zone status already answers `not_due` before the due date. The app screen that showed "Missing · due 5 Jan 2027" for an unsent report not yet due follows the API's status. If an API answer sends `missing` early, the API is fixed too.
   - "Past due" uses the conference timezone's today (L187), the same as every other date rule.
7. **The demo data has church treasurers.**
   - The seeder adds an approved treasurer (D37) for each church of Kireka, and the treasurer reports D3 names, sent by them and waiting for the pastor's sign-off.
   - The pastor's "Waiting for you" list then works on demo data without converting district reports.
   - The executive treasurer keeps `treasurer@cuc.org`. The first church treasurer is `church.treasurer@cuc.org`.
8. **My Forms lists earlier periods still owed.**
   - For each form, My Forms shows every period that ended in the last twelve months and has no sent report, and not only the periods that have a draft. It starts no earlier than the user's posting and the form's first version. Overdue periods are red.
   - Older gaps stay visible in Reports (missing in the grouped view).
   - Reason: an unsent report is still owed whether or not a draft was started, and My Forms is the pastor's to-do list.
9. **Church-by-church filling of `church_monthly` starts on 1 January 2027, as published.**
   - The seeded versions keep their dates. The real-API spec moves `applies_from` on its own scratch database, and says so.
10. **Demo figures are consistent.**
    - On every seeded report, net membership growth equals gains minus losses.
    - Tithe targets are seeded at about 85 to 115 per cent of the seeded tithe, so the demo Home does not show 733 per cent.
    - Reason: the owner judges the system by the demo.
11. **History shows field changes.**
    - The report's History opens each edit to its field changes from `GET /submissions/{id}/changes`: the field, the church, old to new, who and when.
    - Members' giving appears there only for the D2 roles, and each view is audited (the API's existing rule, checked by a test).
12. **Many bars thin their labels.**
    - A per-church bar chart with more than twelve bars shows every second or third label, so the labels do not overlap.

### Decisions after the API fixes (27 December 2026)

The backend built L192 to L194 in commit 172d291 (342 targeted tests passed) and raised three points. The app follow-ups came in commits a6a58cf, 79101c2 and 8e1486e.

**L195.**
1. **Roles follow postings both ways (amends L194.2).**
   - Saving a current pastorate posting adds the matching role.
   - When the user's last current posting that needs a role ends, the role is removed. Phase 1 built and tested this (`PostingService::dropRoleIfLast`), and it stays.
   - Reason: least privilege. Someone who no longer holds a post keeps no right from it.
2. **Demo treasurer reports wait for the church treasury forms (phase 11).**
   - The demo now has an approved treasurer for each Kireka church. No seeded form is a church-level treasury form that needs sign-off.
   - Turning a district form into one for the demo would make the demo unlike real use, and a district report that needs a treasurer's sign-off could never be finished.
   - The sign-off flow is covered by Pest (`Phase6SignOffTest`, `StewardshipSignOffTest`). The real-API check also showed it with converted reports on a scratch database.
3. **`needs_correction` is kept when row statuses are worked out again.**
   - A church's own save of its row works its status out again, because that save is the correction.
   - Nothing sets this status yet.
4. **A save that only changes marks may send `answers: {}`**, as long as `changed_paths` names the mark (the contract's own example). A save with no paths still needs answers, so an empty document never replaces a draft.
5. **What `row` holds, and how the app reads it.**
   - `row` is the answer's row key: `church_<id>` on a church table, the definition's row key on a matrix, the list index on a repeating table, and `<blockKey>.<rowKey>` inside a block. Form-level checks have null.
   - The app looks up `row` first, then the block key before the first dot.
   - History matches field changes to edits by their `version`, not by time.

### Decisions after the review of the fixes (27 December 2026)

An independent review of 172d291 (API) and a6a58cf, 79101c2 and 8e1486e (app) found the API sound and four major problems in the app. One of them also needs the server. The Lead also found the Preview key bug in item 1.

**L196.**
1. **One tick and one note per warning id**, in Preview as in the edit sheet. Preview used `id:row`, but the server matches ticks and notes by the plain id. So a warning on a church row blocked the send and lost its note, and a block row's dotted key was refused. Fixed in 7d54573.
2. **A conflict on the edit's dry run is re-checked like one on the real edit.** Most conflicts arrive at the dry run, and before this the user was stuck there.
3. **Inside a block, a mark names the block:** `<section>.<block>.<field>`.
   - The server accepts a bare field key only for a field outside blocks, and ignores a bare key for a field inside blocks. Before this, a mark in one church's block cleared that field in every church's block.
   - A mark's value must be true or false; anything else is `422`. DraftFieldEdit rows are written only for marks the definition allows.
4. **A mark toggled again while its save is in flight is saved.** The app keeps the mark's path until the server has the latest value.
5. **A mark and a typed value on the same field are a conflict.**
   - When one filler marks a field and another types into it from an older version, the server answers `409 draft_conflict` with `{path: "na_flags.<key>", theirs, mine, value_path, value, by, at}`. `theirs` and `mine` are the mark on each side, and `value` is the typed value.
   - The app asks which to keep. Keeping the value lifts the mark; keeping the mark drops the value.
   - The app also stops re-sending a value the server dropped under a mark.
   - Before this, the value was silently dropped and the typing filler's app re-saved it every 1.5 seconds without end.
6. **Members' giving in a `409 draft_conflict` follows D2.** The conflict's values are audited (`giving.view`, context `draft_conflict`) for a D2 caller and masked for anyone else.
7. **The autosave dedupe query gets an index** on `audit_logs` matching its columns (additive migration; DATABASE_SCHEMA first). The audit log grows for twenty years (D55).
8. **An editor who cannot see a section is told when it blocks the edit.**
   - The dry run gains `hidden: {missing, errors, warnings}`, the counts in sections the caller may not see. The sheet then says the edit is blocked by problems in parts of the report the editor cannot see, and who can make it (someone who sees them). Save stays off.
   - A hidden warning that the latest version already had carries over: it needs no new tick, and its note is kept. Only a new hidden warning blocks.
   - Reason: a delegate fixing a typo in membership should not be stopped by a giving warning the treasurer already confirmed, but should never send figures that fail a check nobody saw.
9. **Edit conflict paths read each edit's version from its revision row**, not from the snapshot. Older edits had no version in the snapshot and were always listed as changed.
10. **Smaller fixes:**
    - The app's own church status fallback matches the server: when no column is required, count cells that are not calculated and not read-only, and skip columns hidden by `visible_if`.
    - History fetches field changes only when an edit is opened, so a D2 viewer is audited only for what they open.
    - My Forms keys add the subject type and id.
    - `needs_correction` is a known row status, shown "Needs correction".
    - A list filtered by `year` alone uses the year the period ends, as the month counts do.
    - The send drops a marked field's value, as saves and edits do.
    - A form period's `open` flag uses the conference's today (L187).
    - The 403 envelope applies only under `api/`.
    - `dueOn` gets its doc comment back.
    - `groupWarnings` shows the count of findings that name no church.
