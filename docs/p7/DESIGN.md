# Phase 7 design: departmental screens, Union reports and announcements

Branch `p7/departments`, stacked on `p6/district`. Requirement: `docs/AGENT_PROMPT.md` phase 7, with D2, D7, D23, D27, D36, D38, D40, D41, D52, D64, D65, D68, D74, D75 and D87. Under D89 the Lead decides every open point, Q30 included (section 9). Two read-only gap maps, one for the API and one for the app, came first; their findings are summarised here.

## 1. What exists and what changes
Much of phase 7 exists from phases 1–6:
- a director already has a menu;
- the Home has a department view with the D41 cards;
- there is a grouped Reports tree, the paper view and the form-request flow;
- announcements have four audience kinds.

The work is mostly:
- making each screen the department's own;
- one compiling engine for the zone summary and the Union report;
- a roster across a department's forms;
- the announcement screens;
- two announcement security fixes.

| Area | Exists | Phase 7 work |
|---|---|---|
| Department Home | Conference membership, baptisms and tithe KPIs and trend; status donut; by-form bars; D41 cards (none seeded); tithe and membership by zone | Only the department's own figures: its submission status, its D41 cards (seeded from the phase 5 proposal), a ratio kind, the empty state (L198). |
| My Reports | Grouped tree zone › district › reports; a one-form, one-period roster; no department, month or quarter filter | Five latest of the own unit, filters department/year/month/quarter/status, a roster across the department's forms, the paper view per district, the zone summary, the request button (L199). |
| Zone summary | Women's only, PDF/Excel, flat fields only, counts returned reports | The compiling engine for every form and layout, on screen and in PDF/Excel (L197). |
| Union report | Nothing | The same engine over the whole conference, with a sheet per zone and district (L197). |
| Announcements | Inbox; compose with All/Pastors/Zones on the old `audience`; Sent with Publish only; the API lists everyone's drafts | The four audience kinds, attachment, edit, hide, delete, own Sent list, notifications withdrawn, the security fixes (L200). |

## 2. Fixes found by the gap maps (bugs, not decisions)
- **G1. Security:** `GET /admin/announcements` shows any sender every author's drafts, hidden posts and posts for other audiences, with the raw audience and attachment path. Senders see only their own; the IT admin sees all.
- **G2. Security:** `POST /admin/announcements/{id}/publish` has no author check. Only the author or the IT admin may publish.
- **G3.** Announcement management checks a role name, not a permission (`CommsAdminController::mayManage`). Build the planned `AnnouncementPolicy` on permissions.
- **G4.** The inbox paginates and then drops legacy rows in PHP, so the page counts are wrong. Filter in SQL.
- **G5.** A hidden, deleted or edited announcement keeps its old text in the recipients' notifications (L200).
- **G6.** The zone sums count returned reports and ignore `visible_if` and section ticks. The new engine counts sent reports only, trims hidden items and cuts sections (L197).
- **G7.** `ChurchTable` in the roster calls `reports/church-figures` for a director who may not see the statistics form and shows "Could not load". Hide it when the caller may not see that form.
- **G8.** The grouped list is silently capped at 5000. It says so (`meta.truncated`) and the app asks to narrow the filters.
- **G9.** `MetricsFlattener` writes giving-section values into metrics, and the `dashboard.figures` options offer giving fields. Giving sections are never flattened, so no aggregate can carry members' giving (D2).
- **G10.** `reports/church-figures` returns church tithe from `church_tithe_q` once the caller may see `secretary_stats_q`. Each figure needs the caller to see the form it comes from.
- **G11.** App: dates outside L187 (Inbox, Sent, GroupedReports, periods, the Reports year); the stale smoke route `/admin/comms`; zone leaders' mocks carry `announcements.send`, which the API does not grant; the fixed description "Send messages and reminders to pastors" shows for every role.

## 9. Lead decisions (D89: decided by the Lead, for the owner's review)

**L197. One compiling engine for the zone summary and the Union report (answers Q30).**
- **The layout.** No Union layout exists. The paper forms hold only CUC's own forms; the one Union file is the development form, whose heading says Central Uganda Conference. So a compiled report is the department's own form in its own paper layout:
  - the figures are summed over the chosen districts' sent reports;
  - it is headed "Compiled from N of M district reports" and names the scope (the conference, or a zone or station) and the period;
  - like every print, it never says "late" (D53).
  - When the Union sends its own layout, it is added as a print layout of that form, through the builder, without code.
- **What is summed.** Numbers in fields and items sections; tables by row key; matrices by cell; church tables summed to one row per district (on the district sheet) and to one total row. Text, choice and date answers are not summed. They print "—", with the note "Text answers are in the district reports".
- **Giving sections are never compiled** (D2), for any caller.
- **Only sent reports count** (`submitted`). Drafts and returned reports do not. A district without a sent report counts in M and not in N.
- **Hidden items are trimmed** (`visible_if`), and the caller's section cut applies.
- **Excel:**
  - the first sheet is the paper layout with the totals;
  - a "Districts" sheet has one row per district (zone or station, district, then each numeric field), with zone subtotals and a conference total;
  - a district without a sent report shows "not submitted".
  - This sheet is what D36 needs for Women's, for every department.
- **One period of the form's own cycle.** A quarterly form compiles a quarter, and a monthly form a month. Several months are not added up in phase 7. Some numbers are counts over time and others are standing numbers (members, churches), the definitions do not say which, and a wrong sum is worse than none. When the builder can mark a field `aggregate: sum|latest|average` (as D41 cards already have totals), a multi-period compile can follow.
- **Who:** anyone who may see the form's reports in that scope (ReportScope) and holds `reports.export`. That means the department's directors and members for their forms, and the officers. No new permission.
- **Endpoints:**
  - `GET /forms/{key}/periods/{period}/compiled` gives the paper model (JSON) plus `{sent, expected, districts[...]}`;
  - `.pdf` and `.xlsx` give the files;
  - `?zone=` limits it to a zone or station (the zone summary). Without it, the whole conference (the Union report).
- **The old route.** `assembled.{pdf|xlsx}` stays as an alias of `compiled` for Women's. The `exports.assembled_forms` setting is no longer read and leaves the registry, because every form compiles.
- **Acceptance:** the compiled totals equal the sum of the district reports, in a test with tables, matrices and a church table; a giving section never appears; returned and draft reports are not counted.

**L198. The department Home shows the department's own figures.**
- **Shown:** the department's submission status for the current period (donut and by form), its D41 cards, and the five latest reports (the same list as My Reports).
- **Removed:** the conference membership, baptisms and tithe KPIs, the trend, and tithe and membership by zone, unless the department may see the form they come from (for example Stewardship). A director sees only figures from reports they may see (D41, and the acceptance rule "sees only permitted reports").
- **The D41 proposal** (`docs/p5/HOME_STATS_PROPOSAL.md`) is seeded as each form's Home statistics:
  - by an idempotent seeder that writes only where a form has none, so builder changes are never overwritten;
  - the owner changes them in the builder.
- **A `ratio` kind** joins the D41 kinds: two number fields of one form, each summed over the scope, shown as a percentage on a KPI card. Example: the investiture rate by club, persons invested ÷ members (L167). The builder offers it. The validator checks both fields exist and are numbers, in PHP and TypeScript with shared vectors.
- **The requirement's example** "Youth baptisms from retreats and Youth for Christ" has no field in the youth forms. The youth cards use the baptism fields that exist (`youth_m` a3; `youth_q` b3 and c2). A retreats or Youth for Christ field is a form change the owner requests through the builder (phase 5 flow).
- **Empty state (D23, D52):** a department with no published form sees "No forms are set up for your department yet" and the request button. Ministerial is in this state until `pastoral_evaluation_q` is published.
- **Dual roles:** a director who is also a pastor or zone leader gets "My department" in the scope switch on Home and My Reports (`scope=department`).

**L199. My Reports for a department.**
- **The top:** the five latest sent reports of the own unit: the forms it owns and the sections routed to it (D68).
  - The API gains `unit=mine`: forms the caller's own unit owns, receives or is ticked on.
  - `department=<key>` keeps its meaning: forms that department owns, still within the caller's scope.
- **Filters:**
  - department, default the own unit;
  - year;
  - month, or quarter;
  - status: submitted, or not submitted.
  - The API gains `quarter=YYYY-Qn`: periods whose `ends_on` falls in that quarter, the same rule as `month=` (L193).
- **The roster** is grouped by zone or station (labelled, D38), then district, then that district's forms for the chosen month or quarter. Each form shows its sent report or "not submitted" ("not due yet" before the due date, L194).
  - The API gains one roster for several forms and periods: `GET /submissions/roster?unit=mine|department=&year=&month=|quarter=`. It reuses the zone view's district status (L177).
  - The one-form roster stays.
- **The paper view per district:** at 1440 px, a report opens beside the tree in a side panel. At 390 px it opens the report page.
- **The zone summary:** choosing a zone offers "Zone summary" for each form, the L197 compile with `?zone=`, on screen with PDF and Excel.
- **"Request a new form or a change"** opens the phase 5 request, preset to "change" and that form when a form is chosen, else to "new".
- **Viewers never see drafts.** Someone who sees reports without filling them (Seen by, view all, recipients, zone leaders reading districts) sees sent and returned reports, never drafts. A draft is the district's working copy, not a report yet. A returned report stays visible because it was sent, and its return matters.
- **No giving by name (D2).** The server already cuts it. Tests prove it for every list, the roster, the compile and the Home.

**L200. Announcements.**
- **Compose:**
  - the four phase 1 audiences on `audience_kind`: everyone, departmentals, pastors, officers;
  - an optional attachment (the API accepts one);
  - Save draft, or Publish.
  - The old Pastors/Zones picker on `audience` goes. Old rows stay readable as "legacy".
- **Sent:** only the caller's own announcements (the IT admin sees everyone's, marked with the author). Each shows its audience, draft/published/hidden and "edited".
  - **Edit** changes title and body and marks it edited.
  - **Hide** hides it for every recipient; unhide restores it.
  - **Delete** is soft, after a confirmation.
  - Only the author or the IT admin may act (G2, G3).
- **Hide means for everyone.** A recipient can mark an announcement read, but not hide it for themselves in phase 7.
- **Notifications follow the announcement.** Hide and delete withdraw the recipients' notifications for it; unhide brings them back; edit updates their title and body. A notification opens its announcement.
- **Inbox:** paginated properly (G4), with the attachment shown, and dates in the app language and conference timezone (L187).
- **Who may send:** `announcements.send`, which directors, officers and the IT admin hold today. Zone leaders do not hold it, and the mocks are corrected (G11).
- **Tests:** each of the four audiences reaches exactly its users, in delivery and in the inbox.

## 5. Tests the acceptance needs
- **Pest:**
  - a director sees only permitted forms across the list, grouped list, roster, search, Home, compile and Union export;
  - no giving in any of them, nor in metrics;
  - the compiled totals equal the district reports (tables, matrices, church tables), counting sent reports only;
  - the roster across forms with `month=` and `quarter=`;
  - viewers never get drafts;
  - the ratio kind;
  - the seeded Home statistics never overwrite builder changes;
  - the four audiences;
  - the announcement security fixes;
  - notifications withdrawn and updated.
- **Vitest:**
  - the department filters and their defaults;
  - the roster model;
  - the zone summary model;
  - the ratio card;
  - the audience picker;
  - the Sent actions;
  - nav for a director (and a dual-role director).
- **Playwright:**
  - mocked shots at 1440 and 390, light and dark: department Home, My Reports with the roster, the zone summary, the Union report, Announcements (inbox, compose, sent);
  - one real-API pass on a scratch database: a director's Home, My Reports, a zone summary and the Union PDF and Excel, and an announcement to departmentals reaching a director and not a pastor.

## 6. Work order
1. Backend, contract first:
   - G1–G4, G6–G10;
   - the compiling engine and its endpoints (L197);
   - `unit=mine`, `quarter=` and the roster across forms (L199);
   - viewers without drafts (L199);
   - the department Home (L198): seeded statistics, the ratio kind with the shared vectors, the empty state, `scope=department`;
   - announcements (L200), with notifications following.
2. Frontend, in parallel against the contract:
   - Home;
   - My Reports with the roster, the side panel and the zone summary;
   - the Union report;
   - Announcements;
   - the request preset;
   - nav;
   - G7, G11;
   - Vitest and mocks.
3. Prove: real-API pass and screenshots.
4. Review, verify and fixes.
5. Status, then the last pull request (D88: a pull request every five commits along the way).

**L201. Carried over from phase 6.**
- **Home reminders are capped.** The pastor's reminders card shows the five most urgent items (overdue first, then due soonest) and "See all (N)", which opens My Forms.
  - Reason: the final phase 6 check on real data found 72 owed reports pushing the Home figures off a phone screen, now that My Forms lists every period still owed (L194.8).
- **A form version with no `applies_from` has always applied.** My Forms' earlier-period bound (L194.8) then comes from the user's posting start alone.
  - Reason: version 1 of a seeded form carries no date. Reading that as "from the seed date" hid every earlier period owed on the demo data, while those periods' reports exist.

**L202. Raised by the phase 7 backend.**
- **A viewer never sees a draft on the district screens either.** This covers `GET /districts`, `GET /districts/{id}/overview` and `GET /districts/{id}/quarter`. To a caller who may not fill the report, a period whose report is still a draft looks exactly like a period with no report:
  - it shows `display_status: not_started` and is counted in `missing`;
  - it has no submission id, raw status, answers version or row status;
  - it has no link into the draft.
  
  Those who may fill it keep `draft`, `due_soon` and `overdue`: the district's pastors and associates, and a fill delegate. Sent and returned reports show to everyone as today.
  - Reason: L199 already keeps drafts out of My Reports for viewers. The district screens were the one place a director or officer could still see half-filled work, or that a pastor had started. A viewer acts on "sent or not sent", and the date makes the rest plain.
- **A department's status counts the forms it receives as well as the forms it owns.** That status is `reports_submitted` on its Home and the roster. "Receives" means the department is a recipient of the form or of one of its sections (D68).
  - Reason: a director who receives the district monthly report's sections treats those reports as their own. Leaving them out would show "0 sent" beside a list of sent reports.

**L203. Raised by the phase 7 frontend.**
1. **PDF attachments from a phone wait for the owner.** They need `expo-document-picker`: a first-party Expo SDK 58 package, version 58.0.5, about 113 KB unpacked, with no dependencies of its own.
   - The rule on libraries asks for the owner's yes, so it is not added in phase 7. On a phone an announcement takes a photo attachment; a PDF is attached from a computer.
   - The question is listed for the owner in `INTEGRATION_STATUS.md`.
2. **The settings editor for `exports.assembled_forms` goes.** Its code and strings are removed, because L197 removed the setting.
3. **"Draft" in a Reports status filter is offered only to someone who may fill a report.** They see their own drafts; everyone else does not get the choice.
   - Reason: viewers never see drafts (L199, L202), so for them the choice is always empty.
4. **Tapping an announcement's push notification opens that announcement,** as the in-app notification does (L200).
5. **One announcement is read with `GET /announcements/{id}`**, in the inbox item's shape.
   - **Who may read it:**
     - its audience, while it is published and not hidden;
     - its author and holders of `announcements.moderate`, in any state.
   - Anyone else gets `404`, so a hidden announcement is not confirmed to exist.
   - It does not mark the announcement read; the app still calls `POST /announcements/{id}/read`.
   - Reason: paging through the inbox to find one announcement costs more as the inbox grows, and fails for an old one.
6. **The Home's view switch comes from the dashboard's `context.views`.** It does not come from the postings in `/me`.
   - Reason: the server decides which views a user has, delegations and acting roles included. One source means the switch never offers a view the server then refuses.
7. **Accepted as built:**
   - the Form filter of My Reports, applied in the app over the roster (one department's forms, a small list);
   - My Reports opening on the current year and quarter, with the current year and the four before;
   - the forms the Union report screen offers;
   - the by-zone rings on the department view, counting its own forms.
8. **Form names on charts are readable.** A chart whose bars are forms lays them out horizontally, each name in full on up to two lines.
   - Reason: "Youth Ministries Monthly Report" and "Youth Ministries Quarterly Report" differ only in the middle, so any shortening leaves two bars that read the same.

**L204. Follow-ups to L203.**
1. **The empty Exports group goes.** L197 removed `exports.assembled_forms`, and with it the group's only item.
   - The server drops `exports` from the settings registry's groups. The app drops the group's label and intro strings.
   - The settings screen skips any group with no items, so an empty group never shows as a bare heading.
   - Stored values stay in the database, unread (as L197 says).
2. **`/me` carries the user's views.** The list is `views` and comes from the same server function that fills the dashboard's `context.views`.
   - The app shell reads the views from `/me` (offline, from the stored `/me` of L205). It makes no extra `GET /dashboard` call just to learn them.
   - The Home keeps reading `context.views` from the dashboard it loads anyway.
   - Reason: on shared hosting, building a whole dashboard on every page load for a short list is waste. The server still decides the views (L203.6).

**L205. The app opens offline with the last signed-in user.**
- Found in phase 7: `app/src/lib/auth.tsx` set the user to null when `GET /me` failed for want of a connection (status 0). An offline start with a valid token therefore landed on the sign-in screen.
- **The rule:**
  - The app keeps the last `/me` answer in the offline cache (`app/src/offline/cache.ts`, the store the drafts and the send queue use). It follows whatever protection that store gets later (AGENT_PROMPT: local drafts encrypted on the device).
  - **Offline start, token present:** the app opens with the stored user and shows that it is offline. It refreshes `/me` when the connection returns.
  - **What clears both the token and the stored user:**
    - a `401`;
    - signing out;
    - a `/me` answer whose account is deactivated or rejected. A **pending** account keeps its session, so the person can tap "Try again" on the pending screen, offline too; the server grants a pending account nothing anyway;
    - signing in as another person.
  - **No stored user** (first sign-in on the device, or after clearing): the sign-in screen, with a "no connection" note.
  - **The server cannot answer** (a 5xx, including maintenance): treated like no connection. The app opens with the stored user, shows that the server is unavailable, and retries.
  - **Retry:** `/me` is retried when the device comes back online and every 60 seconds while it stays unanswered. A weak signal can report "online" throughout.
  - **A refused sign-in clears nothing.** Only a 401 on a request that carried a token does.
  - **Permissions:** the stored user's permissions only decide what the app shows. The server still checks every request when it is sent.
- Reason: offline first, from AGENT_PROMPT's performance rules: everything needed to fill and preview a report works with no connection. A pastor opening the app with no signal must reach their drafts. The views of L204.2 then work offline as well.


**L206. The offline store belongs to one person.**
- Found in phase 7: the offline cache and the send queue were shared by everyone who signed in on a device. On a shared phone, the second person's app could show the first person's cached reports. It could also send the first person's unsent changes under the second person's sign-in, recording the wrong person on the report.
- **The rule:**
  - **Personal data is kept per user id:** the cached reports and drafts, My Forms, the stored `/me` and the send queue. Form definitions hold nothing personal and stay shared.
  - The app reads and sends only the signed-in person's items.
  - **Another person's unsent changes** stay on the device, untouched. They are sent only when that person signs in again. The sign-in screen says so: "Unsent changes from <name> are waiting on this device; they are sent when <name> signs in again."
  - **Signing out with unsent changes asks first:** "You have N changes not sent yet. They stay on this device and are sent when you sign in again." Signing out then clears that person's cached server data (it can be fetched again) and keeps their drafts and queue.
  - **A deactivated or rejected account's local data is wiped,** queue included, at the next `/me` that says so (AGENT_PROMPT: "a deactivated account's local data is wiped at the next sync").
  - **Upgrade:** items stored before this change belong to the user of the stored token. They are moved under that user at the first `/me` after the upgrade. With no stored token they are kept untouched and never sent. The app is not in use yet, so this case exists only on test devices.
- Reason: unsent work is never discarded silently (D66 and the offline rules), and one person's reports and edits must never appear as another's (D2, D24, audit).

**L207. Follow-ups to L206.**
1. **A deactivated account's data really leaves the device.** The server deletes a deactivated account's tokens (`UserAdminController::deactivate`), so the app only ever saw a plain `401` and kept the data. The fix comes in two parts.
   - **Server:**
     - Deactivating or rejecting an account still deletes its tokens. It also keeps a record of each deleted token's hash (the hash Sanctum already stores) with the user, the conference, the reason and the time, in a new `revoked_tokens` table.
     - A request bearing such a token answers `401` with code `account_deactivated` or `account_rejected`, instead of the plain `401`.
     - The daily schedule prunes records older than 180 days.
     - Nothing else changes: a password reset or a sign-out still gives the plain `401`, and the data stays (L205).
   - **App:** the app wipes that person's local data, the queue included, ends the session and says "This account is no longer active" when either of these happens:
     - a request with a stored token answers `account_deactivated` or `account_rejected`;
     - a sign-in answers `403 account_deactivated` for the email or phone of a person stored on the device.
   - Reason: AGENT_PROMPT says "a deactivated account's local data is wiped at the next sync". The second path covers a device that was offline for longer than the 180 days.
2. **The send queue goes out by itself,** at sign-in, at start and on reconnect, for the signed-in person only (`app/src/offline/send.ts`). Accepted as built.
3. **Unsent and refused changes show outside the report.** In My Forms and in the Home reminders card, a report with queued changes shows "Waiting to send". One whose changes the server refused (a conflict, a closed edit window, a validation error) shows "Needs your attention" and opens the report.
   - Reason: offline first asks for a clear "waiting to send" and "sent" state. A refused change must not stay hidden until someone happens to open that report.
4. **The app's memory cache is cleared when the person changes.** Accepted as built.

**L208. Follow-ups to L207, and the end of the offline work in phase 7.**
1. **A refused change that can no longer be sent can be resolved by the person.** This covers a report that has been sent or whose edit window has closed. The report's "Needs your attention" panel lists the unsent values beside the report's current values, read-only. It offers two actions:
   - **"Ask to edit"** (the L176 request), where the person may ask. The request lists the changed fields. Once the request is granted, the queued values are sent as usual.
   - **"Discard these changes"**, after a confirmation naming how many changes go. It is the only way queued work is ever thrown away by hand.
   - Reason: unsent work is never lost silently. A change that can never be sent must not leave "Needs your attention" up for ever either, so the person chooses with their values in view.
2. **Waiting and refused reports come from the device's queue**, not only from `GET /my/forms`. A queued report missing from the server's list (an old period, for example) still shows in My Forms, at the top under "Not sent", and in the Home reminders card. Its title and period come from its cached copy.
3. **Rejected at sign-in wipes too.** A sign-in answering `403 account_rejected` for a stored person's email or phone wipes their data, like `account_deactivated` (L207.1).
4. **Accepted as built:**
   - My Forms opens on the tab that holds a refused report.
   - Home lists refused reports first, then sent reports with queued changes.
   - A signed-out person's stored record keeps name, email and phone, for as long as any of their data is on the device.
   - Choosing "theirs" for every conflict clears the queue.
5. **Phase 7 closes the offline-per-person work here.** Encryption of the local store and the app lock with fingerprint, face or PIN (AGENT_PROMPT, phones) stay with the security work of a later phase. `INTEGRATION_STATUS.md` lists them.

**L209. Settling L208.**
1. **A queue against a sent report is never sent by itself.** It goes only through **"Review and send"**: the normal edit mode with the queued values applied and the L182 review before it is sent. That action shows when the person may edit.
   - The automatic send (L207.2) is for drafts alone.
   - Reason: an edit to a sent report is a recorded change that others have already read. The person meant to change a draft, so they should see the change and its warnings before it goes onto a sent report.
2. **A queued edit that changes nothing clears that queue.** The server answers `422 no_changes`, the report already holds the values, and the report leaves "Needs your attention".
3. **A sent report never offers "Preview & submit".** It is checked and fixed if it does.
4. **Unsent numbers use the grid's number format** (thousands separators and the field's decimals).
5. **The "Not sent" card shows on every Home view** for a person with queued items, not only the district view, alongside the zone and department views.
6. **Accepted as built:** "Ask to edit" carries the changed fields. "Discard these changes" is counted, confirmed and limited to that report. "Review and send" is the normal edit mode, so it sends `POST /submissions/{id}/edits` with the `base_version` of the report as the person reviewed it, not the queued one. `PUT` refuses a sent report (`422 report_sent`). The contract says so.

**L210. Decided after the phase 7 review.**
1. **An answer belongs to the session that asked.**
   - The app records the token and the person before each request, and acts on the answer only if both are still the ones stored. The answers this covers: a `401`, a wipe code, a `/me`, a cache write, a queue write and a queue clear.
   - A request that ends after a change of person does nothing to the new person's session or data.
   - Every request has a time limit: 30 seconds, and 120 seconds for uploads and PDF or Excel downloads. A request that runs out of time counts as no connection.
   - Reason: on a weak signal a request can hang for minutes. That is long enough for one person to sign out and another to sign in on a shared phone (L206).
2. **A compiled report has no declaration or signature section.** The zone summary and the Union report leave out the form's declaration and signature sections (D3). They carry the note "Compiled from N of M district reports" instead.
   - Reason: no one declared the compiled sum, so printing "I declare that the information above is correct" over it would be false.
3. **A server that cannot answer while someone fills a report counts as no connection.** A `5xx`, maintenance included, queues the change (L205).
4. **A plain `401` signs the person out on screen at once,** not only in storage. The guard in item 1 applies.
5. **"The report already holds these changes"** is said only when the report's values really equal the queued ones. An empty dry run alone is not enough, because sections the person may not see and keys renamed by a newer form version also come back empty.
6. **A refused queue on a report the person can no longer open** (403 or 404) still shows its panel from the cached copy, with Discard.

**L211. Decided after the phase 7 API review.**
1. **Only a report's active blocks count, and only they print.**
   - The compile uses the same rule as the metrics and the completeness check (`Blocks::activeKeys`). A report sent as whole-district counts only its district block, and a per-church report only its church blocks, wherever values were left over from the other mode.
   - A single report's paper prints its active blocks only.
   - Reason: otherwise leftover values from the other mode double the compiled totals and contradict the Home.
2. **A save is checked again after the report is locked.** A save that finds the report already sent then answers `422 report_sent` and writes nothing. This applies to the `PUT`, the church row `PATCH` and the queue.
3. **A department Home is `empty` only when the department neither owns nor receives any form** (L198, L202).
4. **"Open" has one meaning:** the L201 rule (`firstApplies`), shared by the roster and the Home.
5. **The admin announcement routes answer `404`** to a sender for another author's announcement, as for an id that does not exist (like L203.5).
6. **A compiled report leaves out every section meant for one report's own handling.** That covers the declaration and signatures (L210.2), sign-off, and office-use review panels such as land_q's "FOR CUC OFFICE USE".
7. **Rate limits on the heavy routes.** The compiled PDF and Excel and announcement uploads have a per-user rate limit. Reason: shared hosting has little CPU.
8. **Attachments in any state.** An author, or a holder of `announcements.moderate`, may download the attachment of an announcement in any state (as with `GET /announcements/{id}`).
9. **No figure sources means no figures, not a refusal.** With no figure sources configured, `GET` church figures answers an empty list to those who may see figures, not `403`.
10. **`app_notifications` gets the conference global scope,** like every tenant table (core rule). Scheduled jobs that run outside a conference set the conference explicitly.
11. **No deprecated library calls.** The brick/math calls use their current names, and the constraint narrows to `^0.14`. This adds no new library.

**L212. Closing L210.1.**
1. **The session guard covers every write that follows an answer,** across the whole app, not only the paths L210 named. Submit, return and every other action leave the in-memory cache untouched when the person has changed.
2. **A late failed save keeps its owner's name with it.** The change goes to the original person's queue, and their stored record (name, email, phone) is kept or restored. The sign-in note and the next sign-out question then name them.
3. **A sign-in answer that is not JSON** (a captive portal, for example) counts as no connection.
4. **`GET /announcements/{id}` carries `state`:** `draft`, `published` or `hidden`. The app marks an announcement read only when it is `published`.

**L213. Decided after the phase 7 real-API check.**
1. **Lists and charts name a form by its display name.** The paper keeps its own title.
   - The builder refuses a display name already used by another form in the conference.
   - Reason: youth_m and youth_q share the paper title "YOUTH MINISTRIES REPORTING ACTIVITIES", so two bars and two roster rows read the same.
2. **Charts carry their numbers.**
   - "Submitted vs expected" bars show their counts.
   - Line charts thin their month labels on a phone, as bar charts do (L194).
3. **Loading never reads as empty.** While a list or card is loading it shows a skeleton, never "No reports yet".
4. **One offline banner per screen.**
5. **The Home must be fast.** The real-API check timed a director's Home at about 9 seconds on an idle machine, and far more under load. That is beyond the app's 30-second limit on shared hosting.
   - The target: every Home (`GET /dashboard`, any role) answers in under 1 second of server time on the demo data on the development machine.
   - It is kept by a test that fails above the budget on the test seed.
   - The fix is found by profiling, not by guessing. The query count is already within budget, so the cost is elsewhere.
6. **`PUT /admin/announcements/{id}` answers the full announcement shape,** `edited` included.
7. **Accepted:**
   - The church monthly paper starts its table on page 2, as the paper's own layout does.
   - The pastor's district Reports screen has no status filter, so "Draft only for those who fill" (L203.3) applies to the screens that have one. It is proven by tests, not in the browser.

**L214. Closing the L213 round.**
1. **The Home speed target is met once the figures are in the database's memory.**
   - Measured on the scratch demo database: every view answers in 0.3 to 0.6 s of server time once warm (department, officer, zone, district).
   - The first read on the development machine takes 2 to 7 s. That comes from XAMPP's 16 MB InnoDB buffer pool (MariaDB's own default is 128 MB), which empties within a second, so each Home reads its pages from the hard disk again.
   - The team does not change the owner's XAMPP setup. The owner may raise `innodb_buffer_pool_size` in `D:/XAMPP/mysql/bin/my.ini` and restart MariaDB.
   - `docs/deployment.md` gets a check that the host's pool is at least 128 MB.
   - The Pest timing test (budget 2 s on the test seed) guards against gross regressions.
   - Reason: production is a hosted MariaDB whose pool is the host's, not XAMPP's default. The code fix removed the large read, which was about 20,800 metrics rows by conference. What remains is disk speed on this machine.
2. **No covering index and no figures cache now.**
   - A covering index on metrics roughly halved disk reads but stayed over 1 s cold here. The submissions lookups only use it when forced.
   - A cache of the figures risks showing stale figures.
   - Both are revisited in the performance pass (L101) with production-sized data and the real host's numbers.
3. **Display names reach the remaining lists.**
   - Where:
     - the form review queue and the builder's request lists carry `display_name` beside `name`;
     - intervention answers carry it too;
     - the app's lists name the form with `formName()`.
   - In-app and push notification texts name a form by its display name, falling back to its title. Reason: a message must say which report it means, and youth_m and youth_q share one paper title.
   - Unchanged, so that they match the paper (D9, D30): the paper, its PDF and Excel, and the QR verification page.

**L215. After the follow-up API review.** The review found no blockers and approved with nits.
1. **A display name lists one form only, and that holds in the future too.**
   - The check compares the name with every other form's listing name in the conference:
     - its display name, else its title;
     - for the version that governs today, for every published version that applies later, and for every version in review.
   - It runs both ways. A form whose title equals another form's listing name is refused too, unless it sets its own display name.
   - Names are compared after NFC normalisation, ignoring case and extra spaces.
   - Reason: church_monthly's version 2 (applies 2027-01-01) changes its listing name on 1 January. A check against today's name alone would let two forms list the same then. That is the exact case L213.1 fixes.
2. **Reporting has a start date.**
   - A conference setting, "Reporting starts on" (`reporting.starts_on`, a date, empty by default).
   - A period that ends before it is not expected:
     - it is not counted missing on the Home, the roster across forms or the district screens;
     - it is not owed in My Forms;
     - it gets no reminder or overdue notice.
   - A report sent for such a period still shows, and counts as both expected and sent.
   - The demo leaves it empty, so nothing changes there. The deployment checklist sets it to the go-live date.
   - Reason:
     - Under L211.4, a seeded form with no `applies_from` has always applied. On the first day in production, every Home would show each unsent period of the year so far as missing, for every district.
     - The go-live date is a CUC fact, so it belongs in settings (rule 10). It does not belong in the form definitions, which L201 keeps free of a seed date.
3. **The department Home's zone filter gets a test.** The test uses metrics in another zone and in a district that is no longer listed, and checks that neither reaches a figure. Reason: the L213.5 rewrite moved that filter into PHP, and no test read anything but the whole conference.
4. **Small fixes:**
   - The backup reminder notifies each conference's IT admins under their own conference.
   - `GET …/compiled` (JSON) gets the same rate limit as the PDF and Excel, because it runs the same compile.
   - My Forms calls `Form::firstAppliesOn()` instead of its own copy of the rule.
5. **Left as they are:**
   - The label overlay that runs twice and the query budget shared across roles go to the performance pass (L101).
   - There is no lock on two publishes at the same moment. Only the IT admin publishes, and a clash is very unlikely.
   - The 2 s timing test stays, at about four times the slowest Home.

**L216. After the follow-up app review.** The review asked for changes: one major finding, three minor ones and six nits, all fixed in phase 7.
1. **The by-form chart and the donut subtitle name a form by its display name** (L213.1). The mocks send the paper title in `form_title` and the display name in `display_name`, as the API does. That way a screenshot can no longer hide the gap.
2. **On the web, a tab notices when another tab signs out or signs in.**
   - Each tab listens for storage events on the token and the offline owner. When the token differs from the one this tab holds, the tab ends its session: it clears the owner and the query cache and goes to sign-in, or reloads `/me` for the new person.
   - A 401 on a request with no token, while this tab still has an owner, also ends the session.
   - Reason: tabs share localStorage. Without this, a tab could keep the last person's figures on screen, including members' giving (D2), or send that person's queued changes with the next person's token.
3. **Downloads are guarded like every other answer.**
   - A report file asked for by one person is dropped if the session changed before it arrived.
   - A 401 there ends the session, as everywhere else.
   - On a phone, the file goes into an exports folder of the cache. It is deleted once the share sheet closes, and the folder is emptied at sign-out and at a wipe. This also covers the table export.
   - Reason: a PDF can hold giving by name, and L207 requires everything of a person to leave the device.
4. **A wiped account gets nothing back.** The app keeps, in memory, the ids of accounts wiped in this run. A late failed save for one of them is dropped, not queued, and does not restore that person's record.
5. **Small fixes:**
   - The "choose a new password" prompt acts only for the session that asked.
   - The report poll ends a refused session and drops an answer for a changed session.
   - The save chain catches a storage failure and shows "failed".
   - An announcement opened from a notification is marked read from its own `state`, without waiting for the inbox.
   - The KPI and by-form counts use the language's number format.
   - The report panel shows an error state, not a second offline banner.
6. **Queries that read through the offline cache use TanStack's `networkMode: 'offlineFirst'`.**
   - Then a query opened after the connection drops on the web still runs once, and shows the stored copy instead of a skeleton that never ends.
   - An e2e case covers it with the browser set truly offline (`context.setOffline(true)`).

**L217. Offline on the web.**
1. **The phone app is the offline client.** D13, and Offline first, speak of drafts and the queue on the phone. A native build carries every screen, so all of it opens offline.
2. **On the web, a tab already open keeps working offline.** After sign-in, while online, the app loads the scripts of the screens a person needs to fill and preview a report. It uses a dynamic `import()` of the route files (`app/src/lib/screenScripts.ts`). That is plain JavaScript, which Metro splits into the same scripts, so it needs no library.
   - Not `router.prefetch`: tested in an exported build, it downloaded nothing. The signed-in shell is a `Slot`, which renders only the focused screen.
   - It runs 1.5 s after the shell shows, on the web only, once per page, signed in with `/me` answered and online.
   - A failed fetch is tried again at the next change of connection or sign-in.
   - It mounts no screen and calls no API.
   
   Those screens are:
   - Home and My Forms;
   - the fill screen and its preview;
   - the report page;
   - Announcements.
   
   A tab that loses its connection can then open any of them. Before this, a screen never opened in that tab gave a blank page.
3. **A tab reloaded offline is left for later.** The web app opening after a reload with no connection needs a service worker. That is the hosting part of the performance pass (L101). It will be written by hand, without a library.
   - It caches the app's own files only, never an API answer, because answers can hold giving by name (D2).
   - A new release replaces the old files.
   - Reason: a service worker that caches the wrong thing, or never lets go of an old version, is hard to undo on every browser that has it. It deserves its own design and tests, not a corner of phase 7.

**L218. L215 as built.**
1. **Accepted as built:**
   - A draft that is not in review holds no name. If two drafts pick one name, the first sent for review keeps it, and the other is refused at submit or publish.
   - An import whose title collides keeps that title, with the `display_name_taken` warning. Its draft must get a display name before it saves.
   - Saving an empty start date removes the stored row, so the empty default applies again.
   - My Forms keeps the current period.
   - The quarterly send gate no longer asks for months before the start date.
2. **Left as they are, on purpose:**
   - The one-form roster (`GET /submissions/roster?form=`) ignores the start date. It shows a period the person chose, and "not submitted" for that period is true.
   - So does the officer's manual reminder, which is an explicit action.
3. **The JSON compile gets its own count:** 30 a minute per user. The PDF and Excel keep 10 a minute between them.
   - Reason: the zone summary screen loads the JSON each time a director opens a zone or form. With one shared count of 10, browsing ten zone summaries would refuse the next download, while the files are the heavy part.
4. **The builder shows `display_name_taken` on its field.** That field is the display name, or the title when the answer says `field: "title"`. The message reads "Another form already lists under this name. Choose another." It replaces the generic error.

**L219. After the second real-API check.** It confirmed these:
- the compile is not doubled and its sections are cut;
- display names everywhere;
- the reporting start date sets and clears;
- announcements;
- the builder's name refusal;
- two tabs.

It found one gap:
1. **A report never opened on the device is never a blank screen offline.**
   - Today, the fill screen with no stored copy shows only the offline banner, a copy of the layout's, and nothing else.
   - Instead it shows an error state: "This report is not saved on this device yet. Connect once to open it." with Retry.
2. **My Forms keeps the reports due next ready for offline.**
   - While online, after My Forms loads, the app stores the reports the person is likely to fill next, so they open offline. Those are the drafts and returned reports among the ten most urgent items (overdue first, then due soonest), with their form definitions.
   - Rules:
     - It fetches them one at a time, in the background.
     - It stores them under the person's own store (L206).
     - It runs at most once per My Forms load and skips copies already stored at the same version.
   - Reason: Offline first says a person can fill and preview a report with no connection. A pastor who opens My Forms in town and then travels must find the next reports on the phone.
   - Ten keeps the data small on a phone plan.
   - A report with no draft yet still needs one connection to open, and the message says so.
3. **The "Reports submitted" KPI tone is checked.** On the youth Home the card read "35 on last year" in the warning colour. The frontend confirms that the tone follows the sign of the change, a fall in warning colour, and that the wording is clear. If it is right, it stays.
4. **Home timing.** The first youth Home after the scratch server started took 22–24 s; later calls took 0.3–5 s.
   - Not reproduced. The built-in PHP server answers one request at a time, so a timing taken while the app's own Home requests are in flight queues behind them.
   - The backend's measurements with an emptied buffer pool in a fresh process were 3–7 s (L214.1).
   - The production check stays in `docs/deployment.md`.
5. **Accepted as not proven live, because Pest proves them:**
   - the 429 of the rate limits;
   - a fresh notification's display-name text;
   - the Draft option for a filler (no pastor screen has a status filter, L213.7);
   - a report where the two filling modes disagree.

**L220. L219 as built, and the same gap on other screens.**
1. **No screen is blank offline.** These screens show only the offline banner when a load fails offline:
   - Home and My Forms;
   - Reports and Union reports;
   - Notifications and Sign-off;
   - Churches and Backups;
   - Users and Structure.
   
   Since L213.4 hides a screen's banner under the layout's, any of them with no stored copy shows nothing. Each now shows an error state: "This page is not saved on this device yet. Connect once to open it." with "Try again".
   - The heading and the button are the app's usual ones ("Something went wrong", "Try again"). Reason: one error pattern across the app.
2. **`GET /my/forms` sends each item's `answers_version`** (additive), so the L219.2 store skips a copy it already holds at that version.
3. **Accepted: mutations run with `networkMode: 'always'`.** TanStack pauses mutations offline by default, so an offline save could miss the send queue and later send itself, against L209. With `always`, an offline save fails at once and goes to the queue, as L210.3 intends.
4. **Members' giving and the offline store: decided in phase 11.** The L219.2 store reads report details the person has not opened. No form filled today has a giving section. When the church treasury forms with giving by name come (phase 11, D2), that phase decides one of these:
   - those forms are left out of the store;
   - or the store marks its reads, so the audit records "stored for offline" and not "viewed".

**L221. L220.1 as built.**
1. **A read the browser holds counts as not stored.** When the browser itself reports offline, TanStack holds a query with no error, and a screen showed a skeleton, nothing, or a false empty message such as "no churches". A held read with no stored copy now shows the same not-saved state as a failed one (`app/src/lib/loadState.ts`, `LoadNotice` in `app/src/ui/states.tsx`).
   - Reason: a false "no churches" is worse than a blank screen, because a person believes it.
2. **The same state on the panels as well:** the department and district report lists, the report and paper panels, and the announcements Inbox and Sent.
3. **Accepted:** a district's Home keeps its stored forms under the banner, rather than the not-saved message.
4. **Accepted:** "Try again" on a held read waits for the connection, and the read then resumes by itself. The button stays for a failed read.
5. **The admin and builder screens follow in the performance pass (L101), before the full run (D85).** These are settings, terminology, translations, teams, reference, system, the form lists, requests, reviews and staff.
   - Reason: they are used at a desk by the IT admin and the form builders. Every action on them is a server write, so offline they can do nothing, and the layout's banner already says the device is offline.
   - The people who travel, the pastors, treasurers, directors and officers, are covered now.
   - It is a small change on each screen with the shared `LoadNotice`, recorded here so it is not lost.
