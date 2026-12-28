/** System status (L252): `GET /admin/system/status` and `/releases`. No secret is ever in these answers. */
export type Release = { version: string | null; commit: string | null; built_at: string | null; deployed_at: string | null };

export type Task = {
  command: string;
  schedule: string;
  last_started_at: string | null;
  last_finished_at: string | null;
  last_result: 'success' | 'failure' | null;
  last_duration_ms: number | null;
};

export type SystemStatus = {
  checked_at: string;
  versions: { app: string | null; php: string | null; laravel: string | null; database: string | null };
  database: { size_bytes: number | null; pending_migrations: number };
  storage: { free_bytes: number | null; total_bytes: number | null; used_pct: number | null };
  queue: { pending: number; oldest_pending_at: string | null; failed: number; last_failed_at: string | null };
  scheduler: { last_tick_at: string | null; ok: boolean };
  tasks: Task[];
  backup: { last_status: string | null; last_success_at: string | null; overdue: boolean };
  integrations: {
    mail?: { configured: boolean; mailer: string | null };
    push?: { native: boolean; web: boolean };
    pdf?: { ok: boolean };
    excel?: { ok: boolean };
    storage?: { writable: boolean };
    sms?: { status: string };
  };
  release: Release | null;
  environment: { name: string; debug: boolean };
};

export type IntegrationState = 'ok' | 'missing' | 'future';
export type Integration = { key: string; state: IntegrationState; detail?: string };

/** Whether each integration is set up, one line each. */
export function integrations(i: SystemStatus['integrations']): Integration[] {
  const flag = (key: string, ok: boolean | undefined, detail?: string | null): Integration =>
    ({ key, state: ok ? 'ok' : 'missing', detail: detail ?? undefined });
  return [
    flag('mail', i.mail?.configured, i.mail?.mailer),
    flag('push_native', i.push?.native),
    flag('push_web', i.push?.web),
    flag('pdf', i.pdf?.ok),
    flag('excel', i.excel?.ok),
    flag('storage', i.storage?.writable),
    { key: 'sms', state: 'future' },
  ];
}

export function byteSize(bytes: number | null | undefined): string {
  if (bytes == null) return '—';
  if (bytes >= 1024 ** 3) return `${(bytes / 1024 ** 3).toFixed(1)} GB`;
  return `${(bytes / 1024 ** 2).toFixed(1)} MB`;
}
