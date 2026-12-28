import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

import { formName } from '../src/lib/formName';

const source = (file: string) => readFileSync(resolve(__dirname, '../src', file), 'utf8');

describe('L214.3: the review queue and the request lists name a form by its display name', () => {
  it('takes display_name beside name, and name until the server sends it', () => {
    const name = 'YOUTH MINISTRIES REPORTING ACTIVITIES';
    expect(formName({ name, display_name: 'Youth Ministries Quarterly Report' })).toBe('Youth Ministries Quarterly Report');
    expect(formName({ name, display_name: null })).toBe(name);
    expect(formName({ name })).toBe(name);
  });

  // The screens are React Native, which these node tests do not render: the source is checked.
  it.each(['app/(app)/requests/forms/index.tsx', 'app/(app)/admin/forms/index.tsx', 'features/requests/RequestCard.tsx'])('%s reads no raw form name', (file) => {
    const text = source(file);
    expect(text).toContain('formName(r.form)');
    expect(text).not.toContain('r.form.name');
  });

  it('the verification page keeps the printed name', () => {
    expect(source('app/(app)/v/[token].tsx')).toContain('v.form.name');
  });
});
