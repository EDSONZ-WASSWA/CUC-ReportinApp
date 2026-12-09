# Source typos and numbering oddities

Wording on the forms is kept verbatim from the extracted source files. This log
records what was kept and where, so the typos are not "fixed" by accident later.

## quarter_report_form_for_pastors.txt

- **secretary_stats_q** title printed as **"Secterary's Statistical Report -
  Quarterly"** — kept verbatim in `secretary_stats_q.json`.
- **personal_ministries_q** — the printed numbering uses **item 13 twice**
  ("Number of Attendance" and "Number of active Small groups"); there is no
  printed 14. Kept verbatim in `personal_ministries_q.json`.
- **digital_media_q** — the TIKTOK and INSTAGRAM column groups repeat the
  instruction **"Please list individual Facebook pages owned by the Church"**
  (only YouTube and Facebook have their own platform names). Kept verbatim in
  the `column_groups` labels.
- **digital_media_q** — the source contains a Word field-code artefact:
  `LINK Excel.Sheet.8 "C:\Users\Admin\Downloads\New Statistical Report-
  to districts (1) (2).xls" ...` (an embedded spreadsheet link). Not a form
  element; dropped.
- **church_tithe_q** — the printed header reads **"quoter"** (for "quarter")
  and each blank row cell repeats "Tithe Performance for the Quarter" as
  placeholder text. The header label keeps "quoter"; the row placeholders are
  covered by the 14 decided column headings (build prompt §10.7).
- **church_tithe_q** — the paper has **no column headings** beyond "No." and
  "Church Name"; the 14 headings in use were decided in §10.7 of the build
  prompt.

## stewardship_quarterly_report.txt

- Title is **"STEWARDSHIP QUARTLY PROGRESS REPORT FORM"** ("QUARTLY") — kept.
- The activities matrix has two attendance rows printed as **"Total attendence"**
  (after Stewardship WOP) and "Total Attendance" (after Seminars Conducted) —
  both kept, including the typo.
- The header prints "Month" where it means the reporting quarter — this is the
  one approved wording change (build prompt §4): the form labels it "Quarter".
- The ellipsis placeholders ("………") are rendered as real input fields.

## development_biannual_report.txt

- "Number of church based/government aided health **facility**" and "Number of
  church related health **facility**" are singular where the school rows are
  plural — kept verbatim.
- "Number **Local** church development (major and minor) fundraisings
  conducted" is missing "of" — kept verbatim.

## youth_ministries_reporting.txt

- Quarterly Chaplaincy items are the printed 3rd and 4th indicators but are
  renumbered 1 and 2 in the quarterly form (build prompt note).
