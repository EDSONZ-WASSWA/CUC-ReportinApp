/** The fund list of the weekly report (`money.fund_columns`, L304.1, D91): the server's rules, checked while typing. */
export type FundKind = 'trust' | 'local' | 'combined';
export type Fund = { key: string; label: { en: string; lg?: string }; kind: FundKind; group?: string; order: number; active: boolean };

export const FUND_KINDS: readonly FundKind[] = ['trust', 'local', 'combined'];
export const MAX_FUNDS = 40;
const KEY = /^[a-z][a-z0-9_]{0,31}$/;

export function asFunds(value: unknown): Fund[] {
  return Array.isArray(value) ? [...(value as Fund[])].sort((a, b) => a.order - b.order || a.key.localeCompare(b.key)) : [];
}

/** The order is the list's order; a group travels only on a combined fund, a Luganda name only when written. */
export function cleanFunds(funds: readonly Fund[]): Fund[] {
  return funds.map((f, i) => ({
    key: f.key,
    label: f.label.lg?.trim() ? { en: f.label.en, lg: f.label.lg } : { en: f.label.en },
    kind: f.kind,
    ...(f.kind === 'combined' ? { group: f.group ?? '' } : {}),
    order: i + 1,
    active: f.active,
  }));
}

export function moveFund(funds: readonly Fund[], index: number, by: -1 | 1): Fund[] {
  const to = index + by;
  if (to < 0 || to >= funds.length) return [...funds];
  const next = [...funds];
  [next[index], next[to]] = [next[to], next[index]];
  return cleanFunds(next);
}

export type FundProblem = 'key_format' | 'key_local' | 'key_taken' | 'name' | 'group';

export function fundProblem(funds: readonly Fund[], index: number): FundProblem | null {
  const f = funds[index];
  if (!KEY.test(f.key)) return 'key_format';
  if (/^local_\d+$/.test(f.key)) return 'key_local';
  if (funds.some((o, i) => i !== index && o.key === f.key)) return 'key_taken';
  if (!f.label.en.trim()) return 'name';
  if (f.kind === 'combined' && !KEY.test(f.group ?? '')) return 'group';
  return null;
}
