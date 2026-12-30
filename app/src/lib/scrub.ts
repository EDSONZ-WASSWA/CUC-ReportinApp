/**
 * The one scrubber of everything sent to Sentry (L270.1, L277): no request or answer body, query string, form
 * answer, name, email, phone number or amount. It keeps what is on its lists and drops the rest, so a field a
 * later library version adds does not leave the device by default. Pure, so Vitest runs it in node.
 */
import type { Breadcrumb, ErrorEvent, ReactNativeOptions } from '@sentry/react-native';

type EventHint = Parameters<NonNullable<ReactNativeOptions['beforeSend']>>[1];

const HIDDEN = '[hidden]';

let sensitive: string[] = [];

/** The signed-in person's own name, email and phone, removed wherever they turn up. */
export function setSensitive(values: (string | null | undefined)[]): void {
  sensitive = values.filter((v): v is string => !!v && v.trim().length >= 3).map((v) => v.trim().toLowerCase());
}

function cut(text: string, needle: string): string {
  let out = text;
  for (let at = out.toLowerCase().indexOf(needle); at >= 0; at = out.toLowerCase().indexOf(needle)) {
    out = out.slice(0, at) + HIDDEN + out.slice(at + needle.length);
  }
  return out;
}

export function scrubText(text: string): string {
  const out = sensitive.reduce(cut, text);
  return out
    .replace(/[^\s@"'<>(),;:]+@[^\s@"'<>(),;:]+\.[A-Za-z]{2,}/g, HIDDEN)
    .replace(/Bearer\s+\S+/gi, `Bearer ${HIDDEN}`)
    .replace(/\?[^\s"')\]]+/g, '')
    // Quoted text stays only when it reads as a property or variable name.
    .replace(/(["'`])((?:(?!\1).)*)\1/g, (all, q: string, inner: string) => (/^[a-z_$][A-Za-z0-9_$.]{0,40}$/.test(inner) ? all : `${q}${HIDDEN}${q}`))
    // Phone numbers, amounts and ids: any run of three or more digits, with its separators.
    .replace(/\+?\d(?:[\s.,-]?\d){2,}/g, HIDDEN)
    // Two or more capitalised words together read as a name.
    .replace(/\b\p{Lu}[\p{Ll}'’]+(?:[ \t]+\p{Lu}[\p{Ll}'’]+)+/gu, HIDDEN);
}

/** A URL or route as a pattern: no query, no fragment, ids replaced. */
export function scrubPath(value: unknown): string | undefined {
  if (typeof value !== 'string') return undefined;
  const bare = value.split(/[?#]/)[0]!;
  return bare
    .split('/')
    .map((part, i) => {
      if (i < 3 && /^[a-z]+:$|^$/i.test(part)) return part;
      return /^\d+$|^[A-Za-z0-9_-]{20,}$|%40|@/.test(part) ? '[id]' : part;
    })
    .join('/');
}

/** Only where the person went and what the server answered. */
export function scrubBreadcrumb(crumb: Breadcrumb): Breadcrumb | null {
  const data = (crumb.data ?? {}) as Record<string, unknown>;
  if (crumb.category === 'navigation') {
    return { category: 'navigation', timestamp: crumb.timestamp, data: { from: scrubPath(data.from), to: scrubPath(data.to) } };
  }
  if (crumb.category === 'fetch' || crumb.category === 'xhr' || crumb.category === 'http') {
    return {
      category: crumb.category,
      type: crumb.type,
      level: crumb.level,
      timestamp: crumb.timestamp,
      data: { method: data.method, url: scrubPath(data.url), status_code: data.status_code },
    };
  }
  return null;
}

type Loose = Record<string, unknown>;

const pick = (source: unknown, keys: string[]): Loose => {
  const from = (source ?? {}) as Loose;
  return Object.fromEntries(keys.filter((k) => from[k] !== undefined).map((k) => [k, from[k]]));
};

const FRAME = ['filename', 'abs_path', 'function', 'module', 'lineno', 'colno', 'in_app', 'platform', 'instruction_addr', 'image_addr', 'symbol_addr', 'package', 'debug_id'];

function scrubStack(stacktrace: unknown): unknown {
  const frames = (stacktrace as { frames?: Loose[] } | undefined)?.frames;
  if (!frames) return undefined;
  return {
    frames: frames.map((frame) => {
      const kept = pick(frame, FRAME);
      for (const k of ['filename', 'abs_path']) if (typeof kept[k] === 'string') kept[k] = (kept[k] as string).split('?')[0];
      return kept;
    }),
  };
}

const CONTEXTS: Record<string, string[]> = {
  app: ['app_version', 'app_build', 'app_identifier', 'app_name', 'in_foreground'],
  os: ['name', 'version', 'build', 'kernel_version'],
  device: ['model', 'model_id', 'family', 'brand', 'manufacturer', 'arch', 'simulator', 'memory_size', 'free_memory', 'storage_size', 'free_storage', 'orientation', 'screen_width_pixels', 'screen_height_pixels', 'low_memory'],
  runtime: ['name', 'version'],
  react_native_context: ['js_engine', 'turbo_module', 'fabric', 'react_native_version', 'expo', 'hermes_version', 'hermes_debug_info'],
};

const TOP = ['event_id', 'timestamp', 'platform', 'level', 'logger', 'release', 'dist', 'environment', 'sdk', 'type', 'fingerprint', 'debug_meta', 'sdkProcessingMetadata'];

export function scrubEvent(event: ErrorEvent, hint?: EventHint): ErrorEvent {
  const source = event as unknown as Loose;
  const out = pick(source, TOP);
  // A refused request's message is the server's own words: only its status and code go.
  const original = hint?.originalException as { name?: unknown; status?: unknown; code?: unknown; requestId?: unknown } | undefined;
  const refused = original?.name === 'ApiError' ? `${original.status} ${original.code}` : null;

  if (event.message) out.message = refused ?? scrubText(String(event.message));
  if (event.exception?.values) {
    out.exception = {
      values: event.exception.values.map((v) => ({
        ...pick(v, ['type', 'module', 'thread_id', 'mechanism']),
        ...(v.mechanism ? { mechanism: pick(v.mechanism, ['type', 'handled']) } : {}),
        value: refused ?? (v.value === undefined ? undefined : scrubText(String(v.value))),
        stacktrace: scrubStack(v.stacktrace),
      })),
    };
  }
  const threads = (source.threads as { values?: Loose[] } | undefined)?.values;
  if (threads) out.threads = { values: threads.map((th) => ({ ...pick(th, ['id', 'crashed', 'current']), stacktrace: scrubStack(th.stacktrace) })) };

  if (event.contexts) {
    out.contexts = Object.fromEntries(
      Object.entries(CONTEXTS).filter(([name]) => (event.contexts as Loose)[name]).map(([name, keys]) => [name, pick((event.contexts as Loose)[name], keys)]),
    );
  }
  const tags: Loose = {};
  for (const [name, value] of Object.entries((event.tags ?? {}) as Loose)) {
    if (name === 'screen') tags[name] = scrubPath(value);
    else tags[name] = typeof value === 'string' ? scrubText(value) : value;
  }
  if (typeof original?.requestId === 'string') tags.request_id = original.requestId;
  out.tags = tags;
  if (event.user?.id !== undefined) out.user = { id: String(event.user.id) };
  if (event.transaction) out.transaction = scrubPath(event.transaction);
  out.breadcrumbs = (event.breadcrumbs ?? []).map(scrubBreadcrumb).filter((b): b is Breadcrumb => b !== null);
  return out as unknown as ErrorEvent;
}

/** L270.4: at most one copy of an error per session, to stay inside the free plan. */
export function oncePerSession(): (event: ErrorEvent) => boolean {
  const seen = new Set<string>();
  return (event) => {
    const first = event.exception?.values?.[0];
    const frame = first?.stacktrace?.frames?.at(-1);
    const key = JSON.stringify([first?.type, first?.value ?? event.message, frame?.filename, frame?.lineno, frame?.colno]);
    if (seen.has(key)) return false;
    seen.add(key);
    return true;
  };
}

export function sentryOptions(dsn: string): ReactNativeOptions {
  const firstTime = oncePerSession();
  return {
    dsn,
    sendDefaultPii: false,
    tracesSampleRate: 0,
    enableAutoPerformanceTracing: false,
    enableAutoSessionTracking: false,
    enableCaptureFailedRequests: false,
    attachScreenshot: false,
    attachViewHierarchy: false,
    reportAccessibilityIdentifier: false,
    // The native layers record breadcrumbs that never pass `beforeBreadcrumb`.
    enableAutoBreadcrumbTracking: false,
    enableActivityLifecycleBreadcrumbs: false,
    enableAppLifecycleBreadcrumbs: false,
    enableSystemEventBreadcrumbs: false,
    enableAppComponentBreadcrumbs: false,
    enableNetworkBreadcrumbs: false,
    enableNetworkEventBreadcrumbs: false,
    enableUserInteractionTracing: false,
    beforeSend: (event, hint) => {
      const scrubbed = scrubEvent(event, hint);
      return firstTime(scrubbed) ? scrubbed : null;
    },
    beforeBreadcrumb: scrubBreadcrumb,
  };
}
