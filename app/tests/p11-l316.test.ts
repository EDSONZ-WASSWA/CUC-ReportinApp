import { describe, expect, it, vi } from 'vitest';

import type { PaperModel } from '../src/features/forms/paper/types';
import { hasWeeklyRow, weeklyFigures } from '../src/features/forms/churchStatus';
import { assignmentEndDate, declarationPaper, pendingMerge } from '../src/features/treasury/live/model';
import { setProp } from '../src/features/builder/setProp';
import { startFailText } from '../src/features/structure/model';
import { refusalText } from '../src/features/treasury/refusals';
import { AnalysisButton } from '../src/features/treasury/live/AnalysisButton';
import { mayOpenAnalysis } from '../src/lib/adminAccess';

// `label()` reads the app language, which would pull Expo into a node test.
vi.mock('../src/i18n', () => ({ default: { language: 'en' } }));
const session = vi.hoisted(() => ({ user: {} as { abilities?: { treasury_analysis?: boolean } } }));
vi.mock('../src/lib/auth', () => ({ useAuth: () => ({ user: session.user }) }));
vi.mock('../src/ui/NeuButton', () => ({ NeuButton: () => null }));
vi.mock('react-i18next', () => ({ useTranslation: () => ({ t: (key: string) => key }) }));
const push = vi.hoisted(() => vi.fn());
vi.mock('expo-router', () => ({ router: { push } }));

const paper = (blocks: unknown[]) => ({
  title: "Church Treasurer's Cash Book", title_block: [{ label: 'SDA Church', value: 'Bunga Central' }],
  page: { size: 'A4', orientation: 'landscape', font_pt: 9, margins_mm: { top: 10, right: 10, bottom: 10, left: 10 }, width_mm: 297, height_mm: 210 },
  blocks,
}) as unknown as PaperModel;

describe('the declaration alone (?part=declaration)', () => {
  it('starts at the letterhead page, portrait, with its title and no cash book title block', () => {
    const cut = declarationPaper(paper([
      { kind: 'table' }, { kind: 'page_break' },
      { kind: 'section_title', title: 'DECLARATION', letterhead: true, instructions: null }, { kind: 'lines', items: [] },
    ]))!;
    expect(cut.title).toBe('DECLARATION');
    expect(cut.title_block).toEqual([]);
    expect([cut.page.orientation, cut.page.width_mm, cut.page.height_mm]).toEqual(['portrait', 210, 297]);
    expect(cut.blocks.map((b) => b.kind)).toEqual(['lines']);
  });
  it('is nothing for a paper with no second page', () => {
    expect(declarationPaper(paper([{ kind: 'table' }]))).toBeNull();
  });
});

describe('a church row filled by its weekly reports', () => {
  const rows = [
    { church_id: 1, name: 'A', status: 'not_started' as const, weekly: { weeks_final: 9, weeks_expected: 13 } },
    { church_id: 2, name: 'B', status: 'not_started' as const, weekly: null },
  ];
  it('shows the Sabbaths the server counted', () => {
    expect(weeklyFigures('church_1', 'not_started', rows)).toEqual({ confirmed: 9, expected: 13 });
  });
  it('is nothing for a church with no figure from them, or one to correct', () => {
    expect(weeklyFigures('church_2', 'not_started', rows)).toBeNull();
    expect(weeklyFigures('church_1', 'needs_correction', rows)).toBeNull();
  });
});

it('finds a waiting merge of the two names whichever is kept', () => {
  const merges = [{ status: 'refused', keep: { id: 1 }, merge: { id: 2 } }, { status: 'pending', keep: { id: 2 }, merge: { id: 1 } }];
  expect(pendingMerge(merges, 1, 2)).toBe(merges[1]);
  expect(pendingMerge(merges, 1, 3)).toBeUndefined();
});

it('opens the analysis only where the server says so', () => {
  expect(mayOpenAnalysis({ abilities: { treasury_analysis: true } })).toBe(true);
  expect(mayOpenAnalysis({ abilities: { treasury_analysis: false } })).toBe(false);
  expect(mayOpenAnalysis({})).toBe(false);
});

it('offers the analysis button only to whoever may read it, and it opens the analysis (L316.5)', () => {
  session.user = { abilities: { treasury_analysis: false } };
  expect(AnalysisButton()).toBeNull();
  session.user = { abilities: { treasury_analysis: true } };
  const button = AnalysisButton() as { props: { title: string; onPress: () => void } };
  expect(button.props.title).toBe('p11.analysis.title');
  button.props.onPress();
  expect(push).toHaveBeenCalledWith('/(app)/treasury/analysis');
});

it('leads from a church list to the analysis only when a row has figures from weekly reports (L316.5)', () => {
  const row = { church_id: 1, name: 'A', status: 'filled' as const };
  expect(hasWeeklyRow([{ ...row, weekly: null }, row])).toBe(false);
  expect(hasWeeklyRow(undefined)).toBe(false);
  expect(hasWeeklyRow([row, { ...row, church_id: 2, weekly: { weeks_final: 1, weeks_expected: 4 } }])).toBe(true);
});

describe('the treasury refusals in words (L317.6)', () => {
  const say = (key: string, values?: Record<string, unknown>) => `${key} ${JSON.stringify(values ?? {})}`;
  it('names each, with its figures', () => {
    expect(refusalText({ code: 'assignment_closed', details: { status: 'lapsed' } }, say)).toBe('p11.refused.assignment_closed {}');
    expect(refusalText({ code: 'weeks_open', details: { count: 2, submission_ids: [1, 2] } }, say)).toBe('p11.refused.weeks_open {"count":2}');
    expect(refusalText({ code: 'period_audited', details: { by: 'Ann', at: '2027-01-02' } }, say)).toBe('p11.refused.period_audited {"name":"Ann"}');
    expect(refusalText({ code: 'forbidden' }, say)).toBeNull();
  });
  it('says it when a week cannot be started', () => {
    expect(startFailText({ code: 'period_audited', details: { by: 'Ann' } }, say, 'no')).toBe('p11.refused.period_audited {"name":"Ann"}');
  });
});

it('ends an assignment today, or cancels one not begun with the day before its start', () => {
  expect(assignmentEndDate('2026-01-01', '2026-12-29', 'end')).toBe('2026-12-29');
  expect(assignmentEndDate('2027-02-01', '2026-12-29', 'cancel')).toBe('2027-01-31');
});

it('keeps label_template and title_template through a builder edit', () => {
  const template = { label: { en: 'Kept {local_pct}%' }, pct: 50 };
  const definition = { sections: [{ key: 's', title: { en: 'Kept 50%' }, title_template: template, fields: [{ key: 'f', label: { en: 'Kept 50%' }, label_template: template }] }] } as never;
  const edited = setProp(setProp(definition, ['sections', 0], 'instructions', { en: 'x' }), ['sections', 0, 'fields', 0], 'required', true) as unknown as { sections: { title_template: unknown; fields: { label_template: unknown }[] }[] };
  expect(edited.sections[0]!.title_template).toEqual(template);
  expect(edited.sections[0]!.fields[0]!.label_template).toEqual(template);
});
