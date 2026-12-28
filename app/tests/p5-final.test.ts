import { readFileSync } from 'node:fs';
import { beforeEach, describe, expect, it } from 'vitest';

import { movedItemPath, moveToSection } from '../src/features/builder/dnd/ops';
import type { FormDefinition } from '../src/features/forms/types';
import en from '../src/i18n/en.json';
import { isNewPath, newFieldPaths } from '../src/features/forms/newFields';
import { setOwner } from '../src/offline/owner';
import { clearQueue, collapseQueue, enqueue, getQueue } from '../src/offline/queue';

const src = (path: string) => readFileSync(new URL(`../src/${path}`, import.meta.url), 'utf8');

beforeEach(() => {
  setOwner(1); // L206: the queue belongs to the signed-in person
  const mem = new Map<string, string>();
  (globalThis as { localStorage?: Storage }).localStorage = {
    getItem: (k: string) => mem.get(k) ?? null,
    setItem: (k: string, v: string) => void mem.set(k, v),
    removeItem: (k: string) => void mem.delete(k),
    clear: () => mem.clear(),
    key: () => null,
    length: 0,
  } as Storage;
});

describe('P5R-03 (D45): form_version on every save', () => {
  it('the online save and the queued save both send the form version', () => {
    const screen = src('app/(app)/forms/[id]/index.tsx');
    expect(screen).toContain('form_version: formVersionRef.current, resolved_paths');
    // The queued batch carries the versions the save was sent with.
    expect(screen).toContain('base_version: body.base_version, form_version: body.form_version }');
    // The ref is seeded from the payload and refreshed from every save and quiet poll.
    expect(screen).toContain('formVersionRef.current = serverFormVersion');
    expect(screen).toContain('formVersionRef.current = d.submission.form_version');
    expect(src('features/forms/api.ts')).toContain('form_version?: number');
  });

  it('a queued batch keeps the form version it was made on, and replays with the oldest', async () => {
    await enqueue(7, { paths: ['a.a1'], values: { 'a.a1': 5 }, base_version: 3, form_version: 2 });
    await enqueue(7, { paths: ['a.a2'], values: { 'a.a2': 6 }, base_version: 3, form_version: 2 });
    expect(await getQueue(7)).toHaveLength(1); // same base and same form version fold together
    await enqueue(7, { paths: ['b.b1'], values: { 'b.b1': 1 }, base_version: 3, form_version: 3 });
    const queue = await getQueue(7);
    expect(queue).toHaveLength(2); // another form version never folds into an older batch
    const collapsed = collapseQueue(queue);
    expect(collapsed.form_version).toBe(2);
    expect(collapsed.paths).toEqual(['a.a1', 'a.a2', 'b.b1']);
    await clearQueue(7);
  });

  it('a queue written before the field existed has no form version', async () => {
    await enqueue(8, { paths: ['a.a1'], values: { 'a.a1': 5 }, base_version: 1 });
    expect(collapseQueue(await getQueue(8)).form_version).toBeUndefined();
  });
});

describe('P5R-03: the fill screen marks what the new version added', () => {
  it('reads the paths from the answers meta first, then from version_moved', () => {
    const moved = { from_version: 1, to_version: 2, new_fields: ['a.f2', 'rt'], at: '2026-12-26T10:00:00Z' };
    expect([...newFieldPaths({ version_moved: moved })]).toEqual(['a.f2', 'rt']);
    expect([...newFieldPaths({ version_moved: moved }, { _meta: { new_fields: ['b.x'] } })]).toEqual(['b.x']);
    expect(newFieldPaths({ version_moved: null }, {}).size).toBe(0);
    expect(newFieldPaths(undefined, { _meta: { new_fields: 'nope' } }).size).toBe(0);
  });

  it('matches whole paths only', () => {
    const set = new Set(['a.f2', 'rt']);
    expect(isNewPath(set, 'a.f2')).toBe(true);
    expect(isNewPath(set, 'a.f20')).toBe(false);
    expect(isNewPath(set, 'rt')).toBe(true);
    expect(isNewPath(undefined, 'rt')).toBe(false);
  });

  it('the renderer marks a section, a field, a row and a column; the screen passes the paths', () => {
    const renderer = src('features/forms/renderer/FormRenderer.tsx');
    expect(renderer).toContain('isNewPath(props.newFields, section.key)');
    expect(renderer).toContain('isNew={isNewPath(props.newFields, `${prefix}.${f.key}`)}');
    expect(renderer).toContain('isNewPath(props.newFields, `${prefix}.${row.key}`)');
    expect(renderer).toContain('isNewPath(props.newFields, `${prefix}.${c.key}`)');
    expect(src('app/(app)/forms/[id]/index.tsx')).toMatch(/carryLocks,\r?\n\s+newFields,/);
    expect(en.fill.new_mark).toBe('New');
  });
});

describe('P5R-07: the owner review draws its paper from the review endpoint', () => {
  it('uses form-reviews/{versionId}/paper-preview and sends no definition', () => {
    const api = src('features/builder/api.ts');
    expect(api).toContain('`form-reviews/${reviewVersionId}/paper-preview`');
    expect(api).toContain('body: { answers: body.answers, locale: body.locale }');
    const review = src('app/(app)/reviews/forms/[version].tsx');
    expect(review).toContain('reviewVersionId={versionId}');
    expect(review).not.toContain('paper={false}');
  });
});

describe('new errors have plain messages', () => {
  it('429 on a scan upload and not_approved after a withdraw and resubmit', () => {
    expect(en.builder.err.too_many_requests).toMatch(/Too many uploads/);
    expect(en.builder.err.not_approved).toMatch(/approve it again/);
    expect(en.builder.err.too_many_files).toMatch(/20/);
  });
});

describe('R7: after "Move to section" the selection follows the moved item', () => {
  const def = (): FormDefinition => ({
    key: 'k', title: { en: 'K' }, cycle: 'quarterly', subject_level: 'district',
    sections: [
      { key: 'a', title: { en: 'A' }, layout: 'fields', fields: [{ key: 'f1', type: 'integer', label: { en: 'F1' } }, { key: 'f2', type: 'integer', label: { en: 'F2' } }] },
      { key: 'b', title: { en: 'B' }, layout: 'fields', fields: [{ key: 'g1', type: 'integer', label: { en: 'G1' } }] },
    ],
  });

  it('is the end of the other section, and the end of its own section when it stays', () => {
    const from = { list: ['sections', 0, 'fields'], index: 0 };
    expect(movedItemPath(def(), from, ['sections', 1])).toEqual(['sections', 1, 'fields', 1]);
    expect(moveToSection(def(), from, ['sections', 1])).not.toBeNull();
    expect(movedItemPath(def(), from, ['sections', 0])).toEqual(['sections', 0, 'fields', 1]);
  });

  it('is null when the section cannot hold the item', () => {
    expect(movedItemPath(def(), { list: ['sections', 0, 'fields'], index: 0 }, ['sections', 9])).toBeNull();
  });
});
