import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

import { importReport } from '../src/features/builder/importReport';
import { issuesFromError, issueTarget } from '../src/features/builder/issueErrors';
import en from '../src/i18n/en.json';
import lg from '../src/i18n/lg.json';

const refused = (details: unknown) => Object.assign(new Error('taken'), { status: 422, code: 'display_name_taken', details });
const TEXT = 'Another form already lists under this name. Choose another.';

describe('L218.4: a name another form lists under', () => {
  it('points at the display name, or at the title when the answer says so', () => {
    const [display] = issuesFromError(refused({ field: 'display_name', form_key: 'youth_q' }))!;
    expect(display).toMatchObject({ path: 'display_name', code: 'display_name_taken', severity: 'error' });
    expect(issuesFromError(refused({ field: 'title', form_key: 'youth_q' }))![0]!.path).toBe('title');
    expect(issueTarget('display_name')).toEqual({ select: [], prop: 'display_name' });
    expect(issueTarget('title')).toEqual({ select: [], prop: 'title' });
  });

  it('has the message for the field and for the import warning list', () => {
    for (const bundle of [en, lg]) {
      expect(bundle.builder.err.display_name_taken).toBe(TEXT);
      expect(bundle.builder.io.warn.display_name_taken).toBe(TEXT);
    }
    const warning = { code: 'display_name_taken', key: 'youth_q' };
    expect(importReport({ issues: [], warnings: [warning] }).dropped).toEqual([warning]);
    const dialog = readFileSync(resolve(__dirname, '../src/features/builder/ImportDialog.tsx'), 'utf8');
    expect(dialog).toContain('builder.io.warn.${w.code}');
  });
});
