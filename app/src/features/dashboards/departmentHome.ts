/** The department Home (L198), pure: what the trend can draw and the rows of the latest reports. */
import { formName } from '../../lib/formName';
import type { Dashboard } from './api';

export type TrendPoint = NonNullable<Dashboard['trend']>[number];

/** The trend series the caller may see: a figure whose form is hidden is null in every quarter and is dropped. */
export function trendFigures(trend: readonly TrendPoint[]): ('membership' | 'baptisms')[] {
  return (['membership', 'baptisms'] as const).filter((k) => trend.some((p) => p[k] !== null));
}

export function latestRows(latest: Dashboard['latest']) {
  return (latest ?? []).map((r) => ({
    id: r.id,
    title: formName(r.form),
    subject: r.subject.name,
    period: r.period.label,
    submittedAt: r.submitted_at,
    status: r.display_status,
  }));
}
