/**
 * Phase 10 (L270.1, L277): nothing personal and no figure leaves for Sentry. The events below have the shapes
 * the SDK builds; each carries a seeded name, phone number, email address and amount.
 */
import { afterEach, describe, expect, it } from 'vitest';

import { oncePerSession, scrubBreadcrumb, scrubEvent, scrubPath, scrubText, sentryOptions, setSensitive } from '../src/lib/scrub';

const NAME = 'Mary Nakato';
const PHONE = '+256 772 123456';
const EMAIL = 'mary.nakato@example.test';
const AMOUNT = '1,250,000';
const SEEDS = ['Mary', 'Nakato', '772', '123456', 'mary.nakato', '@example.test', '1,250', '250,000', '1250000'];

const clean = (value: unknown) => {
  const text = JSON.stringify(value);
  for (const seed of SEEDS) expect(text, seed).not.toContain(seed);
};

afterEach(() => setSensitive([]));

const event = () => ({
  event_id: 'a'.repeat(32),
  platform: 'javascript',
  release: 'com.example.app@1.0.0+42',
  server_name: NAME,
  message: `Could not save ${NAME} (${EMAIL}, ${PHONE}) UGX ${AMOUNT}`,
  exception: {
    values: [{
      type: 'TypeError',
      value: `Cannot read properties of undefined (reading '${NAME}') for ${EMAIL} ${PHONE} amount 1250000`,
      mechanism: { type: 'onerror', handled: false, data: { name: NAME } },
      stacktrace: {
        frames: [{ filename: 'app:///index.bundle?platform=android&name=Mary', function: 'save', lineno: 12, colno: 3, in_app: true, vars: { name: NAME, amount: AMOUNT }, context_line: `const x = "${NAME}";` }],
      },
    }],
  },
  request: { url: `https://api.example.test/api/v1/search?q=${NAME}`, data: { answers: { name: NAME, tithe: AMOUNT } }, headers: { Authorization: 'Bearer abc' } },
  extra: { answers: { giver: NAME, phone: PHONE, email: EMAIL, amount: AMOUNT }, body: AMOUNT },
  modules: { a: NAME },
  contexts: {
    device: { model: 'Tecno Camon 30', name: `${NAME}'s phone`, device_unique_identifier: PHONE },
    os: { name: 'Android', version: '14' },
    state: { form: { name: NAME, amount: AMOUNT } },
    profile: { email: EMAIL },
  },
  tags: { screen: '/reports/[id]', note: `${NAME} ${PHONE}` },
  user: { id: '7', email: EMAIL, username: NAME, ip_address: '41.210.1.9' },
  breadcrumbs: [
    { category: 'console', message: `${NAME} ${AMOUNT}` },
    { category: 'ui.click', message: NAME },
    { category: 'navigation', data: { from: '/reports/812', to: `/search?q=${NAME}` } },
    { category: 'fetch', type: 'http', data: { method: 'PUT', url: `https://api.example.test/api/v1/submissions/812?name=${NAME}`, status_code: 500, request_body: AMOUNT, response_body: EMAIL } },
    { category: 'xhr', data: { method: 'GET', url: 'http://api.test/api/v1/me', status_code: 200 } },
    { category: 'sentry.event', message: EMAIL },
  ],
});

describe('the scrubber', () => {
  it('lets no seeded name, phone number, email or amount through, anywhere in an event', () => {
    const out = scrubEvent(event() as never) as unknown as Record<string, any>;
    clean(out);
    for (const gone of ['request', 'extra', 'modules', 'server_name']) expect(out[gone]).toBeUndefined();
    expect(out.user).toEqual({ id: '7' });
    expect(out.contexts).toEqual({ device: { model: 'Tecno Camon 30' }, os: { name: 'Android', version: '14' } });
    expect(out.exception.values[0].type).toBe('TypeError');
    expect(out.exception.values[0].stacktrace.frames[0]).toEqual({ filename: 'app:///index.bundle', function: 'save', lineno: 12, colno: 3, in_app: true });
    expect(out.tags.screen).toBe('/reports/[id]');
  });

  it('keeps only navigation and HTTP status breadcrumbs, without ids or query strings', () => {
    const out = scrubEvent(event() as never) as unknown as { breadcrumbs: { category: string; data: unknown }[] };
    expect(out.breadcrumbs.map((b) => b.category)).toEqual(['navigation', 'fetch', 'xhr']);
    expect(out.breadcrumbs[0]!.data).toEqual({ from: '/reports/[id]', to: '/search' });
    expect(out.breadcrumbs[1]!.data).toEqual({ method: 'PUT', url: 'https://api.example.test/api/v1/submissions/[id]', status_code: 500 });
    expect(scrubBreadcrumb({ category: 'console', message: 'x' })).toBeNull();
    expect(scrubBreadcrumb({ message: 'no category' })).toBeNull();
  });

  it('sends a refused request as its status and code, not as the server’s words', () => {
    const out = scrubEvent(
      { exception: { values: [{ type: 'ApiError', value: `${NAME} already has a report` }] } } as never,
      { originalException: { name: 'ApiError', status: 409, code: 'draft_conflict', requestId: 'K7Q2M9XD4TWP' } },
    ) as unknown as { exception: { values: { value: string }[] }; tags: Record<string, string> };
    expect(out.exception.values[0]!.value).toBe('409 draft_conflict');
    expect(out.tags.request_id).toBe('K7Q2M9XD4TWP');
    clean(out);
  });

  it('removes the signed-in person’s own details however they are written', () => {
    setSensitive(['okello', 'o@x.ug', '0772123456']);
    expect(scrubText('OKELLO failed; okello again')).toBe('[hidden] failed; [hidden] again');
  });

  it('keeps what a developer needs', () => {
    expect(scrubText("Cannot read properties of undefined (reading 'answers')")).toBe("Cannot read properties of undefined (reading 'answers')");
    expect(scrubPath('https://api.example.test/api/v1/forms/youth_q/periods/12/draft?x=1')).toBe('https://api.example.test/api/v1/forms/youth_q/periods/[id]/draft');
  });

  it('sends one copy of an error per session', () => {
    const first = oncePerSession();
    const e = scrubEvent(event() as never);
    expect([first(e), first(e), first({ message: 'another' } as never)]).toEqual([true, false, true]);
  });

  it('is set up without personal data, tracing, screenshots or native breadcrumbs', () => {
    const options = sentryOptions('https://k@o1.ingest.sentry.io/1');
    expect(options).toMatchObject({ sendDefaultPii: false, tracesSampleRate: 0, attachScreenshot: false, attachViewHierarchy: false, enableAutoBreadcrumbTracking: false, enableNetworkBreadcrumbs: false });
    const sent = options.beforeSend!(event() as never, {});
    clean(sent);
    expect(options.beforeSend!(event() as never, {})).toBeNull();
  });
});
