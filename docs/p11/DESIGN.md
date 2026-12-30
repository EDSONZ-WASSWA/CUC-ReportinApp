# Phase 11 design: the church treasurer's weekly flow and roll-ups

The goal (`docs/AGENT_PROMPT.md`, phase 11): the church treasurer's weekly entry becomes the single source of tithe and offerings on every report and dashboard.

The gap map of 29 December 2026 (read-only, on `p9/admin-console`) found what exists:
- the treasurer role, registration and the pastors' approval API (D37);
- sign-off (D3), the giving guard and its audit (D2), weekly periods, and Friday and Saturday reminders;
- the targets API, attachments with checksums, warnings acknowledged by id, and `prev()` and `countdistinct()` in the formula language;
- the `metrics` table with `DECIMAL(20,4)` and a currency;
- the phase 3 sample treasurer screens.

It found what is missing:
- the weekly form definitions and the givers list;
- the deposit slip rule, the cross-checks and the roll-ups;
- the Executive Treasurer's workspace, the auditor role and the targets screen;
- the app screen for treasurer approvals, which has the API but no screen.

The "Ask first" items:
- **Q6:** answered by D63 (one treasurer and one assistant).
- **Q15:** answered by D59 (annual is a real cycle).
- **Q20:** answered by D91 and D92 (every fund, switchable; half the combined offering stays).
- **Q36:** answered by D93 (name and gender; the treasurer proposes a merge, the pastor confirms; history stays with the church).
- **D1, the weekly form contents:** **not answered.** D1 says to ask the owner and "never copy them from the photos alone". D89 leaves paper-form content with the owner. L300 sets out how phase 11 is built without guessing them.
- **Q29, the legal advice on giving data:** not answered. D47's provisional defaults are built as settings, and nothing is anonymised until the owner confirms (L303.6).

L-numbers L300 onwards are kept for phase 11. L266–L299 are phase 10's, which is built at the same time.

## 1. What exists and what changes

| Duty | What exists | What phase 11 adds |
|---|---|---|
| Treasurer accounts | Role, self-registration, the pastors' approval API (D37) | The pastors' "Treasurer approvals" screen (L301) |
| Weekly forms | Weekly periods, church subjects, `filler: treasury`, `requires_sign_off` | A proposed weekly report with cash book, statements, cash declaration and deposit slips, published only on the owner's word (L300, L302) |
| Givers | Sample code only | The givers list with consent, merge and rights (L303) |
| Funds | `money.fund_columns`, empty | Every fund on the papers, each switchable, with its kind and the 50% rule (L304) |
| Sign-off | Treasurer on send, pastor confirms | The D63 send lock, the deposit slip before the pastor confirms, and the Official Use block (L305) |
| Cross-checks | Formula warnings acknowledged by id | Declaration against cash book, receipt sequence, usual range, statement balance (L306) |
| Roll-ups | `metrics`, same-period suggestions (D72) | Final weekly totals, read by monthly, quarterly and annual forms and dashboards, from a church's start date (L307) |
| Derived reports | None | The tithe and offering register (#19) and the Sabbath collections analysis (#20), generated from the weekly data (L308) |
| Executive Treasurer | A sample view | Her workspace: ledgers, trust and local, remittances, reconciliation, exceptions, trends, statements, exports, targets (L309) |
| Auditors | None | The auditor role, assignments, findings, corrections, "Audited", the audit report and the visit list (L310) |
| Privacy | `privacy.policy` | The D47 notice, consent, retention settings and the giver rights flow (L303) |

## 2. Lead decisions (D89: decided by the Lead, for the owner's review)

**L300. How phase 11 is built without the owner's weekly contents (D1).**
1. **The forms are a proposal, not a release.** The weekly report is written as a proposed definition, `church_weekly`, transcribed from the cash book (#17) and the cash declaration (#18) as INVENTORY reads them, with every open P-question marked in the definition and in section 3 below.
   - It lives in `api/database/forms/proposed/church_weekly.json`.
   - `FormSeeder` does not publish it.
   - A separate `ProposedFormsSeeder` loads it into test databases and screenshot databases only. It refuses to run in production, and refuses a live database name, as the e2e fixture does.
2. **What waits for the owner.** When the owner and the Executive Treasurer have worked through section 3, the Lead updates the definition. Publishing it is then one step: the definition moves to `api/database/forms/` and `FormSeeder` publishes it, or the IT admin imports it in the builder. Until then, no church can fill a weekly report in production.
3. **Everything else is built for real.** That covers the givers list, funds, sign-off rules, cross-checks, roll-ups, derived reports, the Executive Treasurer's workspace, auditors and the screens. None of it depends on the cells that are still open: they read the definition, not hard-coded columns (CLAUDE.md: forms are data).
4. **Tests.** The tests run on the proposed definition. A change to it after the owner's answers re-runs them.

**L301. The pastors' "Treasurer approvals" screen (D37).**
1. **Who sees it.** District pastors and associates see the pending treasurer and assistant treasurer registrations for their own district's churches, through the existing `/treasurer-registrations` API. They can approve or refuse, with a reason on a refusal.
2. **Where it is.** A card on the pastor's Home while any registration is pending, and an entry in the pastor's menu.
3. **Rules.** D63's limit (one treasurer and one assistant per church) is enforced by the API. A second treasurer for a church is refused with `treasurer_seat_taken`, and the screen says who holds the seat.

**L302. The weekly report: one form per church per Sabbath, in four parts.**
1. **One report.** The cash book, the local funds statement, the cash declaration and the deposit slips are one weekly report, not separate forms.
   - The papers are separate sheets, but they describe the same Sabbath's money.
   - As one report, the cross-checks between them are ordinary checks, the treasurer sends once, the pastor confirms once (D3), and the Executive Treasurer reads one record.
   - The print keeps the papers' shape: the cash book is a landscape A4 page, and the declaration a portrait A4 page (D44), each as on paper, with "Confirmed by … on …" in place of the signatures (D3).
2. **The cycle.** Weekly: one period per Sabbath (`PeriodService`), with `calendar.week_start` as set.
3. **Subject and filler.** The church is the subject, the filler is treasury, and the report requires sign-off.
   - The treasurer and the assistant both fill it (D63).
   - The district pastor and the associates read it.
4. **Members' giving.** The cash book section is marked `personal_data: "giving"`, so GivingAccess guards and audits it (D2), and the IT admin's intervention view masks names (D69).
5. **New field types for the definition schema** (written into `docs/form-definition-v2.md` by the Lead):
   - **`giver`:** a table column whose value is `{giver_id, name, gender}`, picked from the church's givers list (L303). The name and gender are stored with the row, so a later correction or merge never rewrites a sent report. A row can instead be marked "Loose cash", meaning money given with no name (the paper's sample has this).
   - **`columns_from: "money.fund_columns"`:** a table's money columns come from the fund list. They are expanded into real columns when the version is published, so a published version never changes when the setting changes. A fund switched on or off appears in the next published version (D45: no data is lost).
   - **`sign_off_requires`:** a list of conditions the pastor's confirmation needs, starting with `attachment:deposit_slip` (L305.2).
   - **`checks[].server`:** a check the server runs at the dry run and at send, for the two checks a formula cannot express (L306).
   - **`source.rollup`:** a number field filled from the treasury totals (L307).

**L303. The givers list (D32, D93, D47).**
1. **What is kept.** Each giver row holds:
   - the church;
   - name and gender (D93) only;
   - a normalised name for search;
   - the notice version and the time the giver was told and agreed (D47);
   - who added it;
   - `merged_into_id`;
   - `anonymised_at`.

   No phone and no age group are kept. The table has `conference_id`, its global scope and soft deletes.
2. **Adding and finding a giver.**
   - The treasurer types and the church's matching givers appear (type-ahead).
   - "New giver" first lists similar names: the same normalised name, or a small edit distance, as the sample's `similarNames` does. It then asks the treasurer to confirm that the giver was told the notice and agreed. The notice text is shown in the app language.
   - A giver is never shared between churches.
3. **Who sees the list.** The D2 roles for that church: its treasurer and assistant, the district's pastor and associates, the officers, and auditors assigned to the church (D51).
   - Every list or export view is audited as `givers.view`.
   - Type-ahead searches are audited once per person, church and hour, so a typing treasurer does not write one row per key.
4. **Duplicates (D93).**
   - The treasurer proposes a merge (keep A, merge B into A).
   - The district pastor or an associate confirms or refuses it.
   - On confirmation, B points to A, and the list and future picks show A.
   - Sent reports keep the name they were sent with. The ledgers and the register (#19) count B's past rows under A.
   - Every step is audited.
5. **A giver who moves church (D93).** Their history stays with the old church. The new church adds them as a new giver. There is no transfer function.
6. **Privacy rights and retention (D47, provisional).**
   - **The notice.** The setting `privacy.giver_notice` holds the notice in English and Luganda. It starts as a neutral placeholder that names what is kept, why, who sees it and for how long, marked "to be replaced by the owner's approved text" (Q29). Each change makes a new notice version.
   - **Access and correction requests.** D47 names the IT admin, but D2 says the IT admin never sees giving by name. D2 wins.
     - The IT admin logs the request: the giver's name and church as the requester gives them, and the type, access or correction.
     - The church's district pastor, or an officer, carries it out: an export of everything held about that giver (their list entry and every row of theirs, with dates and amounts) as PDF and Excel, or a correction of the list entry.
     - Each step is audited.
     - This conflict is listed for the owner.
   - **Retention.** The setting `privacy.retention` holds one value per record type. The default is `giving_rows`: 7 years after the year they belong to, then anonymised (the name removed, the amounts kept in the totals).
     - The monthly job `privacy:retention` reports what it would anonymise and does nothing until the setting `privacy.retention_confirmed` is true, which only a system owner can set (D47: "nothing is anonymised until the owner confirms").

**L304. The fund list (D91, D92).**
1. **The seeded funds.** `money.fund_columns` is seeded with every fund on any paper, in the cash book's order first, each active:

   | Key | Label | Kind | Group | From |
   |---|---|---|---|---|
   | `tithe` | Tithe | trust | | #17, #19, #20, `monthly_financial` |
   | `camp_meeting_offering` | Camp Meeting Offering | trust | | #17, #19, #20 |
   | `sabbath_school` | Sabbath School | combined | combined_offering | #17, #19 |
   | `birthday_thanks` | Birthday Thanks | combined | combined_offering | #17 |
   | `divine_offering` | Divine Offering | combined | combined_offering | #17 |
   | `thirteenth_sabbath` | 13th Sabbath | trust | | #17, #19, #20 |
   | `gc_session` | GC Session | trust | | #17 |
   | `kireka_hospital` | Kireka Adventist Hospital (Eddwaliro) | trust | | #17, #19 (KAH), #20 |
   | `prime_radio` | Prime Radio | trust | | #17, #19, #20 |
   | `camp_meeting_expense` | Camp Meeting Expense | local | | #17, #19 |
   | `hope_channel` | Hope Channel | trust | | #19 ("Hope Cha") |
   | `hope_tv` | Hope TV | trust | | #20, `monthly_financial` |
   | `cuc_media_center` | CUC Media Center | trust | | #20 |
   | `adra` | ADRA | trust | | `monthly_financial` |
   | `local_offering` | Local Offering | local | | #19 |

   - "Hope Channel" and "Hope TV" are probably one fund. Both are seeded, so nothing is lost, and the IT admin switches one off once CUC confirms (D91).
   - The kind of the last five is the Lead's reading and needs the owner's check, because #17's "Trust Funds Remitted" block does not list them.
2. **Local columns.** The cash book's blank columns (P49) are local funds a church adds itself. The setting `treasury.local_columns_max` (default 4) allows that many church-defined local funds, each named by the treasurer and approved by the pastor. Their totals are local, never remitted.
3. **The 50% rule (D92).** The combined offering is the sum of the `combined` funds.
   - The setting `money.combined_local_pct` (default 50) is the share that stays in the local church budget (LCB). It is shown as "Combined Offering (LCB) 50%", as on the paper.
   - The rest goes into "Trust Funds Remitted" as "Combined Offerings − 50%".
   - Sums use brick/math with `DECIMAL(20,4)`.
   - If the split leaves a remainder at the fourth decimal, the remitted share is rounded half up and the local share is the rest, so the two always add up to the whole.
4. **Labels.** Labels are settings, with their Luganda in the translation overlay (D43). Nothing names a fund in code.

**L305. Sign-off and the send lock (D3, D63, D13).**
1. **The D63 send lock.** When the treasurer or the assistant has sent the week's report, the other can no longer send it (`409 already_sent`, naming who sent it). Both can still edit it in the edit window. The report records who filled, sent and edited it (D24 as built).
2. **The deposit slip.** The treasurer may send without a slip, because the bank may be reached on Monday. The report then shows "Deposit slip missing".
   - The pastor's confirmation is refused until at least one slip is attached (`409 deposit_slip_required`). This follows the paper's note: "should sign after the deposit slip is attached".
   - Each slip holds a photo or PDF (the existing attachment rules: 5 MB, a checksum), the banking date and the amount.
   - Several slips are allowed.
3. **Final.** A report is final only when both have confirmed (`finalised_at`). Only final reports feed the roll-ups (L307).
   - An edit clears the confirmations, as built, so the week drops out of the roll-up until it is confirmed again.
4. **The Official Use block.** The cash book's "Received by … Date … Receipt No." is filled by the Executive Treasurer's office, as a record that the conference received the remittance. It is not a payment (D12).
   - It is stored on the report as `conference_receipt` (by, date, receipt number). It is printed in that block.
   - It never re-opens the report or clears its confirmations.
5. **Late banking.** If no slip is attached within `treasury.banking_days` days of the Sabbath (default 3), the week appears on the exceptions list (L309) as late banking. Prints and exports never say "late" (D53).

**L306. The cross-checks (D13).** Every check is a warning that must be acknowledged with a note before sending (the existing warning ids). A failed check also appears on the exceptions list for the Executive Treasurer and the auditors.
- Warnings, not refusals, because a treasurer who finds a counting difference on Saturday night must still be able to send it, and say why.
- The checks:
  1. **Declaration against cash book.** The cash book's total equals the declaration's total cash, plus other currencies in UGX, plus cheques, EFT and mobile money. A formula check.
  2. **Total bankings.** Total bankings equals total trust funds plus total local funds, as the paper prints. A formula check (P58).
  3. **Receipts.** Every receipt number in the week is distinct (`count = countdistinct`). The lowest follows on from last week's highest (`min = prev(max) + 1`).
     - A new receipt book breaks the run. The treasurer then acknowledges the warning with the note "new book", and the next week checks from there.
     - Formula checks, written in the shared vectors.
  4. **The statement.** Balance brought forward is last week's balance at the end of the week (`prev`). The end balance equals cash in hand plus cash at bank.
     - In a church's first week, brought forward is typed. That is the opening balance (Q41's part for balances).
     - Formula checks.
  5. **The usual range.** A server check. For each fund's week total, the median and the median absolute deviation over the church's last 12 final weeks are worked out.
     - A total outside the median ± 4 × MAD, and also more than double or less than half of the median, gives a warning.
     - It needs at least 6 past weeks, and otherwise stays silent.
     - The 12, 6, 4 and the halving and doubling are settings (`treasury.usual_range.*`).
     - The app shows this warning at the dry run before sending, because a phone offline has no history.

**L307. Roll-ups: weekly into monthly, quarterly and annual.**
1. **When it is written.** When a weekly report becomes final, its per-fund totals are written to `treasury_week_totals`. Each row holds the church, the Sabbath date, the fund key, the kind, the amount as `DECIMAL(20,4)`, the currency, the submission id and the version.
   - When an edit clears the confirmations, its rows are marked not final.
   - A new confirmation writes them again.
   - Nothing is summed in floating point.
2. **Monthly, quarterly and annual figures** are sums over the final weeks whose Sabbath falls in the period, by the fiscal calendar, in one query. A weekly total is never summed twice, and no scheduled job is needed.
   - A Sabbath is counted in the month in which it falls.
3. **Which forms are filled.** A number field marked `source.rollup` (a fund or kind, an aggregate and a period part) is filled by the server from those sums:
   - `church_tithe_q` `m1_remitted`–`m3_remitted`;
   - `stewardship_q` tithe and offering;
   - `church_monthly` year-to-date columns;
   - `monthly_financial`;
   - the dashboard figures (D81's setting, which gains `treasury.*` sources).
4. **A per-church start date.**
   - The field is filled and locked only for a church whose `treasury_live_from` date has passed. The IT admin or the Executive Treasurer sets that date per church, and it is empty by default.
   - Before that date, the figures are typed as today. Churches start one by one, and a pilot does not change anything for the others.
   - When a period starts on or after the date, the field shows "from the treasurer's weekly reports: 3 of 4 Sabbaths confirmed" until every week is final. The report can still be sent with a note.
   - The changed definitions take the new `source` keys as a new version, which their owner units approve in the builder (L162).
5. **Acceptance.** Tests sum known weeks into months, quarters and years exactly, in two currencies. They cover a Sabbath on the 1st and on the 31st, a fiscal year that does not start in January, an edit taking a week out of a sum, and the prefilled fields of each downstream form.

**L308. The register (#19) and the analysis (#20) are generated from the weekly data, not filled.**
1. **The register (#19).** The tithe and offering register is a per-member report. It has one row per giver (merged givers counted once), with their totals per fund for the period. It is read-only, from the final weekly reports, under the D2 guard and the giving audit.
   - It prints as the paper does, with the giver's gender in "Sex".
   - "Age" stays blank, because D93 keeps no age group (P64 is moot).
   - Its cycle and header follow P61 and P62 when the owner answers. Until then it is offered for a month and for a quarter.
2. **The analysis (#20).** The Sabbath collections analysis is a district report:
   - one block per church, with month columns and a total;
   - an amount row and a month-on-month variance row for each fund;
   - a blank in place of −100.00 where a month has no data;
   - the totals on the amount rows (P67).

   It holds no names, so its audiences are the officers, the district's pastors and the Treasury department.
3. **Outputs.** Both have a paper view, PDF and Excel from the shared paper model, like every report.

**L309. The Executive Treasurer's workspace (D39).** These screens are read-only for her office (the officer post, D40):
- every church's weekly reports, in paper view;
- ledgers by fund and by church;
- trust against local;
- remittances due (the trust funds of final weeks) against those received (the Official Use records, L305.4);
- the reconciliation of cash book, declaration and slips;
- the exceptions list, which can be sorted and filtered:
  - missing receipt numbers and repeated ones;
  - a declaration that differs from the cash book;
  - a missing slip;
  - late banking;
  - unusual amounts;
  - weeks not sent;
- trends against the same period last year;
- statements per church and period, in PDF and Excel;
- the targets screen (L249's API). Only the officers set targets; the IT admin does not (L249, L313.8).

She never edits a church's record. A correction goes to the treasurer as a finding, as auditors do (L310). Her views of giving by name are audited (D2).

**L310. Church auditors (D51).**
1. **The role.** A new role, `church_auditor`. Its accounts are created by the IT admin: auditors do not register themselves, and their names are entered in the app, never in code (Q37).
   - The second sign-in step is required, because auditors see giving (D46).
2. **Assignments.** An auditor is assigned to churches or districts, with start and end dates, by the IT admin or the Executive Treasurer.
   - **An assignment the IT admin makes waits for the Executive Treasurer (L265.10).** It is `pending` and grants nothing until the Executive Treasurer, or whoever holds her office, confirms it in the app. It lapses after 7 days, as officer seats do (L265.2). An assignment she makes herself takes effect at once. This way, the IT admin alone can never open members' giving by name (D2).
   - The IT admin assigns without seeing giving.
   - Assignments are audited.
   - An assignment to a district covers its churches as they are on each day.
3. **What an auditor sees.** For assigned churches only, read-only:
   - the weekly reports and their cash books;
   - declarations, slip photos and givers;
   - the full change history;
   - the exceptions list.

   Every view is audited.
4. **Findings and corrections.**
   - An auditor raises a finding on a report or a row, with a note. It may carry a proposed correction (field, old value, new value).
   - The treasurer accepts or disputes each one, with a note. The district pastor or an associate confirms the outcome.
   - An accepted correction is applied as an audit adjustment: a new revision under the report's same reference, which keeps the auditor, the reason and the old and new values. It shows as "Edited" (D50), and the week's roll-up rows are written again.
   - It does not reset the report's status.
5. **"Audited".** When the auditor marks a church's period (a month or a quarter) "Audited", the reports of that period show "Audited by … on …" on screen and on their PDF.
   - From then, an edit in the window or by a granted request is refused (`409 period_audited`). The only change is a new finding.
   - This answers Q45 for audited periods. A year-end lock beyond that stays the owner's question.
6. **The audit report and the visit list.** The audit report (PDF) lists a church's period, its exceptions, the findings and their outcomes. The visit list ranks the assigned churches by open exceptions, so that physical visits go where they are needed.

**L311. The treasurer's screens (D39, from the phase 3 samples).**
- **The menu:** Home, This Sabbath, Declaration, Givers and History, with Notifications and Profile in the top bar.
- **The screens** are the phase 3 samples, wired to the API in place of `sample.ts`:
  - Home: this week's status, totals by fund, reminders and sign-off status;
  - This Sabbath: the cash book with the givers type-ahead;
  - Declaration: denominations, other currencies, cheques, EFT and mobile money;
  - Givers;
  - History, in paper view.
- **The slip** is taken with the camera or picked from files (`expo-image-picker`, installed).
- **On a phone,** the cash book is entered row by row ("add a giver"), not as the full-width paper table. The paper view shows the table.
- **Offline.** Entry works offline and sends later, as all forms do.

**L312. Other currencies on the declaration (Q48, P56).** The declaration records foreign money in its own currency (code, denomination, quantity, amount), and also the UGX amount the bank credited for it. The system keeps no exchange rate, because the bank's rate on the day is the true one, and the slip shows it. The checks use the UGX amount. This is the Lead's choice until P56 is answered.

**L313. The backend's build choices, and its open points (29 December 2026).**
1. **B1 to B9 are accepted as written** at the end of the contract's "Phase 11" section.
2. **B10 to B14 are accepted.** The schema doc (`docs/form-definition-v2.md` §6.4, §6.5, §8.2 and §8.4) now holds them, with the B3 and B4 key shapes:
   - B10: a titled page after the first prints the letterhead and its title.
   - B11: `totals_label` also works on repeating tables.
   - B12: a giver prints as two columns, the name and the gender.
   - B13: paper totals count a blank line as 0, and TOTAL BANKINGS is `sum(…, 0)`.
   - B14: the treasury settings group comes before privacy.
3. **An audited period is closed.**
   - An audit adjustment on an audited month or quarter is refused with `409 period_audited`, even for a finding accepted before.
   - Marking a period "Audited" is refused with `409 findings_open` while any finding in it is not yet settled (still raised, disputed, or accepted but not applied). So the auditor settles the findings first, and nothing changes after the mark.
4. **The auditor's views accept either permission,** as the contract says. The code follows the contract.
5. **The analysis's title takes the conference's short name** from `org.short_name`, through a label token `{org_short_name}`, never "CUC" written into the form (rule 10, D29).
6. **Treasury figures on dashboards are summed** as L307 says: a figure with `source: treasury` reads the final week totals of the churches in scope.
7. **Shared forms fill from the weekly totals (approved by the Lead).**
   - The four shared forms (`church_tithe_q`, `stewardship_q`, `church_monthly`, `monthly_financial`) get new versions in which `rollup` is added only to a field whose paper label names exactly one fund, kind or group of the fund list (for example "Tithe").
   - Any field whose meaning is not clear stays typed, and is listed in the design for the owner.
   - Nothing else changes: not the labels, the layout, the checks or the order. `tools/verify_forms.py` and the PDF previews prove it.
   - A church is affected only from its `treasury_live_from`, which no church has yet.
8. **Targets stay with the officers (L249).** The design's line that named the IT admin is corrected.
9. **The register (#19) and the analysis (#20) follow D91 as built:** every active fund is its own column or row. The paper's single "Combined Offering" column and its eight categories stay the owner's questions P61 to P67.
10. **No formula vectors are added.** The engine did not change: the new totals are written with the existing `sum`, `sumcol` and `round`.

**L314. L313 as built (29 December 2026).**
1. **The backend's choices B15 to B17 are accepted:**
   - B15: a new correction on an audited period is refused when the finding is raised, not only when it is confirmed. Raising, confirming and marking lock the church's row, so a mark and a finding cannot cross. A finding with only a note is still allowed after the mark.
   - B16: a dashboard figure with `source: treasury` is summed month by month from the final week totals of the live churches in scope, in the default currency. A month counts for a church that is live on its first day. A target cannot be a treasury figure.
   - B17: a rolled-up field's measure follows its label: "Received" is the total, and "Remitted" is the remitted part.
2. **The church-figures report and the quarter tab keep reading the forms' figures.** For a live church those figures are already filled from the weekly reports and locked (L307), so the forms and the treasury agree, and a figure has one source.
3. **No rule is added for an accepted correction stuck in an audited period.** Marking is refused while a finding is open (L313.3), so through the API that state cannot arise.
4. **The fields filled from the weekly reports (L313.7), for the owner to check:**

   | Form | Field | Filled from |
   |---|---|---|
   | church_tithe_q | `m1_received`, `m2_received`, `m3_received` | tithe, total, each month of the quarter |
   | church_tithe_q | `m1_remitted`, `m2_remitted`, `m3_remitted` | tithe, remitted, each month of the quarter |
   | stewardship_q | row `tithe_returned` | tithe, total, each month of the quarter |
   | church_monthly | `tithe_ytd` | tithe, total, the period |
   | church_monthly | `kireka_ytd` | Kireka Hospital, total, the period |
   | church_monthly | `camp_offering_ytd`, `camp_expense_ytd` | camp meeting offering and expense, total, the year to date |
   | monthly_financial | `tithe`, `camp_off`, `sabbath_13`, `prime`, `hope_tv`, `adra` | the fund of that name, remitted, the period |

   - These stay typed: stewardship_q `offering_given`, church_monthly `offering_ytd`, monthly_financial `combined_offering` and `kah`, church_tithe_q `quarterly_target`, and every calculated field.
   - Their questions are for the owner: which funds count as "offering"; whether monthly_financial's "Combined offering" is the whole offering or the remitted half; what KAH stands for (P29); the church_tithe_q headings (P26); and whether the camp meeting year is the calendar year.
   - Proof: `tools/verify_forms.py` found 0 problems. Before and after, each form's paper model is identical, and its PDF is pixel-identical page by page.

**L315. After the independent review (technical-reviewer, 29 December 2026: 4 major, 13 minor, nits).**
1. **Ending an auditor assignment only shortens it (M1, L310.2, D2).**
   - `POST /auditor-assignments/{id}/end` takes a date no later than the current end and no earlier than today or the start.
   - It is refused on a declined or lapsed assignment.
   - A longer assignment is a new assignment, which waits for the Executive Treasurer when the IT admin makes it.
   - The audit records `{from, to}`.
2. **The client never names a church in a report (M2).**
   - `_church_id` and `_church_name` are never taken from the client. A church-table row or a block whose key is not in the report's stored structure is dropped.
   - The roll-up fill also skips any church that is not in the report's district for the period, or is not its own church.
3. **Reading corrections on giving is audited (M3, D2).**
   - An answer that shows a reader an unmasked correction on a giver cell or a giver row writes `giving.view` (deduplicated per report and reader, as the givers search does). It is sent `no-store`, with no ETag.
   - This covers `GET /findings`, `GET /submissions/{id}/findings` and the raise, answer and confirm answers.
4. **Nothing reopens an audited period (M4, L313.3).**
   - Returning a treasury report whose week is in an audited period is refused with `409 period_audited`. So is any other path that clears a confirmation, or saves a draft of such a week.
   - Marking a period "Audited" is refused with `409 weeks_open` while a week of it is sent but not yet final. An auditor marks a complete period.
5. **Minors:**
   1. "Similar names" is for the church's treasurer and assistant only. Reading the merge proposals writes `giving.view`.
   2. Merge proposals are filtered in SQL before the limit.
   3. Retention also strips the names in `previous_answers` and in findings' corrections. Lowering `privacy.retention` after a system owner confirmed it clears the confirmation, so a system owner must confirm again (D47, D55).
   4. An auditor gets one notice for one confirmation (`tellAccount: false`).
   5. The weeks list shows a total only for a final week.
   6. Alignment: the API sends `left`, `center` or `right`, the schema's words, and the app reads them as they are.
   7. The N+1 queries are removed: sign-off summaries, visible findings, kept ids and live churches, loaded once per request.
   8. The races are closed:
      - an edit of a treasury report locks the church row, as marks and findings do;
      - the slip check runs inside the pastor's sign-off transaction;
      - two treasurer approvals lock the church row.
   9. A correction's staleness check is strict after normalising, so a typed 0 is not taken for a blank.
   10. The app opens the analysis to everyone the API lets read it: the API names that right in the account's abilities, and the app's guard uses it.
   11. The Excel exports of the register, the analysis and the statements write money as numbers, with the paper's page setup, column widths and a frozen header (D30), as the paper exports do.
   12. Labels holding `{local_pct}` keep the token in the definition and are filled from the version's own percentage. A test proves a republish after a change of percentage.
   13. The validator checks a matrix-row roll-up's `parts` against the columns, refuses one outside `blocks`, and checks server-check `params`.
6. **Nits:**
   - Fixed:
     - `?part=declaration` tries the letterhead section first, then a page break;
     - `weeks_final` counts weeks whatever the fund filter;
     - a fund with no `active` key counts as active everywhere.
   - Kept, as decided earlier: Note 2's wording (P60, the owner's to confirm); every active fund as a cash-book column (D91), which the IT admin can switch off fund by fund; the seeded fund list (a default in settings data, only for an empty list); the register and the analysis in English, as their papers are.

**L316. After the real-API check (frontend-engineer against the real API, 29 December 2026).**
1. **API faults.** The backend fixes these with the L315 work:
   1. `can.sign_off` is false once the pastor has confirmed (`sign_off.pastor` is set) or the report is final. The app keeps its own check on `sign_off.pastor` as a second guard.
   2. A calculated money cell on the paper view and in the PDF is grouped like a typed one (`423,150`), by the same formatter. Excel keeps money as numbers in the paper's number format (L315.5.11).
   3. The weekly and declaration PDFs print no deposit-slip block. Slips are kept with the report, never on the paper (D9, D30, L305).
   4. `GET /my/forms` lists a treasury form's earlier unsent periods up to 4 back, as for every form, and none before the church's `treasury_live_from`.
2. **The check's questions, answered:**
   1. `church_monthly` drafts for October to December 2026 take version 1, with no roll-ups. This is right: version 2 applies from 1 January 2027 (`applies_from`), and the roll-ups start with the version that carries them.
   2. The verify link comes from `FRONTEND_URL` (`PaperData::verifyUrl`). `http://localhost:8000` is the scratch value.
   3. The report page honours `?part=declaration`. On a sent week, the treasurer's Declaration tab shows the declaration alone, as its PDF does, with a link to the whole report above it.
3. **Smaller points:**
   1. In the district pastor's "Church by church" list, a church's chip says what is true:
      - "Not started" only when the church has neither a report nor figures;
      - when its figures come from its weekly reports, "From weekly reports" with "n of m Sabbaths confirmed", as `church_tithe_q` shows.

      If the answer does not say where a church's figures came from, the backend adds that to the same answer.
   2. A route outside a role's menu, such as `/treasury/givers` for a district pastor, shows the app's usual no-access screen, not a message about a missing church.
   3. A slow merge proposal that succeeds after the screen gave up is not a duplicate. The API already refuses a second one with `409 merge_pending`. After a timeout, the app reloads the proposals; on `merge_pending` it says the merge is already waiting and shows it.
   4. The analysis is shot again with October to December in view, and its figures are checked against the weekly reports.
4. **For the Luganda review:**
   - new: `p11.slip.photo`, `forms.church_status_from_weekly`, `forms.weeks_confirmed`, `p11.merge.already_waiting`, `p11.common.whole_report`;
   - changed: `p11.givers.merged_into`, which no longer holds the name;
   - removed: `p11.givers.no_church`.
5. **The district pastor reaches the analysis from the app.** The analysis (#20) is the district's own paper, and the API lets the district pastor read it. So the pastor's "Treasurer approvals" screen and the district's "Church by church" list carry a "Sabbath collections analysis" button, shown by `abilities.treasury_analysis` as the workspace's is. There is no separate menu entry; the menu stays as it is.
**L317. L315 and L316 as built (db02d72, 29 December 2026).**
1. **The weekly paper's Note 2 stays.** "The pastor confirms after the deposit slip is attached." is the proposed paper's Note 2. It waits for the owner's wording (P60), as L315.6 keeps it. Only the slip block came off the paper (L316.1.3).
2. **Reading merge proposals is audited as `givers.view` (context `merges`), not `giving.view`.** A proposal shows two names and no amounts, so it is the givers' register, not giving by name (D2, B18). This replaces the audit action named in L315.5.1. The read is still audited.
3. **Retention runs again without harm.** Answers already anonymised are left as they are, and a revision stripped once stays stripped.
4. **My Forms never hides started work (B21).** A draft or returned report of one of the 4 earlier periods stays listed, even before the church's `treasury_live_from`.
5. **The paper tests that read calculated money run now.** `PaperData` is the changed feature, so its own paper tests (`PaperReviewFixes`, `PaperPaging`) run with this round (D94), not only at the full run.
6. **The app's part of this round:**
   - it says what `409 assignment_closed`, `409 weeks_open` and `409 period_audited` mean, in words, on every action that can get them;
   - the end date of an assignment cannot be later than the current end;
   - the form builder keeps `label_template` and `title_template` when it saves a definition.
**L318. Giving by name in the offline store (L220.4, D2).**
1. **Treasury reports stay in the store.** The treasurer fills the week at church on the Sabbath, often with no connection. Leaving the weekly report out of the store would break the entry that phase 11 exists for. So the store keeps treasury reports, as it keeps every other form.
   - It still takes only drafts and returned reports from the person's own My Forms (L219.2). For a weekly report, that means the church's treasurer and assistant only.
   - A pastor's reports waiting for confirmation are not in My Forms, so they are never stored ahead.
2. **A read made to fill the store is audited as one.** The store asks with `?for=offline` on `GET /submissions/{id}`.
   - When that answer shows giving, the API writes `giving.view` with context `offline_store`, not `show`.
   - The audit therefore says "stored for offline", not "viewed".
   - Opening the stored copy later, offline, writes nothing, because the store's read was already recorded.
   - The parameter changes only the audit context. It never widens who may read (D2).
3. **A stored copy is the person's alone.** It is kept under the person who asked and cleared at sign-out (L206, L210.1). The giving answer stays `no-store` for the browser's HTTP cache.
4. **The audit screens name the context.** `offline_store` reads "Stored for offline" wherever a giving read's context is shown.
**L319. After the re-check (technical-reviewer, 29 December 2026: APPROVE WITH NITS, 7 minors, 5 nits).** M1 to M4 are closed, and no D2 leak or tenancy gap was found. Every point is fixed in this phase. They are small and sit in code already open.
1. **An audited period offers no edit (minor 1, L315.4).** `can.edit` and `can.request_edit` are false for a week in an audited period. `POST /submissions/{id}/edit-requests` answers `409 period_audited`.
2. **My Forms and an audited period (minor 2).**
   - A week of an audited period with no report is left out: nothing is owed for a closed period.
   - A draft started before the mark stays listed (B21), with `closed: "period_audited"`. The app shows it as closed, opens it read-only, and counts it in no reminder.
   - The workspace keeps such a week as `not_sent`, which is true; the audit report already shows it as an exception.
3. **Roll-ups follow section routing (minor 3).** `rollups` and `church_rows[].weekly` are built only from the sections the viewer is routed. A viewer who does not get a section gets none of its figures or counts.
4. **The 50% shares add up in the currency's own units (minor 4, D92).**
   - The generated split rounds the remitted share to the currency's decimal places (UGX: none), half away from zero, as `round()` does. The local share is the total minus the remitted share.
   - So 1,001 splits into 501 remitted and 500 local: stored and printed alike, adding up to the total.
   - Printed calculated money uses the currency's decimal places, not a fixed 0.
   - This changes the generated formula only, so the formula language and its vectors are unchanged.
5. **An assignment that has not started can be cancelled (minor 5, D2).**
   - Before its start, ending it at `starts_on − 1` cancels it (`status: cancelled`). The auditor never gets giving.
   - The IT admin who made a pending assignment may withdraw it the same way.
   - The app shows "Cancel" before the start and "End" after it.
6. **The refusals in words, and the weeks named (minor 6).** The app's words in `refusals.ts` (0f82df9) cover every action that can get these codes. `weeks_open` names its count and links to each waiting report from `details.submission_ids`.
7. **The paper tests (minor 7):** run, 40 of 40 (L317.5).
8. **Nits, all fixed:**
   - The audit report PDF writes `giving.view` (context `audit_report`) for each report whose giver-row corrections it prints (D2, L315.3).
   - Retention also strips giving answers kept under `answers._meta.removed`.
   - "n of m filled" counts a church row filled from weekly reports as filled.
   - `PUT /admin/settings` takes a fund with no `active` key as active, as the contract says.
   - The M2 test gains a blocks case (`stewardship_q`).
**L320. After the re-check's second part (0f82df9 and L318, 29 December 2026).**
1. **Giving by name is kept on a device only for the person who fills it (D2, L318.1).** Until now, the report page saved every report it opened to the device store: a pastor, officer, Executive Treasurer or auditor opening a sent weekly report kept its giver names and amounts in `localStorage` until sign-out.
   - **The rule now:** a report whose definition has a giving section is saved to the device only when it is a draft or a returned report that the person may fill. Every other read of such a report is held in memory only, as the givers list already is (`treasury/live/api.ts`).
   - **Offline:** a pastor cannot open a sent weekly report offline. Confirming it needs the network anyway (the slip check, L305), so nothing is lost.
   - **The sweep:** at start and at each sign-in, the app drops any stored copy that breaks the rule. Copies saved before this change go with it. A queued report and its copy are kept until they are sent (L210).
   - Reports with no giving section are stored as before.
2. **Cancel before the start:** as decided in L319.5. Until then, End on an assignment that has not started is not offered.
3. **Nits:**
   - `weeks_open` says "sent or returned and not yet final", as the API counts them;
   - `period_audited` says "An auditor has audited this period" when the auditor's name is gone;
   - `GET /submissions/{id}?for=offline` skips `ReceiptService::autoOnOpen`, because a store read is not an opening.
**L321. L319 as built (5a5acfd, 29 December 2026).**
1. **The share's decimal places come from the conference's default currency.** They are fixed when the version is published (`share_places`). The weekly report's money is all in the default currency: the declaration records foreign money with the UGX amount the bank credited (L312). So no report rounds in the wrong places. The formula language stays as it is.
2. **The per-fund lines add up to the group line.** The paper prints the group line ("Combined Offerings - 50%"). The Executive Treasurer's remittances by fund must reconcile with it.
   - So the per-fund remitted lines of a combined group are allotted from the rounded group line by the largest remainder: each fund gets its share rounded down, and the units left go one each to the funds with the largest fractional part, ties in the fund list's order.
   - Each fund's local line is its total minus its remitted line.
   - Two funds of 1,001 give a group line of 1,001 remitted, split 501 and 500, never 501 and 501.
   - Versions published before L319 keep their 4 places.
3. **A test proves it:**
   - two combined funds each ending in .5 of a unit;
   - the per-fund remitted lines add up to the group line;
   - the local lines add up to the group's local line.
**L322. After the real check of L318 to L321 (68b0866, 29 December 2026).** All four checks passed. They showed one fault and one limit.
1. **"Total No. of Participants" counts givers, not their parts.**
   - **The fault:** `countdistinct` flattened each giver record `{id, name, gender}` into its values. So five givers with two genders counted 12. The figure prints on the paper.
   - **The rule:** a record entry is one entry. Two records are the same when both have an `id` and the ids are equal; otherwise they are the same when all their keys and values are equal. Lists are expanded; records are not.
   - The rule is in `docs/formula-spec.md`, with three new shared vectors in `tests/formula-vectors.json`.
   - Both evaluators follow it: `api/app/Forms/Formula/Evaluator.php` and `app/src/lib/formula/evaluator.ts`.
   - Loose-offering rows have no giver and are not counted.
2. **A report says itself that it is closed.** Until now the app learned that a draft is closed only from My Forms, which keeps 4 earlier periods. So an older audited draft showed as "Draft" in History and opened in the fill screen.
   - `GET /submissions/{id}` and the treasurer's weeks list now carry `closed: "period_audited" | null`, as My Forms does (L319.2).
   - The app reads it there too: History shows "Period audited", and the fill screen opens the report read-only.
3. **The scratch database before the final run.** The real checks changed `cuc_v3_p11shots`: November is now marked audited, there are new drafts for periods 71 and 72, and a cancelled assignment. Real test 5 expects November unmarked.
   - Before the full run of every suite, the database is rebuilt from its seed, so the real specs start from a known state.
   - Each real spec that marks or cancels says so at its top.
4. **A new version starts with the next period.** `church_weekly` v2 applies from period 72, and the current week stays on v1. This is the standing version rule, not a fault.
**L323. L322 as built, and the final check (technical-reviewer, 29 December 2026: APPROVE WITH NITS, 5 nits).** No path saves a giving report for someone who doesn't fill it, and no path lets a cancelled or not-started assignment open giving.
1. **Approved: a giver cell reads as its id in a stored table too.** `SubmissionContext::resolveColumn` normalises cells in its keyed branch, as its list branch already did (L302.5), and as the app's `calc.ts` does. Only giver cells change. No other form's formula reads them.
2. **No production recount.** No weekly report exists outside test and scratch databases (D1), so nothing saved before L322 needs `participants` recomputed. The scratch database was recounted in place, with no revision.
3. **The nits:**
   1. **An ex-treasurer's draft goes (N1, D2).** Once a My Forms copy exists, a giving draft is kept on the device only if My Forms lists it as unsent. A treasurer whose posting ends loses the copy at the next sweep. An older draft past My Forms' window is read online when opened and not kept, because nobody fills a week that old offline.
   2. **The sweep runs on every start (N2):** with no token, and after a 401, as at sign-in and a start with a token.
   3. **Cancel follows the server (N3).** The app offers Cancel on any assignment that has not started to everyone the server lets cancel it, as `API_CONTRACT.md` says, not only to the person who made a pending one.
   4. **The live count reads giver cells as the server does (N4).** `calc.ts` reads masked and anonymised giver cells as blank, as `SubmissionContext` does.
   5. **Kept: a 4-place version prints both shares rounded (N5).** A version from before L319 stores 6,500.5 and 6,500.5 for 13,001 and prints 6,501 and 6,501, as it did before. Only the scratch database's v1 weekly reports are on such a version. `church_weekly` will be published at the L319 rule, so no real report will print this way.
**L324. A saved repeating table opens with its rows (61ba535, 29 December 2026).**
1. **The fault.** A repeating table with column totals is stored as an object of rows plus `_totals`, as `{"0": …, "1": …, "_totals": …}`, but the app read a list. So a saved table opened empty in the fill screen and in Details, and its live totals did not run. "Add row" on such a screen risked saving over the stored rows.
   - The paper view is drawn by the server, so it was right.
   - The real checks typed into empty drafts, and the mocks sent lists, so neither showed it.
2. **The fix.** The app reads that object as the list of its rows, in row order and without `_totals`, wherever answers are loaded: the fill screen, Details and the preview. It applies to every form with such a table, not only the treasury.
3. **Proved before phase 11 closes:**
   - a real test opens a saved weekly report, adds a row and saves, and the server then holds every earlier row and the new one;
   - the reviewer reads the change.

   The full run of every suite repeats it.
**L325. A row's calculation reads only its own row (the real check's test 13, 29 December 2026).**
1. **The fault.** Inside a table row, a column the row does not hold fell through to `SubmissionContext::findScalar`, a search over all the answers.
   - That search skipped a table only when it was a list. A saved table is keyed with `_totals`, so the search entered it and took the first value another row or `_totals` held.
   - On the real server, a weekly row of 1,001 got a receipt total of 41,001, and the stored totals were wrong: 83,003 for 41,001.
   - A matrix (church tables, district reports) is keyed by row too, so a row missing a cell could take another row's figure.
   - The app's calculator was right, so the screen and the server disagreed.
2. **The rule.** Inside a table row, a column of that table is read from that row only. A blank, null or missing cell is blank: never a value from another row, from `_totals` or from anywhere else. The search for a field never enters a table of the definition, whatever its stored shape.
3. **Shared cases.** `tests/row-calc-vectors.json` gives each table as first sent and as stored after a save. Both sides run it: Pest through `Calculator::recalculate`, and Vitest through the app's calculator.
4. **Stored values.**
   - **The scratch databases:** saved reports whose row calculations change under the fix are recomputed in place, with no revision. The backend reports how many there were, by form.
   - **Production:** no real report exists before the release, so nothing there needs it.
   - **The full run:** it repeats the add-row test on the real server.
**L326. The shared row cases on the app's side.** The app reads each row's own cells. Two gaps showed up:
1. **The app's test runs the cases as the app loads answers:** through `asAnswers` (L324), then the calculator. The raw calculator never sees a stored object of rows in the app.
2. **The app adds up a repeating table's totals as the treasurer types.** Until now the app computed `_totals` only for matrices and church tables, and showed a repeating table's TOTAL row from the last save. A cash book's TOTAL row is what the treasurer checks against the cash counted, so it updates with each figure typed.
   - It follows the same rule as the server: each column with `total`, over every row, blank as nothing.
3. **Where a field sits never changes its result.** A calculated field that reads a table, such as `sumcol($book.row_total)`, reads it after the table's rows and totals are recalculated, wherever the field sits in the form. Both calculators follow this.
   - The shared case keeps its summary field before the tables to prove it.
   - The server checks its own order too. Its result goes in the report.
**L327. The review of L324 and L323.3 (technical-reviewer, 29 December 2026: APPROVE WITH NITS).** All of these are fixed before phase 11 closes.
1. **Only a repeating table is read as a list (M1).**
   - `asRows` converts a section only when the definition says its layout is `repeating_table`.
   - A matrix whose row keys happen to be digits stays keyed by row. Otherwise its figures would move to the wrong rows with no error. No form has one today, but the builder can make one.
   - Every caller passes the definition. A Vitest case covers a matrix with digit row keys.
2. **A cleared middle row is removed, not overwritten (O1).**
   - **The fault:** the server drops fully blank rows and renumbers the rest *before* it applies the screen's changed cell paths. So clearing row B of [A, B, C] stored [A, C, C].
   - **The rule:** the changed paths are applied to the stored rows first; then fully blank rows are dropped and the rest renumbered. The rows after a cleared row keep their own figures.
   - `removePath` renumbers a table's rows while ignoring `_` keys such as `_totals`, so removing a middle row leaves no gap.
   - Pest: "a cleared middle row of a repeating table is removed, not overwritten by the next row", and the same with `_totals` present.
3. **Nits:**
   - `upgradeSubmission` keeps `answers: null` as null;
   - the L324 test adds "10" against "2";
   - `noteStarted` matches the subject too, not only the form and period.
**L328. L325 to L327.2 as built (1ac7e2b, 44c510e, 29 December 2026).**
1. **The shared row cases use the schema's money type, `currency`.** The fixture first said `money`, which is not a field type. The type does not enter the calculation, so no expectation changes, and the Pest runner's mapping from `money` to `currency` is no longer needed.
2. **Accepted: removed rows are renumbered once, after all the paths are applied.** Renumbering inside `removePath` would shift the rows that later paths in the same save name. Removing rows 2 and 3 of four would then keep the wrong row. The final renumbering ignores `_totals`, so no gap is left.
3. **Accepted: the server's order was already right.** `Calculator::recalculate` clears every calculated target, then repeats passes until nothing changes, so a field before a table reads the recalculated table. The app now recalculates tables before fields (L326.3), and both give 41,001 on the shared stored case.
4. **A calculated money column without `blank_as_zero` stays blank in a row with nothing to add up.** For example, `combined_lcb` on a tithe-only row is blank, not 0. This matches the paper, where an empty cell is blank.
**L329. The last real add-row test (test 13, 7fd61cc, 29 December 2026).** It passed on the real server:
- a fourth row was added, giving 46,001;
- a middle row's figures were cleared and the row removed, giving 26,001;
- no row was doubled;
- the TOTAL row matched the server at each step.
1. **A plain name never reads a table, on both sides.** The weekly form names a row of "Trust Funds Remitted" `cash`, and its cash declaration table is also `cash`.
   - **The fault:** the app read `$cash` as the table, so `grand_total` came out blank where the server gave 0. The path never stopped being "changed", and the report saved itself every 1.5 seconds without end.
   - **The fix:** `calc.ts` follows the server's L325 rule; a one-name reference never reads a table. Each edit now makes one save.
   - **The name stays:** the rule makes the reference clear, and renaming a proposed key would touch the checks and roll-ups for no gain.
2. **A Name cell is not cleared; the row is removed.** The giver picker offers a giver or loose cash. A row without a giver is removed with its × button.
3. **The desktop × that removes a row has an accessible name,** as the phone card's does ("Remove row n").
**L330. The last review of L325 to L329 (technical-reviewer, 29 December 2026: APPROVE WITH NITS, 2 minors, 4 nits).** The reviewer scanned the 22 definition files and their 115 expressions. The only results that change are those where the old fall-through is now closed, and there is no D2 leak. Every point is fixed in this phase.
1. **A row moved by a dropped blank row counts as changed (minor 1, D66).** When `dropBlankRows` drops row i of a table, the same save records the rows from i to the old row count as changed. A concurrent edit that names one of them, made on the older version, is then a conflict, not a stray part-row.
2. **A save across a version move keeps the client's rows (minor 2).** `VersionMove::mapSave` gives `sanitiseAnswers` the `asSent` option when the save has changed paths, so an offline save that clears a middle row stores [A, C], not [A, C, C].
3. **An empty total column stays blank (nit 1).** The app's live TOTAL row leaves a column blank when no row holds a figure, as the server and the paper do, instead of showing 0.
4. **The `_district` block is cleaned like any block (nit 2).** `dropBlankRows` skips only `_meta` and `_totals`.
5. **The field search never enters a block's table (nit 3),** with or without `_totals`, as the rule says.
6. **The app repeats its passes until nothing changes (nit 4),** as the server does. So a table column that reads a calculated field gets the new value.
7. **Shared cases.** `tests/row-calc-vectors.json` gains two cases: a column with no figure has no total, and a table column reads a calculated field's new value. Both sides run them.
**L331. The app reads other sections as the server does, on every form (the review of 7fd61cc, 30 December 2026: changes required, 1 major).**
1. **The fault.** The fill screen gave the calculator access to other sections (`across`) only on treasury forms. On every other form, a plain name could not read a field in another section, while the server's search reads every non-table section.
   - `district_monthly`'s `e_not_submitted = $a_organised_churches - $e_submitted` gave blank in the app and 2 on the server.
   - So the first edit marked it changed, the server answered 2, and the report saved itself every 1.5 seconds without end: the L329 fault on a second form.
   - `land_q`'s defaults that count other sections' tables have the same cause.
2. **The rule: every form gets `across`, and it matches the server.**
   - A plain name reads a field in any section that is not a table.
   - `$table.col` reads the column of a repeating table, a matrix or a church table.
   - A field hidden by `visible_if` reads as blank (L122).
   - A row reads its own cells for its table's columns (L325), and form fields for other names.
3. **The server's value wins after a save.** A calculated path is never kept marked as changed after a save: the answer replaces it, as `editedPaths` already does for edits. A future disagreement between the two calculators can then never set off a save loop, though it would still be a fault to fix.
4. **Proof:**
   - Vitest runs `district_monthly`'s `e_not_submitted` and one `land_q` default as the fill screen calls them.
   - Vitest saves with a calculated path that differs from the answer, and nothing more is saved.
   - A real test on the district pastor's `district_monthly` types in section E, saves, then types elsewhere, and exactly one save follows.
**L332. The final review of L330 (59cfc1d, 6d8c0fa, 63ed1a2, 30 December 2026): approve with nits.** The three traces asked for came out safe:
- a moved-row range never names a row that is not there;
- carry() keeping row keys leaves a save without paths unchanged;
- every published definition reaches its final values within the app's first pass, so the 10-pass limit only stops a formula that reads itself.

Two older faults and five nits were found. All but N5 are fixed with L331, because they are in the same code and each is small.
1. **Add row and a pause saves every 1.5 s (minor 1).** Add row sends a blank row, the server drops it (L327.2), and the app kept the path dirty because `{}` is not `null`. So it saved again every 1.5 s until the user typed. A treasurer looking for the receipt book for two minutes would make about 80 saves, 80 version bumps and 80 edit rows.
   - The rule: after a save, a local row that is blank (no input cell filled), where the server has no row, is no longer dirty. It stays on the screen, so the row does not vanish as the user starts to type in it.
   - The next real keystroke in it makes it dirty again.
   - This joins L331.3: a value the server is bound to answer differently is never kept as changed.
2. **The `_district` block is recalculated live (minor 2).** The app skipped every block key starting with `_`. The server recalculates `_district` (L330.4), so a district-scope `stewardship_q` showed a stale percentage and TOTAL row until the save came back, and offline until the phone reconnected.
   - The rule: the app skips only `_meta` and `_totals`, as the server does.
3. **Nits:**
   - **N1:** `VersionMove::carry` writes its two identical branches once.
   - **N2:** a draft moving version renumbers its repeating rows. Only older data can have gaps, but the move is the place to close them.
   - **N3:** the app builds what other sections hold once per pass, not once per section. It is serialised once per pass for the stop test.
   - **N4:** the app's search for a plain name blanks hidden fields and reaches fields inside blocks, as the server's `findScalar` does. This is part of L331.2, so the app and the server search the same places.
   - **N5 is kept:** after a moved-row conflict, "keep mine" can still write a part-row at the old index. Paths name rows by index, so only row ids would end it. That is a change of protocol for every form, and it is not worth making for a conflict between two people editing one draft at the same moment. It is recorded so that it is known.
4. **Proof:**
   - Vitest: Add row, a save in which the server drops the row, and no further save; the row is still on the screen, and typing in it saves once.
   - Vitest: `_district` recalculates live.
   - The real L331 test also taps Add row, waits 5 s and counts no save.
   - The backend's N1 and N2: the draft-move file and the L322 file.
**L333. The server's plain-name search skips tables in its first look too (found by the frontend while building L331, read in `api/app/Forms/SubmissionContext.php:224-228`).**
1. **The fault.** `findScalar` first looks for an exact key at the current level, and only then descends. That first look did not skip the level's tables (`$skip`). An empty table is stored as `[]`, which `isValueList` accepts.
   - So on `church_weekly`, `$cash` would return the empty declaration table `cash` in place of `funds_remitted.cash`.
   - `grand_total` would then be wrong whenever the declaration had no rows.
   - The same could happen inside a block whose table shares a name with a field.
   - L329 and L331 state the rule, that a plain name never reads a table, and the app follows it. The server's second loop followed it; its first did not.
2. **The rule.** The first look skips a key that is a table at that level (the definition's tables at the top, a block's tables inside a block), as the second loop does.
3. **Proof.** A Pest case on `church_weekly`: `funds_remitted.cash` = 500 with the declaration table empty (`[]`) gives `grand_total` 500 plus the other parts, not blank. A block case in `RowCalcVectorsTest` covers the same for a block. The L322 and row-vector files are run once.
**L334. After a save the app works from facts, not guesses (the review of 44a21fd, 76ee8b1 and 83ce3a5, 30 December 2026: changes required, 2 major).** 76ee8b1 and 83ce3a5 are right as they stand. The faults are in the app's after-save logic. It guessed which rows the server had dropped, and it compared values with the server's copy. Each guess has now failed in a new way: L329, L331, L332 and the two below. So the rule changes from comparing values to two facts: what was sent, and what the server says it dropped.
1. **The faults:**
   - **Major 1, a doubled or lost row (a regression from L332.1).** The app treated the first blank rows on the screen as the ones the server dropped.
     - Two new rows, the second typed in and changed again during the save, came back as [A, B, C, D100, D150].
     - A row cleared during a save that cleared another row was never sent, and the report saved itself without end.
   - **Major 2, `stewardship_q` saves itself without end.** The calculator wrote an empty object into every block for each missing inner section. The server does not store empty sections, so about 6 paths per church stayed "changed" against absent ones, every 1.5 s. L332.2 spread this to `_district`.
   - **Minor 1.** A value the server stores in another form, such as `''` as null or a trimmed trailing space, stayed changed for ever.
   - **Minor 2.** A 409 dropped what was typed while the save was in flight.
   - **Minor 3.** The app applied L333 only at the top level.
2. **The server says which rows it dropped.** The save response, and the response for each queued offline save, carries `dropped_rows`: for each repeating table, the old row numbers it dropped (`<section>` or `<section>.<block>.<table>`, as L330.1 names them). It is written in the contract first. The app never works out for itself which rows the server dropped.
3. **A sent value that has not changed since is settled.** The app keeps a copy of the answers as sent.
   - After the save, a sent path whose value on screen still equals the copy is settled, and the server's value replaces it. Only what changed after the send stays changed.
   - So no difference of form (`''` and null, a trimmed space, an empty section, key order or a calculated cell) can keep a path changed. This replaces the value comparisons of L331.3 and L332.1.
4. **Rows after a save:**
   - A dropped row is trailing when every row after it in what was sent was dropped too. A trailing dropped row stays on the screen after the server's rows, so Add row's row does not vanish (L332.1).
   - Any other dropped row, such as a cleared middle row, leaves the screen (L327.2).
   - Every path still changed in that table is renumbered to the server's rows: minus the dropped rows before it; a kept trailing row takes the numbers after the server's rows.
   - If a still-changed path lies in a middle row the server dropped (the row was typed in again during the save), the whole table is sent next time, as the screen shows it.
   - After a poll, the screen's unsent trailing rows go after the server's rows, never in place of a row a co-editor added (N1).
5. **What counts as blank is the server's rule.** Where the app still asks whether a row is blank (Add row does not save by itself):
   - an input is a column without `calc` or `read_only`;
   - an empty list counts as filled;
   - a seeded row is never blank.
   These are the rules of `SubmissionService` (L327.2).
6. **The calculator never writes empty sections.** It works on a copy, and writes back only what holds a value: no empty inner section in a block and no `_totals` with no figure (Major 2).
7. **A 409 keeps the user's later typing.** The conflict paths stay changed, and so does every path not in the sent set (Minor 2).
8. **The search applies L333 at every level** (Minor 3). The app runs the server's two L333 cases (the empty declaration and the same-named block table) with the same expected values.
9. **Kept:** N2 (`prev` inside a block reads the form's previous answers; no published block formula uses `prev`) and N3 (`renumberRows` keeps stored order). Both are recorded so they are known.
10. **Proof:**
    - **Pest:** the save response carries `dropped_rows` for a cleared middle row and for a trailing blank row, and for a block's table; the queued offline save carries it too.
    - **Vitest:**
      - the reviewer's scenarios A (stores [A, B, C, D150], no doubled row) and B (B's clear is sent, then no more saves);
      - a `stewardship_q` keystroke sends only the typed path, and after the save nothing more is sent, in church and district scope;
      - `''` and a trailing space settle after one save;
      - a 409 keeps what was typed during the flight;
      - the two L333 cases;
      - a poll after a co-editor added a row keeps both rows.
    - **Real tests on 8021:** 13 and 14 again, since the save path changed, plus a district-scope `stewardship_q` that saves exactly once per edit.
**L335. Every repeating-table row has an id, and a save names rows by id (the review of L334, 30 December 2026: changes required, 3 major).** L334 fixed what it set out to fix. 8632795, d22fcaf and f650217 are right as written.
1. **The faults:**
   - **Major 1, a ghost row.** After a co-editor removes a row, the app matched its rows to the server's by order. It showed a ghost copy of the last row, and the next keystroke stored it. A cell typed during that save landed on another giver's row.
   - **Major 2, a cleaned value overwrites typing.** After a pause, a settled path took the server's cleaned-up value into the field being typed. A trailing space was lost, and a half-typed date was mangled.
   - **Major 3, a conflict sent too early.** A conflict was sent again as "mine" by the next poll or keystroke, before the user chose.
   - **Minors:** "theirs" wrote the 409's older copy (minor 1), and Add row's blank row was sent with every later save (minor 2).
   - **Nits:** N1 to N4.
2. **Why the rule changes.** Rows were named by their place. A place changes when anyone adds, clears or removes a row, so every reconciliation by place has failed in a new way: L325, L327, L329, L332, L334 and Major 1. The full answer was named in L332 (N5): row ids. The treasurer and the assistant treasurer fill the same cash book, sometimes at once and sometimes from a phone that was offline. Two people typing in different rows must never touch each other's rows. So:
   - **Each row of a repeating table holds `_row`,** a random id of 10 lowercase letters and digits. It contains nothing about the giver.
     - The app makes it when a row is added.
     - The server gives one to any row without it on every save, so stored rows gain ids.
     - It is never shown, printed or exported, and it is not an input. Every reader skips `_`-keys in a row, as it already skips `_totals` beside them.
     - Matrices and church tables keep their fixed row keys: they never move.
   - **A path names a row by id:** `cash_book.~k3x9m2p7qa.fund_tithe`, and `cash_book.~k3x9m2p7qa` for a whole row.
     - Writing to an id the table does not hold adds that row at the end.
     - Removing names the id.
     - A cell path to an id that a co-editor removed is a `409 draft_conflict` with the reason `row_removed`. The app offers "Restore my row" or "Leave it removed".
     - Index paths are still accepted (L330.1 keeps covering them), but the app sends only id paths for repeating rows.
   - **The conflict check compares id paths as they are,** so a row moved by anyone else never conflicts with an edit of another row, and an edit of the same cell does.
   - **`dropped_rows` lists ids, not numbers.**
3. **The app matches rows by id.** After a save or a poll, each row on the screen is the server's row with the same id, with the user's still-changed cells over it.
   - A row the server does not hold is kept only if it was added on this device and has not been sent. Such a row is not sent until something is typed in it, which ends minor 2.
   - A row removed by someone else leaves the screen, unless the user has changed it since. In that case it is a conflict on the device, shown in the same dialog.
   - So no ghost row can appear, and a typed cell always lands on its own row (Major 1, N4).
   - L334's renumbering and order matching go.
4. **A draft stores what the app sends, exactly (Major 2):**
   - **On the server,** a draft save stores text as typed, trailing spaces included. Text is trimmed when the report is sent. `''` still means empty.
   - **In the app:**
     - a date or month field passes on a value only when it is complete and valid;
     - an integer field accepts only whole numbers;
     - `''`, null and absent are the same value in every comparison.
   - So a settled path's server value equals the screen's, and nothing the user is typing is replaced.
   - A field that has the focus is never overwritten by a save or a poll. If someone else changed it meanwhile, that is a conflict.
5. **A conflict waits for the user (Major 3).** The conflict paths are left out of every save, whether by flush, poll or keystroke, until the user chooses. "Theirs" takes the latest server copy from the poll, not the 409's (minor 1). Closing the dialog keeps the conflict waiting, shown on the form.
6. **Nits:**
   - **N1:** after a version move, `dropped_rows` is read under the new key.
   - **N2:** calculated paths are dropped where they are added, so flush never stops with only calculated paths waiting.
   - **N3 is kept:** a field calculated in an old version and an input in the new one is not carried from an offline save. Nothing typed is lost, because the user never typed it.
7. **Proof:**
   - **Pest:**
     - ids are given to rows without one;
     - an id path writes the right row after a co-editor removed another row;
     - a cell path to a removed id gives 409 `row_removed`;
     - a new id adds a row at the end;
     - removing by id;
     - `dropped_rows` by id;
     - two users editing different rows of one table at once both succeed;
     - a draft keeps a trailing space and a sent report is trimmed;
     - the paper, PDF and Excel tests that read tables pass with `_row` present, printing no id.
   - **Vitest:**
     - the reviewer's Major 1 (a) and (b) give no ghost, and Cato's edit lands on Cato;
     - a pause mid-text keeps the text;
     - a conflict is not sent before the choice;
     - "theirs" uses the poll's copy;
     - Add row's row is not sent until typed in;
     - N2.
   - **Real tests on 8021:** 13 to 15 again, and 16, two sessions on one cash book (the treasurer and the assistant treasurer): one removes a row while the other types in another row, and both rows come out right.
8. **Added while building (30 December 2026):**
   - **A poll that finds someone else's change** to a path I changed and have not sent holds it as a conflict, left out of every save until I choose (as point 5). The poll's copy differing from the baseline at that path is the sign. This compares two server copies, never my value with the server's, so it cannot loop. The giver picker and select lists need no cursor rule of their own: a co-editor's change to one I am editing becomes this conflict.
   - **The shots database has one church treasurer and no assistant treasurer role.** The conflict check compares other users' edits, so test 16 needs a second person who may edit the draft:
     - a second church treasurer at Bunga Central in `cuc_v3_p11shots` only, if the posting rules allow two;
     - if not, two sessions of the one treasurer, which still test the id matching and the removed-row 409. That 409 depends on the row being gone, not on who removed it.
   - **Five new app keys** for the conflict dialog and banner: `fill.conflict_row_removed`, `conflict_restore_row`, `conflict_leave_removed`, `conflicts_waiting` and `conflicts_choose`.
**L336. The review of L335 (HEAD 199d673, 30 December 2026): changes required, 2 major.** The id model holds for rows that have ids. Major 1 (a) and (b) and scenarios A and B of the earlier reviews are fixed. "Restore my row" and "Leave it removed" lose and double nothing. The trim fix is right.
1. **A 409 holds its conflicts at once (major 1).** The app held them only when the follow-up poll answered. A keystroke or "Review and send" in that window sent the conflict path at the 409's version, and the server stored it. Then "theirs" could write my value.
   - The rule: the 409's paths are held the moment it arrives. The poll only adds the device's own conflicts, and the server's entry, which names who, comes first.
2. **Every stored row is named once, on the server; the app never names rows by place (major 2).** Rows stored before L335 had no id. The app named them by place after their first save, so a cell typed during that save, or after a co-editor's removal, was renamed onto the next giver's row. Index-path holds also escaped the hold.
   - The rule has three parts:
     - **A data migration gives every stored repeating row an id**, in drafts and in sent reports, inside blocks too.
       - It is idempotent.
       - It changes no figure, version, timestamp, status or audit row, because it changes only the shape the data is kept in.
       - It runs with the other migrations: on the test and screenshot databases now, and wherever the code is deployed.
     - **The app's by-place step goes.** If a table ever arrives with a row without an id, the app sends that table whole, as one table path, and never invents an id or a place.
     - **Index paths for repeating rows are still accepted by the server, for compatibility only.** The contract marks them deprecated. The app never sends one, and a Vitest proves no save path names a repeating row by place. So the server's string comparison of an index path with an id path (review point (d)) has no sender.
3. **A poll answer older than the last save is ignored** (minor 1). It is ignored when its `answers_version` is at or below the app's, so the screen never moves back and L335.8 raises no false conflict.
4. **A half-typed date, month or number stays in the field after the cursor leaves** (minor 2). It shows a field error ("YYYY-MM-DD") until it is valid or cleared, and is never dropped without a word.
5. **Nits:**
   - **N1:** an integer field refuses the decimal point rather than stripping it.
   - **N2:** rows on the screen follow the server's order, then the rows only this screen has. So row numbers and conflict labels match the printed paper (P51).
   - **N3:** row keys are always the row's id, so inputs are not remounted and the cursor stays.
6. **The header tells the truth.** While a conflict waits, the save state reads "Waiting for your choice", not "Not saved — tap to retry". This was seen in the L335 screenshots.
7. **Proof:**
   - **Pest:** the migration names rows in a draft and a sent report, including a block table. Run twice, it changes nothing. It leaves `answers_version` and `updated_at` as they were.
   - **Vitest:**
     - a save in the 409 window does not send the held path;
     - no save path names a repeating row by place;
     - a table with a row without an id is sent whole;
     - an older poll answer is ignored;
     - a half-typed date survives blur with its error;
     - an integer refuses the dot;
     - rows follow the server's order.
   - **Real test 16 again** (the 409 path), with the conflict banner and header screenshots retaken.
8. **Audit findings name rows by id (added while building).** The backend found that a finding and its correction named a cash-book row by place (`FindingPaths`, `auditAdjustment`). If the sent report was edited to remove an earlier row before the finding was confirmed, the correction could land on another giver's row.
   - The rule: when a finding is raised with an index path, the server turns it into the row's `~id` path against the report's stored rows at that moment, and the correction is applied by id.
   - If that row is gone when the correction is applied, it is refused (409 `finding_row_removed`), never applied elsewhere.
   - Findings already stored by place are converted by a second data migration with the same guard.
   - The app does not change.
9. **A finding whose row is gone closes; it is never stuck.** As built, the pastor's confirm of an accepted finding whose row had been removed gave 409 `finding_row_removed` every time. So the finding stayed "accepted" for ever, and an open finding refuses the "Audited" mark (L310), so the period could never be audited.
   - The rule: that confirm closes the finding as `not_applied`, with the reason `row_removed` kept on it.
   - Nothing is written to the report.
   - The auditor gets the existing `finding_closed` notice, which says the row was removed, so they can raise a new finding on the report as it stands.
   - A direct `auditAdjustment` call on a gone row still refuses with 409 and writes nothing.
   - The app shows the closed finding with the server's words; no new screen is needed.
**L337. The final look at L336 (de1255b, 30 December 2026): approve with nits.** The 409 window and rows without ids are closed, and the migration is sound: its compare-and-set holds under InnoDB, it is safe on MariaDB 10.4's longtext JSON, it covers soft-deleted reports and blocks, and it is idempotent. No value lands on another giver's row. Three minors are fixed before the PR.
1. **A printed blank row gets a new id once its id is used (minor 1).** The blank row of a printed table kept one id for the table's whole life. So when the only row was removed, the blank row that took its place had the removed row's id. A new entry typed during that save was offered back as "someone removed this row", and "Leave it removed" lost it.
   - The rule: the blank row gets a new id as soon as its id is among the rows, or whenever the table becomes empty.
2. **Every answer older than the screen's is ignored (minor 2).** L336.3 guarded only the 15-second poll. A save's own answer and the 409's follow-up poll could still bring an older copy, when two saves were out and the newer answered first. The screen then moved back, and a false conflict followed.
   - The rule: the same version check applies at all three places. An older save answer still clears what was in flight and the queue, but leaves the newer copy in place.
3. **The deploy window (minor 3).** The migration of L336 changes no version. So a screen, or a phone's copy, loaded before it kept rows without ids, and its first table edit gave the server rows with new ids. "Restore my row" could then double a row. The rule has two parts:
   - **Deployment.** A release that holds a data migration runs it with the site in maintenance mode (`php artisan down`, migrate, then the new app bundle, then `php artisan up`), as `docs/deployment.md` §5 now says.
   - **The app.** It also takes an equal-version copy when its own copy holds a table with a row without an id. So a copy from before the migration is replaced before anything is typed.
4. **Nits:**
   - **N1:** refusal.ts patches a clone of the server copy, never the cached copy.
   - **N2:** a whole-table conflict shows both tables as rows a person can read: names and amounts, never raw JSON or ids.
   - **N3:** the renderer and the phone cash-book sheet write a row's cells by its id, not by its number.
   - **N5:** "Review and send" stops while a field holds unfinished input, and names the field.
   - **N4 is kept:** a queue written by a build before L336 could send paths by place, but no such build was ever released.
5. **L336.8 and L336.9** (findings by id, and a gone-row finding closing as not applied) are reviewed with this round's fixes.
6. **Proof:**
   - Vitest for minors 1 and 2, the equal-version copy of minor 3, and nits 1 to 3 and 5.
   - Real test 16 again.
   - The whole Vitest suite once, `tsc` and lint.
7. **The look at L336.8 (f698683, migration 200009): approve with nits.** Raise, confirm, the adjustment, prints, retention and the migration's compare-and-set are right. Added:
   - **The auditor's screen names the row by id, and says what it saw (minor 4).** The row choice was built from the screen's own copy by place (`correctable.ts`). So a sent report edited between the screen loading and the raise still put the finding, and its `old`, on the next giver's row. The rule:
     - the app sends `~id` when the row has one, and a row removed meanwhile gets 422;
     - the raise also carries the value the auditor saw. If the cell now holds another value, the raise is refused with the existing `correction_stale`.
   - **Migration 200009 converts only what it can be sure of (minor 5).** It turned a stored place into an id against the report as it is now, so a report edited after the raise fixed the finding to the wrong giver. The rule:
     - a correction is converted only when the cell at that place still holds its `old`;
     - a finding without a correction is converted only when its report has no edit or audit adjustment after the finding was raised;
     - anything else keeps its place.
     - 200009 has not been released, so it is corrected in place. The screenshot database's one converted finding goes when that database is rebuilt from seed before the full run (L322.3).
   - **N6:** a finding whose row is gone shows "(removed row)" on its card, never the id.
**L338. The last check of L336.9, L337 and L337.7 (a748c37 and 8e8f011, 30 December 2026): approve with nits.** Minors 1 to 5 and nits 1, 2, 3, 5 and 6 are closed. Nothing new loses or doubles a value. Neither the conflict-table view nor the notices show giving by name to anyone outside D2. Two nits are fixed; the others are kept.
1. **Migration 200009 counts a return as an edit.** A returned report takes draft saves that write no revision. So a row removed while it was returned was not seen, and a finding's own path could be named onto the next giver. The rule: a report returned after the finding was raised counts as edited, so the finding keeps its place. Only development and demo databases hold findings before this migration.
2. **A write to a row that is no longer there is dropped.** A picker or select could fire after a poll had removed its row. The app then brought the row back holding that one cell, and no conflict asked the user. The rule: a change whose `~id` is neither among the rows nor the table's blank row is dropped.
3. **Kept:**
   - A correction whose `old` happens to match the row now at its place is converted onto that row. The rule by place before L336.8 would have hit the same row, and only development data holds such findings.
   - `fill.finish_field` and `p11.findings.removed_row` wait for Luganda with the rest (`docs/luganda-review.md`).
4. **Proof:** one Pest case for the return (the workspace file), and one Vitest case for the dropped write.

**L339. The combined branch: phase 10 merged with phase 11 (`final/full-run`, 30 December 2026).** Phase 11 and phase 9's last part are in `main` (D96). Phase 10 (`p10/owner-portal`, f1ee10f) is merged into `final/full-run` with a merge commit, never a rebase, so its pull requests #68, #72, #74, #77 and #78 close as merged when the combined one lands. Git found 18 files that both phases changed in the same places. In each, both phases' work is kept; nothing is dropped.
1. **The settings groups.** Both phases added a group just before `privacy`, which stays the IT admin's last group (L254.1). The order is `… backups, treasury, app, privacy`, then phase 10's portal groups `portal, health, alerts`. The order only sets where each group shows on the IT admin's settings screen, and it changes no setting. The store links stay beside the privacy notice, as phase 10 had them. `Phase2SettingsTest` expects that order.
2. **Account changes.** `AccountControl::CHANGES` holds phase 10's `reactivated` and phase 11's `auditor_assigned`. `OWNER_CHANGES` stays phase 10's list: an auditor assignment is the IT admin's and the Executive Treasurer's, never a system owner's.
3. **Middleware.** Phase 11's TrimStrings skip for a draft save (`PUT /submissions/{id}`, L335.4) and phase 10's request log, owner-host gate and maintenance check all stand. The skip matches by method and path, so phase 10's middleware does not change it.
4. **The shared-draft poll** (`pollSubmission`) throws phase 10's `refusedError` (the request reference and the maintenance and update answers) and keeps phase 11's copy for the offline store (`keepCopy`, L318).
5. **The rest is the union of both sides:** the rate limits, routes, console schedules, error and notice texts, and the app's root layout (phase 11's ignored-values notice and phase 10's new-release banner). The i18n files were merged key by key, and no key had two different texts. The shared docs keep their order: the change logs as they run, and the phase sections newest first.
6. **Checked beyond what git could see:** the migrations do not collide (phase 10's `2026_12_30_1000xx` sort before phase 11's `2026_12_30_2000xx`, and neither depends on the other). No route path or name is defined twice, no console command is scheduled twice, and no lang or setting key is repeated. `Access` changed in phase 11 only (phase 10 adds no permission), so `RBAC_MATRIX.md` stays in step with it.

**L340. The review of the combined branch (30 December 2026).** The review of d84faf8 found nothing lost, changed or doubled in the 18 files. It found one gap between the phases that git could not see, and two tests the combined branch fails:
1. **The owners' watch on giving sees phase 11's reads.** Phase 10's security scan (`SecurityScan`, the `giving_churches` rule: one person opening the giving of 30 or more churches in a day) takes the church only from `meta.church_id` on `giving.view` rows. Phase 11's register (#19) and the rights export name the church as the audit row's subject, and the givers list writes `givers.view`, so none of them counted. The scan now reads both actions, and takes the church from `meta.church_id` or, when the subject is a church, from the subject. The scan is changed rather than the three writers, because that also covers the rows already written and any later writer that names the church as the subject. A test opens many churches' registers and expects the finding.
2. **`Phase9ConfigTest`** expects the combined group order of L339.1, with `treasury` before `app`. It already failed on `main`, because phase 11 did not update it.
3. **The IT admin's no-content sweep (L244.1) runs again.** It stopped at phase 11's `{giver}` route before sending a request, so it checked nothing. It now has a giver in the sentinel church, named with the sentinel member name, so it also proves the givers routes never show that name to the IT admin. A route the sweep then catches is a fault to fix, never one to exempt.
4. **The owner portal gets a page to confirm retention.** D47 says nothing is anonymised until the owner confirms, but phase 11 built that step as an API call only (`POST /admin/privacy/retention-confirmed`, `system.portal`). The portal's page shows the retention values and whether they are confirmed, and a system owner confirms them there. It uses the existing endpoint's rules and audit, and shows no names.
5. **The contract's phase 10 settings line** now gives the combined group order and points to L339.1.
6. **Confirming retention takes a second page.** Once confirmed, the monthly job removes names for good, and that cannot be undone. The contract already puts a confirm page before account, job and maintenance changes, so this step gets one too: it says what will be anonymised and from which year, and the system owner confirms there. It is the same person's second look, not a second person (D95 is about a second person, and stands).
7. **No route sweep passes on a refused rate limit.** The IT admin's sweep met `429` on later files and counted them as passed without checking them. Every sweep that sends a request to each route (the IT admin's no-content sweep, the portal's no-content sweep and the second-step sweep) now runs without the request throttle and fails on any `429`, so each route it lists is really checked. The D2 giving tests call fixed routes and expect exact answers, so a `429` already fails them.
8. **The re-check of L340 (30 December 2026).** It approved with nits, and found one fault, which is fixed with the rest:
   - **The confirm page names the year the next run removes.** The page worked the year out from today, but the monthly job runs on the 1st of the month at 03:30 and the cutoff moves on every 1 January. So in December the page named one year fewer than the next run would remove, and that cannot be undone. The cutoff is now worked out at the next run's time, in the conference's clock, and the page also names that date. The schedule and the page read the day and time from one place in `Retention`, so they cannot drift apart. A test on a December day proves it.
   - **The IT admin's sweep reaches the register's D2 check.** Without a church and period, the register (JSON, PDF, Excel) and the analysis answered `422` before the giving check. The sweep also calls them with the sentinel church and period, and expects `403`.
   - **The givers search limit gets a test.** `giver-search` (120 a minute, L303.2) had no `429` test anywhere.
   - **The note's hint asks only why.** "Why, and who decided" invited names into the audit log. It now asks why, and where it was decided, such as a meeting and its date. The person who confirms is already recorded as the actor.
**L341. The Lead's readings of the owner's answers of 30 December 2026 (D97–D102).** Where an answer left a point open, the Lead decided it. Everything here is built in the final finish (D102):
1. **"B No."** is left out of the weekly report ("you can leave it out", P48).
2. **The register and the analysis print on A4 landscape:** they are wide pages, and the owner chose A4 (P45).
3. **`monthly_financial`'s "Combined offering" is the half sent to the conference.** That form lists the funds sent to the conference (tithe, camp meeting, 13th Sabbath, KAH, Prime, Hope TV, ADRA), like the cash book's "Trust Funds Remitted" block, which lists "Combined Offerings − 50%" (D92).
4. **Camp meeting totals use the calendar year,** which is the conference's fiscal year setting. The offering is collected at any time, so the event in August and September does not decide which year a gift belongs to (D99).
5. **The district pastor's helper (D101) gets no new role and no new access to giving by name.** The people who may help with giving data are those D2 already allows: the associate pastor and the church's treasurers. Anyone else helps without access in the system. Widening D2 would be the owner's decision.
6. **The five church-named columns (D97, P49)** hold local funds such as the envelope's "Other Offerings" (Local Church Building, Lunch, Social and Welfare, Evangelism). Camp Meeting Expense is already seeded for every church, and nothing else is seeded. The envelope's "Thanks Giving" and the cash book's "Birthday Thanks" keep the cash book's label, since the labels are settings the IT admin can rename.
7. **The Executive Treasurer approves the "Audited" mark (D97, P53).** The auditor marks a period audited, and the mark becomes final when the Executive Treasurer approves it at the end of the period. Until then it shows "Audited, awaiting the Executive Treasurer". She can return it with a reason, and each step is audited. Nothing in an audited period changes once the mark is approved (L315.4); a return reopens nothing that was locked before the mark.
8. **System owners read reports in the app (D101, Q33),** on the same report screens, under the same D2 guard and giving audit as the other D2 roles, and with the second sign-in step they already have. The owner portal stays free of report content, so its no-content sweep stands. The IT admin rule (D69) does not change.
9. **Retention keeps everything (D101).** The default action of `privacy.retention` becomes "keep", and the monthly job removes nothing while it is "keep". The portal's retention page (L340.4) stays and shows "kept", so a later decision needs no code change.

## 3. The proposal for the owner and the Executive Treasurer (D1)

**Answered on 30 December 2026 (D97–D101, read in L341).** The definition is updated to the answers in the final finish (D102), and then published.

The proposed `church_weekly` follows INVENTORY #17 and #18. These are the choices that stand in for the open questions. Each is marked in the definition as `"proposal": "Pnn"`:

| Question | What the proposal does until answered |
|---|---|
| P45 | A4: the cash book landscape, the declaration portrait (D44) |
| P46 | One report per Sabbath (the brief's "per Sabbath"; the statement block says "for the week") |
| P47, P54 | Title "Church Treasurer's Cash Book" and "Local Church Treasury Cash Declaration Form", under the conference letterhead setting |
| P48 | "B No." kept as an optional text field, "Book no." |
| P49 | Up to 4 church-defined local columns (L304.2) |
| P50 | Answered by D92 |
| P51 | A row number is printed |
| P52 | No fixed row count: as many rows as givers, plus a total row; the print repeats the header on each page |
| P53 | D3's "Confirmed by … on …" for the treasurer and the pastor. The paper's District Treasurer and Conference Auditor lines become the Official Use record (L305.4) and the auditor's "Audited" mark (L310.5) |
| P55 | DATE, CHURCH and DISTRICT, filled from the report's subject and period |
| P56 | L312 |
| P57 | Cheques, EFT and mobile money as rows with three columns: kind, reference, amount. The second "TOTAL CASH" reads "TOTAL CHEQUES/EFT/MOMO" |
| P58 | Both checks of L306.1 and L306.2 |
| P59 | The treasury team lines are not kept (D3 removed them) |
| P60 | Nothing below Note 2 |
| Stamp | No digital stamp; D3's confirmation stands in for it, and Note 1 is not printed |
| P61–P65 | L308.1 |
| P67, P68 | L308.2 and D91 |

**Also for the owner** (written into the phase 11 report):
- the church may need to register as a data controller with the Personal Data Protection Office (D47; the Lead does not decide legal questions);
- the giver notice text and the 7-year retention (Q29);
- the D2 and D47 conflict on access requests (L303.6);
- the kinds of the last five funds (L304.1);
- importing past figures and givers lists from Excel (Q41), which is not built: opening balances are typed in the first week.

## 4. Contract and data changes

**New tables**, each with `conference_id`, its scope and soft deletes, except where a row is a log:
- `givers`;
- `giver_merge_proposals`;
- `giver_rights_requests`;
- `church_local_funds`;
- `treasury_week_totals`;
- `auditor_assignments`;
- `audit_findings`;
- `audited_periods`.

**Changed tables:**
- `churches` gains `treasury_live_from`.
- Submissions gain `conference_receipt` (by, date, number).

**New settings:**
- `money.combined_local_pct`;
- `treasury.local_columns_max`, `treasury.banking_days` and `treasury.usual_range.*`;
- `privacy.giver_notice`, `privacy.retention` and `privacy.retention_confirmed`;
- the seeded `money.fund_columns`.

**New permissions:**
- `givers.view`, `givers.manage` and `givers.merge.confirm`;
- `treasury.workspace` (the Executive Treasurer's office and the officers);
- `auditors.assign` (the IT admin and the Executive Treasurer);
- `audit.findings.raise` (auditors), `audit.findings.answer` (treasurers) and `audit.findings.confirm` (pastors);
- `audit.periods.mark` (auditors).

These go into `RBAC_MATRIX.md`. `ChurchPolicy::viewGiving` and `AccountControl::CONTENT_ROLES` gain the auditor.

**Routes:** all under `/api/v1`, written into `API_CONTRACT.md` by the backend before building, as in every phase.

## 5. Who builds what

**Branch:** `p11/treasury`, in its own worktree, from the end of phase 9, with its own test database, `cuc_v3_testing_p11`.

**Lead:**
- the schema additions in `docs/form-definition-v2.md` (L302.5) and the church subject level;
- the new formula vectors for the receipt and statement checks;
- this design;
- the phase report.

**backend-engineer (p11):**
- the proposed `church_weekly` definition and its seeder (L300);
- the giver field type and the expansion of fund columns at publish;
- the givers API, merge, rights and retention;
- the fund list;
- the send lock, the slip rule and the Official Use record;
- the server checks;
- the week totals and roll-ups with `source.rollup` and `treasury_live_from`;
- the derived #19 and #20 with PDF and Excel;
- the workspace APIs;
- the auditor role, assignments, findings, audit adjustments and "Audited" with the period lock;
- the tests.

Order: contract first, then givers and the weekly definition, then sign-off and checks, then roll-ups, then the workspace and auditors.

**frontend-engineer (p11):**
- the pastors' "Treasurer approvals" screen;
- the treasurer's menu and screens wired to the API;
- the givers type-ahead, the "new giver" step with the notice, and merge proposals and confirmations;
- slip capture;
- the warnings at send;
- the paper views of the weekly report, #19 and #20;
- the Executive Treasurer's workspace;
- the auditors' screens;
- the targets screen.

**technical-reviewer:** an independent review of each side, with D2 and tenant isolation first, then a re-check of the fixes.

**Proof (D85):**
- the Pest files that changed, run on `cuc_v3_testing_p11`;
- `tsc`, lint and Vitest;
- screenshots at 1440 px and 390 px, light and dark;
- PDF previews of the weekly report, #19 and #20;
- a real-API check of a week from entry to final, its roll-up into a quarterly form, an auditor's finding and the "Audited" mark.
