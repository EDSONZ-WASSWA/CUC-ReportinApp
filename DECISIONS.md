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
