/** `GET /backups` (API_CONTRACT "Backups", L242), pure. */
export type RestoreTest = { id: number; tested_on: string; result: 'passed' | 'failed' };

export type Backup = {
  id: number;
  status: 'running' | 'succeeded' | 'failed';
  trigger: 'schedule' | 'manual';
  file_name: string | null;
  started_at: string | null;
  finished_at: string | null;
  size: number | null;
  encrypted: boolean;
  error_code: string | null;
  created_by: { id: number; name: string } | null;
  downloaded_at: string | null;
  last_restore_test: RestoreTest | null;
};

export type BackupList = {
  data: Backup[];
  summary: {
    last_success_at: string | null;
    last_failure_at: string | null;
    overdue: boolean;
    restore_test_due: boolean;
    last_restore_test: RestoreTest | null;
  };
  meta: { total: number; current_page: number; last_page: number; per_page: number };
};

/** Only an encrypted, finished file can be taken off the server (L256.12). */
export const canDownload = (b: Pick<Backup, 'status' | 'encrypted'>): boolean => b.status === 'succeeded' && b.encrypted;

export const megabytes = (size: number | null): string | null => (size == null ? null : `${(size / 1024 / 1024).toFixed(2)} MB`);

const RUN_CODES = ['backup_key_missing', 'encryption_unavailable', 'backup_failed', 'backup_running'];

/** The key of the message for a refused run; null to show the server's own. */
export const runErrorKey = (code: string | undefined): string | null => (code && RUN_CODES.includes(code) ? `backups.error.${code}` : null);

export type RestoreDraft = { tested_on: string; result: 'passed' | 'failed'; notes: string };

/** `POST /backups/{id}/restore-tests` (L261.3): a date on or before today, notes up to 2000 characters. */
export const restoreReady = (d: RestoreDraft, today: string): boolean => /^\d{4}-\d{2}-\d{2}$/.test(d.tested_on) && d.tested_on <= today && d.notes.length <= 2000;

export const restoreBody = (d: RestoreDraft): RestoreDraft => ({ ...d, notes: d.notes.trim() });
