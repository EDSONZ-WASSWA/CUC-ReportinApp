# Phase 8 design: officer screens, including Churches

Branch `p8/officers`, stacked on `p7/departments`. Requirement: `docs/AGENT_PROMPT.md` phase 8, with D2, D19, D21, D24, D27, D39, D53, D64, D70, D74, D75 and D81.
- **Q4** is answered by L157: `church_monthly` is owned by and sent to the President's office.
- **Q11** is answered by L23: the officer menu is Home, My Reports, Churches, Staff and Announcements.
- **Q43** is decided here (L223.4).

Under D89 the Lead decides every open point (section 9). Two read-only gap maps were made, one of the API and one of the app; they are summarised here.

## 1. What exists and what changes
Much of phase 8 exists from phases 1–7:
- The officers' menu matches L23.
- `GET /dashboard` gives anyone with `reports.view.all` a conference view: membership, baptisms, tithe and reports submitted, a trend, the status donut, and tithe and membership by zone.
- My Reports has the grouped list, the roster across forms (L199), the paper view, return and mark received.
- The church and district rename endpoints exist and are audited.
- `GET /staff` lists name, roles, postings, phone and email.
- Every route that shows giving by name writes a `giving.view` audit row.

| Area | Exists | Phase 8 work |
|---|---|---|
| Officer Home | Zone and quarter chips; per-card ranges; bars by zone for the dashboard quarter; a `districts` breakdown | Zone › district › church and year, quarter or month filters that redraw every card and chart; bars by zone, district or church; tithe against target; no submissions list (L222, L223). |
| My Reports | Grouped list and roster; no routed cards; the roster needs a unit or a department; no request button; no waive control | Routed cards per office, a roster across every form for officers with its own Excel export, the request button and a waive control (L224, L225). |
| Churches | A church list with an edit modal that officers cannot save | Zone › district › district page with details, heading pastor and churches; name and type edits only (L226). |
| Staff | A table with search, silently capped at 500 | Zone, district and role filters, paging, the not-saved state (L227). |
| Announcements | The phase 7 module | Nothing. |

## 2. Fixes found by the gap maps (bugs, not decisions)
- **G1. Security (D2):** `GET /submissions/{id}` answers `304` to a matching ETag *before* it writes the giving audit, so a browser's revalidation reopens a giving report with no `giving.view` row. The answer also lacks `Cache-Control: no-store`, so the browser keeps the giving data on disk.
  - **Fix:** every response that shows giving to the caller has no ETag and carries `Cache-Control: no-store`. That covers show, preview, paper, PDF, Excel, attachments, history and any action that returns answers. Every opening is then a `200` and is audited.
- **G2.** Rename rights are checked inline in `DistrictController` and `ChurchController`. `ChurchPolicy::rename` exists but is never called, and there is no `DistrictPolicy`. The checks move into `DistrictPolicy::rename` and `ChurchPolicy::rename`, with no change in behaviour.
- **G3.** The list export's Form column prints the form key (`SubmissionsListExport` reads `title['en']`, which the forms row lacks). It prints the display name (L213.1).
- **G4.** `GET /staff` stops at 500 rows without saying so. It pages (L227).
- **G5.** `GET /dashboard?zone=` accepts any value and reads a bad one as 0, which gives an empty Home. An unknown id or one in another conference answers `404`.
- **G6. App:** an officer cannot save a church edit. The modal always sends `active`, so the API reads it as more than a rename and refuses it.
- **G7. App:** "Add church" shows to officers, and the API refuses it.
- **G8. App:** officers can open admin pages by typing the address. The screens render and the server refuses their data. `admin/reference?tab=targets` even works, because officers hold `targets.manage` (L228).
- **G9. App:** the conference Home loads every church in the conference for a banner meant only for pastors.
- **G10. App:** Staff shows a plain error offline, not the not-saved state (L220).

## 9. Lead decisions (D89: decided by the Lead, for the owner's review)

**L222. The officer Home's filters.** An officer uses Home to see how the conference, or one part of it, is doing over one span of time. So the page has one filter bar, and every card and chart follows it.
1. **Place:** zone › district › church, cascading.
   - Choosing a church sets its district and zone.
   - Clearing a level clears the levels below it.
   - The default is the whole conference.
2. **Time:** one window for the whole page: a year (the conference's fiscal year, `calendar.fiscal_year_start_month`), a quarter or a month.
   - The default is the current fiscal year so far.
   - On the officer view the per-card range menus go. The district and department Homes keep theirs (L169).
   - Reason: "filters redraw every chart" means one window, not four.
3. **Figures that are only collected quarterly** (membership, baptisms) show the quarter that holds a chosen month, marked "quarterly figure", as L169 does.
4. **API:** `GET /dashboard` gains `district`, `church` and `range=year` on the conference view.
   - The place ids must agree: `422 district_not_in_zone` or `422 church_not_in_district`.
   - An unknown id or one from another conference answers `404` (G5).
   - The answer's `context` names the chosen zone, district and church.
5. **Year and fiscal year.** The Home's year is fiscal; My Reports' year stays calendar, as built in L199. CUC's fiscal year starts in January, so they are the same today. Where the start month is not January, the Home's year label shows its span, for example "Jul 2026 – Jun 2027".

**L223. What the officer Home shows.**
1. **Cards:** total membership, tithe collected, reports submitted and baptisms, over the chosen place and window.
   - Membership is the latest reported figure up to the end of the window. Baptisms and tithe are sums over the window.
   - Baptisms stay because they are already built, and an officer reads growth from them next to membership.
2. **Charts follow the place:**
   - the conference shows bars by zone;
   - a zone shows bars by district;
   - a district shows bars by church;
   - a church shows its own trend only.
   - Each bar chart uses the window, not the dashboard quarter.
   - The status donut stays: it is the report submissions chart.
3. **One church.** Membership, baptisms and tithe come from the church's own rows in the church tables (`stats`, `tithe`).
   - Reports belong to a district before phase 11. So the reports card shows the district's count, labelled with the district's name.
   - A figure with no church rows says "Not available for one church". It never shows a district total as if it were the church's.
4. **Targets (Q43).**
   - **Progress:** the tithe card shows the tithe collected against the summed quarterly target from the church tithe form (`tithe.quarterly_target`, the L168 source), where targets are set for the window's quarters. With no target set, it shows no progress.
   - **The `targets` table:** it is managed at `admin/targets` and feeds no dashboard. It stays as it is, and phase 9 (the IT admin console) decides whether to wire it or remove it.
5. **No submissions list.** The conference view no longer returns the `districts` breakdown, which saves its reads.
6. **The pastor's banner** is not loaded for officers (G9).

**L224. My Reports for an officer: the routed cards.**
1. **One card for each form the officer's office receives** (D27 recipient rows, whole report or sections), as the routing settings say. They are not fixed in code (rule 10).
   - Each card shows the latest started period, its counts (expected, sent, not submitted, not due, returned) and the five latest reports.
   - With the seeded routing, the cards are:
     - the President: `church_monthly` and `district_monthly`;
     - the Executive Secretary: `secretary_stats_q` and `district_monthly` (its sections);
     - the Executive Treasurer: `district_monthly` (its sections).
2. **An office that owns no published form** gets one more card: "Your office's own report is not ready yet. It will show here when it is published."
   - Today that is the Executive Treasurer, whose report is built in phase 11. The card goes away by itself when that form is published.
   - Reason: it follows the data, so phase 11 needs no change here.
3. **API:** `GET /reports/routed` gives the cards for the caller's current unit postings. A caller with no posting gets `offices: []`.
4. **Lateness** shows on screen only (D53).

**L225. My Reports for an officer: the list below the cards.**
1. **The roster across forms** (zone › district › forms, `RosterTree`, the paper view in the side panel at 1440 px, as in L199). For officers:
   - the default is "My office" (the forms the office receives) and the current quarter;
   - "All departments" and each department are choices;
   - an officer may give neither a unit nor a department, and the roster then covers every form they may read.
   - Reason: the first view stays short, and the year across all forms (about 3,000 entries) is a choice, not the default.
2. **Filters:** department, year, quarter, month, status and zone.
3. **Export Excel:** `GET /submissions/roster.xlsx` takes the same query (`reports.export`) and uses the `compiled-files` rate limit.
   - Columns: Zone, District, Form (display name), Period, Due on, Status, Reference, Submitted at, Received at.
   - Status is one of Submitted, Returned, Not submitted, Not due. A late report prints as Submitted (D53).
   - An export filtered to late reports only is refused (`422 late_not_exportable`), because the selection itself would show lateness. The app hides the export button while that filter is on and says why.
4. **The request button** opens the phase 5 request flow, preset to the form when one is chosen. Officers hold `forms.request`.
5. **Waive (D64).** A recipient may waive a "Not submitted" entry of a form it receives, with a reason, and undo it. The control sits on the entry in the roster's panel (`POST /waivers`, `DELETE /waivers/{id}`).
   - It shows only where the API says the caller may waive: the roster's not-submitted entries carry `can_waive` and any waiver (`{id, reason, by, at}`). A waived entry reads "Waived" with its reason, never "Not submitted".
   - Directors get it too, because the roster is shared.
   - Reason: D64 gives recipients this right, and no screen offered it.
6. **Giving (D2).** Officers open reports with giving by name, and each opening is audited (G1). Officer assistants get the section cut and write no row. No seeded form has a giving section before phase 11, so the tests use a made-up definition.
7. **Left to phase 9:** the screen that decides interventions (`interventions.decide`), with the IT admin's side of D62.

**L226. Churches for an officer.**
1. **Browse:** zones (stations labelled as stations, D38) › the zone's districts › a district page.
2. **The district page** shows:
   - the district's name, type and zone;
   - **the heading pastor**: the current `district_pastor` posting (the earliest when there are several), with phone and email, or "No district pastor" when the post is empty;
   - the associate pastors;
   - the churches, each with its name and type.
3. **Edits:** the district's name and type, and each church's name and type, through the existing audited endpoints (`district.update`, `church.update` with `via: officer`).
   - No add, no retire and no active switch: those belong to the IT admin (`structure.manage`, D19). Fixes G6 and G7.
4. **API:** `GET /districts/{id}` gives the district, its heading pastor, its pastors and its churches, plus `can.rename`.
   - Allowed for: officers, holders of `structure.manage`, and the district's own pastors.
   - `404` for an unknown id or another conference; `403` otherwise.

**L227. Staff.**
1. **Who is listed:** every approved account except the system owners, with name, roles, postings, phone and email, and nothing more (D19).
   - Church treasurers are included, because the Executive Treasurer oversees the church treasuries (D39).
   - The role filter narrows the list.
2. **Filters:** zone, district, role and search.
   - `GET /staff` gains `zone`, `district`, `role` (an `Access` role key, else `422`), `page` and `per_page` (default 50, at most 200), and returns `meta`.
   - Each posting names its zone, district, church and unit by id and name.
3. **No buttons** to create, approve, edit or suspend anyone (D19).
4. **Offline:** the not-saved state (G10).

**L228. Admin pages and officers.**
1. **The app guards every `/admin` route** by the permission its screen needs, the same check the menu uses. Anyone else is sent to Home. Fixes G8.
2. **Officers keep `targets.manage`.** Phase 1 moved it from the IT admin to the officers, because targets are policy. The `targets` table feeds nothing today (L223.4), so no screen is opened for it until phase 9 decides.

**L229. Speed.**
1. The officer Home must answer within the same 2 s server budget as every other Home (L213.5). The Pest timing test covers each place level (conference, zone, district, church) and the year window.
2. The filters only narrow the existing reads. Church rows are read through the `church_id` index; no new index is needed.
3. The roster defaults to a quarter (L225.1).

**L230. Contract details asked by the frontend.**
1. **A waived entry is not missing.** A waiver says the district need not send that report, so a waived entry is neither expected nor "not submitted".
   - The entry keeps its status (`not_submitted` or `not_due`) and carries `waiver {id, reason, by {id, name}, at}`.
   - Every count leaves it out of expected and not submitted and gives it as `waived`. That covers the routed cards, the roster totals, the Home's reports card and the donut, and the same rule holds when the app counts.
   - The app shows "Waived" with its reason. The export's Status column prints "Waived", which says nothing about lateness (D53).
2. **`can_waive` on a waived entry means the caller may undo the waiver** (`DELETE /waivers/{id}`).
3. **`waiver.by` is `{id, name}`**, like the other people in the contract.
4. **The Home's window parameters:** `range=year|quarter|month`, with:
   - `year`: the fiscal year, named by the year of its first month;
   - `period`: a quarterly period's id, as today;
   - `month`: `YYYY-MM`.
   - `context.years[]` lists the fiscal years with data as `{year, label, starts_on, ends_on}`.
   - `context.quarters[]` lists the chosen year's quarterly periods as `{id, label, starts_on, ends_on}`.
   - The fiscal year can start only in January, April, July or October (the setting allows 1, 4, 7 and 10), so each fiscal quarter is one quarterly period.
5. **Guards outside `/admin`.** `/approvals` and `/backups` are guarded by the same rule (`users.approve`, `backups.manage`), and `/admin/reference` needs `currencies.manage`, so `targets.manage` opens no screen until phase 9 (L228.2). Accepted.
6. **Accepted:** a pastor's "Add church" sends the pastor's own district, and a church row with no edit right opens no editor.

**L231. The screens as built against the contract (the frontend's report).**
1. **Accepted: the trend keeps its own range menu (L170).** A trend over one month or one quarter would be a single point, so the line chart keeps Last 4 quarters, Last 8 quarters or a year. It follows the place.
2. **Accepted: another year clears a chosen quarter** back to the whole year, because a quarter belongs to one year.
3. **Accepted: the officer's status filter offers "Submitted late" on screen.** It is the case that hides the export (L225.3). Prints and exports never show it (D53).
4. **The old grouped inbox's officer-only branches go.** An officer's My Reports is now the cards and the roster; the latest reports on the cards replace the recent strip.
   - Removed: what only an officer could reach, which is the grouping by department and its sections, the officer conditions, and their strings.
   - Kept: the grouped inbox, its recent strip and its church figures table. Zone leaders, station directors and a director who is also a pastor still use them in the zone and district views. (Corrected after the frontend found them still in use.)
   - Reason: code nobody can reach is still code someone must maintain for 20 years (D55).
5. **Accepted: officers keep the Union reports and zone summary buttons.** The compile is open to everyone with `reports.export` and every covered district visible (L197).
6. **An officer who also pastors a district.** The officer view of Churches gives name and type edits only, as the district page's `can` says.
   - CUC's officers are full-time conference officers and hold no pastorate today. So the register edits (contacts, active, add) on a district such a person also pastors stay on the pastor's own screens (phase 6) and are not added to the officer view.
   - If a real case appears, the district page adds `can.maintain` from `ChurchPolicy::maintain` and the page uses it.
7. **The pastors on the district page.** The heading pastor shows first. The others are listed under "Other pastors", each with their position (District pastor or Associate pastor), because the list can hold a second district pastor.
8. **`form=` on the roster and its export.** `GET /submissions/roster` and `GET /submissions/roster.xlsx` take `form=<key>` (one form, which the caller may read, else `404`), so a chosen form narrows the file too. Until then the app filters on screen and says the file holds every form.
9. **Two layout faults at 390 px** are fixed in this phase:
   - the zone level's district tithe chart title is cut off;
   - My Reports' header buttons stack with large gaps.

**L232. After the independent app review (APPROVE WITH NITS: no access, D2 or D53 problem).** Every point is fixed:
1. **The export note goes:** since `form=` (L231.8), the file holds only the chosen form.
2. **The officer Home asks for its first year without `year`.** The fiscal start month comes from the config, which can arrive after the first render, so the app cannot know the right year on its first request.
   - The first request sends `range=year` alone. The server then uses the fiscal year holding the current month, and the app takes `context.year` from the answer.
   - Reason: with a July start, a first request worked out with January would ask for a year that has not started, and the Home would stay on it.
3. **One not-saved notice per screen (L213.4).** On a screen with several reads, the routed cards and the Churches page at 1440 px, a read that fails hides its own part, and one notice covers the screen.
4. **Code nobody can reach goes (D55):**
   - the conference branches left in the old Home;
   - the officer test in the register;
   - the guard table used only by tests. Approvals and Backups now call the same `mayOpen` check as `/admin`.
5. **Shared helpers:** the quarter label, the truncation and the zone rings move to one place in `features/dashboards/`.
6. **"On time", not "Submitted",** on the cards, as the donut says. The cards show on time and late apart, and that is on screen only (D53).
7. **The zone row says "3 districts"** with the plural string, so a screen reader reads a count, not a bare number.
8. **The IT admin's "Add church"** shows disabled until a district is chosen, with the hint "Choose a district first", instead of disappearing.
9. **Staff is ordered by name by the server**, and its columns are not sorted on the device. Sorting 50 loaded rows would mislead.

**L233. The backend as built (the engineer's report).**
1. **Accepted: the Home's query budget is 33 (was 31).** The two new queries, the live waivers and the fiscal years, have a fixed cost. The test that the count does not grow with more forms or districts still holds.
2. **Accepted: `context.years` lists every fiscal year with a sent report anywhere in the conference.** It carries years only, no figures, so it shows nothing beyond the caller's view.
3. **Accepted: the Home loads the conference's district and zone waivers in one query per build**, not filtered by period, because waivers are rare. The performance pass (L101) adds a period filter if their number grows.
4. **Accepted: the IT admin may read the district page** (`structure.manage`). It shows the structure and the pastors' contacts, which the admin maintains, and never report content or giving.
5. **Accepted: `form=` names a published or retired form of the conference.** A readable form outside the chosen unit or department gives an empty roster, not `404`, as any filter that matches nothing does.
6. **Accepted: in the roster's Excel, "Submitted at" and "Received at"** are filled only for sent entries.

**L234. After the independent API review (APPROVE WITH NITS: no security, D2, D53 or tenancy defect).** Every point is fixed:
1. **G1 is tested on every route the contract lists.**
   - Each giving route answers `no-store` with no `ETag` and writes one `giving.view` row: attachments, changes, suggestions, verify, edits and their dry run, the draft conflict, and the action answers.
   - The intervention report is tested for `no-store` and masked names. It is the one route that marks its answer itself rather than through `GivingAccess::record`.
   - Reason: a refactor must not be able to drop the rule on one route with every test still passing.
2. **The zone view's waived counts are tested:** `districts[].waived`, `district_status`, and `submission_status` by form and by zone.
3. **A fiscal year starting in July is tested:** the span label, the year so far, the quarters, the previous window and the membership day. CUC starts in January, but the setting allows 4, 7 and 10 (rule 10).
4. **A second waiver for the same entry answers `409 already_waived`, not a server error.** The President and the Executive Secretary can both waive a `district_monthly` entry, so two clicks on the same entry are expected.
   - The waiver's `period_id` is read through the conference scope, so another conference's period answers `404`, as every other id does.
5. **Hard-coded English messages move to `lang/en/cuc.php`.**
6. **Copied code is merged (D55):**
   - the routed cards' latest reports and the Home's latest list use one query;
   - the Home's tithe target and the district Home's ratios use one rule.
7. **`ChurchPolicy::renamesInDistrict($user, $districtId)`** replaces the throwaway church object built for the district page's `can.rename_churches`.
8. **`range=year` with `month` or `period` is refused** (`422 validation_failed`, field `range`). The year window has no anchor of the caller's choosing, so the combination has no meaning. The app never sends it.
9. **The routed cards' reporting start date (L215.2) and the "form not open" rule get their own tests.**
10. **The five earlier test files this phase changed are run again with the phase 8 files after these fixes:** `QueryBudgetTest`, `WorkflowScopeTest`, `Phase6DashboardTest`, `Phase7L215Test` and `Phase2StructureReviewTest`.

**L235. After the real-API check (every check passed; two app bugs found and fixed in `644f7be`).**
1. **A screen whose script cannot be fetched offline is never blank.**
   - **What happened:** the check found Staff and My Reports blank in a tab that had never opened them, because their script was not on the device. `644f7be` preloads them.
   - **Two parts to the fix:**
     - A route error boundary for the signed-in screens. When a screen's script fails to load, it shows the not-saved state ("This page is not saved on this device yet. Connect once to open it.") with Try again, and never a blank page. It covers every screen, the admin and builder screens included.
     - The preload of L217.2 fetches only the screens of the person's own menu, not every screen. An officer does not download the builder, and a pastor does not download Staff.
   - Reason: one boundary covers every screen, and nobody downloads scripts they cannot use.
2. **The tithe card's target line names its quarter.** With a month window, the card shows the month's tithe, but the target is set per quarter. So the line reads, for example, "This quarter: 92.1 million of the 87 million target".
3. **No comparison without an earlier figure.** "▲ was 0" showed where the earlier window had no data. When the earlier figure is null or 0, the card shows no arrow and no "was". A change from nothing is not a trend.
4. **A slow server is not "not saved on this device".** After the app's 30 s limit with the device online, the screen says the server is not answering, with Try again (the existing server message). The not-saved state is only for a device that is offline with no stored copy.
5. **A recipient may waive an entry that is not yet due.** A waiver known in advance (a pastor on leave, a district being merged) stops the reminders and the overdue notice before they are sent, so it is useful.
   - `can_waive` is true on unwaived `not_due` entries as on `not_submitted` ones, and the API already accepts it.
   - The control sits in the entry's panel, not on the row, so the list gains no clutter.
6. **Accepted, recorded: the conference level took about 3 s** of server time on the development machine's single-threaded PHP server (3.4 s and 3.0 s in the final run; 2.9 s and 1.3 s earlier). Pest's timing test (L229) passes under 2 s, and the zone, district and church levels were under 2 s.
   - The dev machine's 16 MB buffer pool explains a cold read (L214.1).
   - The production check stays in `docs/deployment.md`, and the performance pass (L101) looks at the conference read.
7. **Not proven live: "Not available for one church".** Every seeded figure has church rows. `Phase8OfficerHomeTest` and the app's tests prove it.

**L236. L235 as built (the frontend's report).**
1. **Accepted: the screen error boundary is `unstable_settings.screenErrorBoundary`** in `(app)/_layout.tsx`.
   - The layout's own `ErrorBoundary` export took the whole navigator down: the address jumped and another page showed.
   - expo-router 58.0.35 reads this setting in layout routes (`build/useScreens.js`) and catches around the one screen, so the menu and the address stay.
   - The name says "unstable", so an SDK upgrade may change it. The e2e case asserts the menu and the address, so an upgrade that breaks it fails a test. The SDK upgrade notes must check it.
   - The layout's `ErrorBoundary` export stays for a failure of the shell itself.
2. **Accepted:** offline, the boundary shows the not-saved message with Try again and a Home button. Try again reloads the page once the device is online, because a failed script stays failed until then.
3. **Accepted: where the Waive control sits.**
   - **Not-submitted entries:** the control stays under the row, because that is the entry a recipient acts on.
   - **Not-due entries:** the rarer waiver in advance sits in the area its row opens. There is no report to show at the side.
4. **Accepted:** the preload is the person's menu plus the report page for anyone with Reports in the menu. Notifications and Profile are not preloaded.
5. **Accepted:** no arrow or "was" without an earlier figure, on every card (L235.3).
6. **Accepted: the real-API test after the fixes.** The real-API run passed 13 of 14. The fourteenth (waive) failed for a missing `aria-expanded` on the web and passed alone after that one-attribute fix. A failure of a nested layout's script (for example `admin/_layout`) is not tested; the not-saved state for the admin screens is in the performance pass (L221.5).

## 5. Tests the acceptance needs
- **Pest:**
  - the routed cards per office, and the "not ready yet" card;
  - the roster across every form for officers, and its export: columns, display names, the late rule and the rate limit;
  - the Home's district and church filters, the year window, the bars per level, the church-level figures and "not available", `404` and `422`;
  - the tithe target progress;
  - staff filters, paging and the fields listed, field by field;
  - the district read and the heading pastor, including a vacant post;
  - officers' district and church edits with their audit rows, refused for add, retire and active;
  - giving views by officers audited per route, with `no-store` and no `304`; officer assistants get the section cut;
  - waive and undo by a recipient, refused for anyone else.
- **Vitest:**
  - the officer filter model (the cascade, clearing, the window and its labels);
  - the routed cards and the "not ready yet" card;
  - the roster defaults for an officer;
  - the export button hidden for late only;
  - the waive control;
  - the district page model;
  - the staff filters;
  - the admin route guard.
- **Playwright:**
  - mocked shots at 1440 and 390, light and dark, of each officer screen: Home at each place level, My Reports with cards and roster, the Churches district page, Staff;
  - one real-API pass on a scratch database for the President, the Executive Secretary and the Executive Treasurer. It covers Home filters, routed cards, the roster export, a district rename with its audit row, a waive, and a staff filter.

## 6. Work order
1. **Backend, contract first:**
   - G1–G5;
   - the Home filters and figures (L222, L223);
   - `GET /reports/routed` (L224);
   - the roster for officers and its export (L225);
   - `GET /districts/{id}` and the policies (L226);
   - Staff (L227);
   - their Pest tests.
2. **Frontend,** against the contract:
   - G6–G10;
   - the officer Home;
   - My Reports with the cards, the roster, the export, the request button and waive;
   - the Churches district page;
   - Staff;
   - the admin guard;
   - Vitest and the mocked shots.
3. **Independent reviews** of the API and the app, and their fixes.
4. **A real-API check** on a scratch database.
5. **The phase 8 status** in `INTEGRATION_STATUS.md`, and the pull requests (D88).
