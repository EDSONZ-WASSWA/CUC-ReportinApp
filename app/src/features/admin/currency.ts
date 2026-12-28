/** The currency form (L248.4), pure. */
export type CurrencyDraft = { code: string; name: string; symbol: string; decimals: string; is_default: boolean; active: boolean };

export const EMPTY_CURRENCY: CurrencyDraft = { code: '', name: '', symbol: '', decimals: '0', is_default: false, active: true };

export const currencyReady = (d: CurrencyDraft): boolean =>
  d.code.trim() !== '' && d.name.trim() !== '' && d.symbol.trim() !== '' && /^[0-4]$/.test(d.decimals.trim());

/** `POST` sends the code; `PUT` never does, and carries whether it stays active. */
export function currencyBody(d: CurrencyDraft, isNew: boolean): Record<string, unknown> {
  const body = { name: d.name.trim(), symbol: d.symbol.trim(), decimals: Number(d.decimals), is_default: d.is_default };
  return isNew ? { code: d.code.trim().toUpperCase(), ...body } : { ...body, active: d.active };
}

/** `422 default_currency_required`: the only default was unset or switched off. */
export function currencyErrorKey(error: unknown): string | null {
  return (error as { code?: string } | null)?.code === 'default_currency_required' ? 'currencies.default_required' : null;
}
