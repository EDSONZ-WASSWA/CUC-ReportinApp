import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

import { paneLayout } from '../src/features/builder/paneLayout';
import { canDropPalette, canMove } from '../src/features/builder/dnd/ops';
import { clearFocusRequest, markFocus, pickTarget, takeFocus } from '../src/features/builder/focusHandoff';
import { homeStatProblem } from '../src/features/builder/homeStats';
import { issueTarget, issuesFromError } from '../src/features/builder/issueErrors';
import en from '../src/i18n/en.json';
import lg from '../src/i18n/lg.json';
import { sampleMark } from '../src/features/forms/paper/sampleMark';
import { upgradeSubmission } from '../src/features/forms/upgradeSubmission';
import { reviewIssues } from '../src/features/forms/validateP5';
import type { FormDefinition, Submission } from '../src/features/forms/types';
import { audienceNames, givingMarkerChange, seenByNames, splitProperty } from '../src/features/requests/model';
import { formatDay } from '../src/lib/format';
import { localeParam } from '../src/hooks/use-locale';

const apiError = (status: number, fields: Record<string, string[]> | undefined, details: unknown) => Object.assign(new Error('x'), { status, fields, details });
const src = (path: string) => readFileSync(new URL(`../src/${path}`, import.meta.url), 'utf8');

const def = (): FormDefinition => ({
  key: 'camp_q', title: { en: 'Camp' }, cycle: 'quarterly', subject_level: 'district',
  sections: [
    { key: 'a', title: { en: 'A' }, layout: 'fields', fields: [{ key: 'f1', type: 'integer', label: { en: 'One' } }] },
    { key: 'rt', title: { en: 'RT' }, layout: 'repeating_table', columns: [{ key: 'c1', type: 'text', label: { en: 'C1' } }] },
  ],
});

describe('R1: the IT admin opens the paper scans of a request', () => {
  it('the inbox card and the History tab list the scans as links to the request files', () => {
    expect(src('app/(app)/admin/forms/index.tsx')).toContain('<RequestScans request={r} />');
    expect(src('features/builder/HistoryTab.tsx')).toContain('<RequestScans request={r} />');
    expect(src('features/requests/RequestScans.tsx')).toContain('form-requests/${request.id}/files/${id}');
  });
});

describe('R2 and R3: who sees a version in the review', () => {
  const rows = [{ unit_key: 'youth', unit: 'Youth', audience: 'unit', section_key: null }];
  it('the owner and the recipients are always among the viewers, never "nobody"', () => {
    const names = seenByNames({ recipients: rows, viewers: [] }, { key: 'youth', name: 'Youth' }, 'Zone leaders');
    expect(names).toEqual(['Youth']);
    const withOwner = seenByNames({ recipients: rows, viewers: [] }, { key: 'chaplaincy', name: 'Chaplaincy' }, 'Zone leaders');
    expect(withOwner.sort()).toEqual(['Chaplaincy', 'Youth']);
  });
  it('zone leaders carry the translated word, not a fixed English one', () => {
    const zl = [{ unit_key: null, audience: 'zone_leaders', section_key: null }];
    expect(audienceNames(zl, 'Abakulembeze')).toEqual(['Abakulembeze']);
    expect(seenByNames({ recipients: rows, viewers: zl }, { key: 'youth' }, 'Abakulembeze')).toContain('Abakulembeze');
  });
  it('the review draws the staged lists next to the live ones', () => {
    const s = src('app/(app)/reviews/forms/[version].tsx');
    expect(s).toContain('review.audiences.staged');
    expect(s).toContain("t('builder.review.after_approval')");
    expect(s).toContain('stagedStats');
    expect(s).not.toContain("'Zone leaders'");
  });
  it('the Settings tab starts from the staged ticks and the Home tab shows staged statistics', () => {
    expect(src('features/builder/SettingsTab.tsx')).toContain('loaded?.staged');
    expect(src('features/builder/HomeTab.tsx')).toContain('staged_settings?.home_stats');
  });
});

describe('R4: the giving marker (D2)', () => {
  it('a change to personal_data is flagged, a removal as such', () => {
    expect(givingMarkerChange({ property: 'personal_data', kind: 'removed', before: 'giving', after: '' })).toBe('removed');
    expect(givingMarkerChange({ property: 'personal_data', kind: 'changed', before: 'giving', after: 'x' })).toBe('removed');
    expect(givingMarkerChange({ property: 'personal_data', kind: 'added', before: '', after: 'giving' })).toBe('changed');
    expect(givingMarkerChange({ property: 'layout', kind: 'changed', before: 'a', after: 'b' })).toBeNull();
  });
  it('the panel asks before the marker is turned off', () => {
    expect(src('features/builder/PropertyField.tsx')).toContain("def.key === 'personal_data'");
    expect(src('features/builder/GivingMarkerField.tsx')).toContain('setAsking(true)');
  });
});

describe('R5: a sample paper is marked on every page', () => {
  it('draws the mark for a sample and nothing for a report', () => {
    expect(sampleMark({ sample: true }, 'Sample')).toEqual({ text: 'SAMPLE', angleDeg: -30 });
    expect(sampleMark({ sample: false }, 'Sample')).toBeNull();
    expect(sampleMark({}, 'Sample')).toBeNull();
  });
  it('the page itself carries it, so Print and Ctrl+P cannot leave it out', () => {
    expect(src('features/forms/paper/PaperPage.tsx')).toContain('sampleMark(ctx.paper');
  });
});

describe('R6: the reader language goes to the API', () => {
  it('is sent only when it is English or Luganda', () => {
    expect(localeParam('lg')).toBe('lg');
    expect(localeParam('en')).toBe('en');
    expect(localeParam('fr')).toBeUndefined();
  });
  it('the dashboard, the review, the Home preview and the paper preview pass it', () => {
    expect(src('features/dashboards/api.ts')).toContain("qs.set('locale', locale)");
    expect(src('features/requests/api.ts')).toContain('?locale=${locale}');
    expect(src('features/builder/api.ts')).toContain('...(locale ? { locale } : {})');
    expect(src('features/builder/PreviewTab.tsx')).toContain('...(locale ? { locale } : {})');
  });
});

describe('R7: focus stays on the toolbar after a move', () => {
  it('the toolbar that mounts next on the same surface takes the pressed button', () => {
    clearFocusRequest();
    markFocus('canvas', 'move_up', 1000);
    expect(takeFocus('outline', [], 1100)).toBeNull();
    expect(takeFocus('canvas', [], 1100)).toBe('move_up');
    expect(takeFocus('canvas', [], 1100)).toBeNull();
  });
  it('an old press is forgotten, so selecting a block later does not steal focus', () => {
    markFocus('canvas', 'move_down', 1000);
    expect(takeFocus('canvas', [], 5000)).toBeNull();
  });
  it('at the end of a list the focus goes to the nearest enabled button', () => {
    expect(pickTarget('move_up', ['move_up'])).toBe('move_down');
    expect(pickTarget('move_down', ['move_down'])).toBe('move_up');
    expect(pickTarget('move_up', ['move_up', 'move_down'])).toBe('move_to');
  });
});

describe('R8: an owner can ask about a retired form', () => {
  it('the request form lists forms with the retired ones and the API call asks for them', () => {
    expect(src('app/(app)/requests/forms/new.tsx')).toContain('usePublishedForms({ includeRetired: true })');
    expect(src('features/reports/api.ts')).toContain("'forms?include_retired=1'");
  });
});

describe('R9: the builder checks what the review checks', () => {
  it('a form with no owner is an error before Submit', () => {
    expect(reviewIssues({ key: 'x' }, ['youth']).map((i) => i.code)).toEqual(['missing_owner']);
    expect(src('features/builder/BuilderScreen.tsx')).toContain('...reviewIssues(v2, known)');
    expect(src('features/builder/BuilderScreen.tsx')).toContain('...definitionWarnings(v2)');
  });
  it('the issues of a refused save or submit come out of the error details', () => {
    const e = apiError(422, { 'sections[0].key': ['duplicate'] }, [{ path: 'sections[0].key', code: 'duplicate_key', message: 'duplicate' }]);
    expect(issuesFromError(e)).toEqual([{ path: 'sections[0].key', code: 'duplicate_key', message: 'duplicate', severity: 'error' }]);
    expect(issuesFromError(apiError(500, undefined, undefined))).toBeNull();
    expect(issuesFromError(new Error('x'))).toBeNull();
  });
});

describe('R10: the builder is not remounted by a state change', () => {
  it('the route key follows the published version and discards only', () => {
    const route = src('app/(app)/admin/forms/[key].tsx');
    expect(route).toContain('${detail.data.published_version ??');
    expect(route).not.toContain('draft?.version');
    expect(route).not.toContain('draft?.state');
  });
});

describe('R11: withdrawing a request is asked first', () => {
  it('the card opens a confirmation and reports a failed file delete', () => {
    const card = src('features/requests/RequestCard.tsx');
    expect(card).toContain('setConfirmWithdraw(true)');
    expect(card).toContain("t('builder.req.scan_remove_failed')");
  });
});

describe('R12: no deprecated image API', () => {
  it('manipulateAsync is gone from the app code', () => {
    for (const f of ['features/requests/scans.ts', 'features/forms/upload.ts', 'lib/image.ts']) expect(src(f)).not.toContain('manipulateAsync');
    expect(src('lib/image.ts')).toContain('.renderAsync()');
  });
});

describe('R15: answers and drops', () => {
  const sub = (answers: unknown, definition?: unknown) => ({ id: 1, answers, definition } as unknown as Submission);
  it('upgradeSubmission turns array answers into an object', () => {
    const out = upgradeSubmission(sub([]));
    expect(Array.isArray(out.answers)).toBe(false);
    expect(out.answers).toEqual({});
  });
  it('keeps the same object when nothing changes', () => {
    const s = sub({ a: { n: 1 } });
    expect(upgradeSubmission(s)).toBe(s);
  });
  it('a section can never be dropped into a field list', () => {
    expect(canMove(def(), { list: ['sections'], index: 0 }, { list: ['sections', 0, 'fields'], index: 0 })).toBe(false);
    expect(canMove(def(), { list: ['sections'], index: 0 }, { list: ['sections'], index: 2 })).toBe(true);
  });
  it('a column list refuses a type it cannot hold and takes one it can', () => {
    expect(canDropPalette(def(), { element: 'heading' }, ['sections', 1, 'columns'])).toBe(false);
    expect(canDropPalette(def(), { element: 'integer' }, ['sections', 1, 'columns'])).toBe(true);
    expect(canDropPalette(def(), { section: 'fields' }, ['sections', 0, 'fields'])).toBe(false);
  });
});

describe('R16: the change list in words', () => {
  it('splits a property into its name and language', () => {
    expect(splitProperty('label.en')).toEqual({ key: 'label', locale: 'en', rest: '' });
    expect(splitProperty('calc')).toEqual({ key: 'calc', rest: '' });
    expect(splitProperty('')).toEqual({ key: '', rest: '' });
  });
});

describe('R17: dates are the conference day, not the UTC day', () => {
  it('00:30 in Kampala is the next day', () => {
    expect(formatDay('2026-12-25T21:30:00Z', 'Africa/Kampala')).toBe('2026-12-26');
    expect(formatDay('2026-12-25T21:30:00Z', 'UTC')).toBe('2026-12-25');
  });
  it('a plain date and an empty value pass through', () => {
    expect(formatDay('2026-12-25')).toBe('2026-12-25');
    expect(formatDay(null)).toBe('');
  });
});

describe('R19: pane widths follow the content', () => {
  it('stacks the property panel when the content is narrow, so the canvas keeps room', () => {
    const narrow = paneLayout(720);
    expect(narrow.stacked).toBe(true);
    expect(720 - narrow.left - 12).toBeGreaterThanOrEqual(360);
    const wide = paneLayout(1000);
    expect(wide.stacked).toBe(false);
    expect(1000 - wide.left - wide.right - 24).toBeGreaterThanOrEqual(360);
  });
});

describe('R21: a Home statistic on an older field is not blocked', () => {
  const stat = { field_key: 's.old', kind: 'kpi', total: 'sum', label: { en: 'Old' }, sort: 1, active: true } as never;
  it('is unknown to this screen but known to the server', () => {
    expect(homeStatProblem([stat], [])?.code).toBe('unknown_field');
    expect(homeStatProblem([stat], [], ['s.old'])).toBeNull();
  });
});

describe('L164: giving_marker_removed in the issue list', () => {
  it('keeps the code and meta.keys of a 422 definition_invalid, and points at the section and its giving marker', () => {
    const found = issuesFromError(apiError(422, undefined, [{ path: 'sections[2].personal_data', code: 'giving_marker_removed', message: 'x', meta: { keys: ['gv', 'g1'] } }]));
    expect(found?.[0]).toMatchObject({ path: 'sections[2].personal_data', code: 'giving_marker_removed', severity: 'error', meta: { keys: ['gv', 'g1'] } });
    expect(issueTarget('sections[2].personal_data')).toEqual({ select: ['sections', 2], prop: 'personal_data' });
    expect(issueTarget('sections[0].fields[3].calc')).toEqual({ select: ['sections', 0] });
    expect(issueTarget('subtitle')).toBeNull();
    expect(issueTarget(null)).toBeNull();
  });
  it('has a translated sentence, in the issue list and the error lookup, in both languages', () => {
    for (const l of [en, lg]) {
      expect(l.builder.issue.giving_marker_removed).toMatch(/giving/);
      expect(l.builder.err.giving_marker_removed).toMatch(/giving marker/);
    }
    expect(src('features/builder/IssueList.tsx')).toContain("builder.issue.giving_marker_removed");
    expect(src('features/builder/BuilderScreen.tsx')).toContain('markedProp={markedProp}');
  });
});
