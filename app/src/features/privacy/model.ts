/** The privacy notice, the help contact and account deletion (L254, L255), pure. */
export type Privacy = { text: { en?: string; lg?: string | null } | null; updated_at: string | null };

/** The notice in the app's language, else in English (never translated here); null while none is set. */
export function privacyText(privacy: Privacy | undefined, language: string): string | null {
  const text = privacy?.text;
  if (!text) return null;
  return (language === 'lg' ? text.lg : '') || text.en || null;
}

export type HelpContact = { name?: string; phone?: string; email?: string };
export type HelpLine = { kind: 'name' | 'phone' | 'email'; value: string; href: string | null };

/** What the help contact has filled in; an empty list means there is no contact to show. */
export function helpLines(help: HelpContact | undefined): HelpLine[] {
  const out: HelpLine[] = [];
  if (help?.name) out.push({ kind: 'name', value: help.name, href: null });
  if (help?.phone) out.push({ kind: 'phone', value: help.phone, href: `tel:${help.phone.replace(/[^\d+]/g, '')}` });
  if (help?.email) out.push({ kind: 'email', value: help.email, href: `mailto:${help.email}` });
  return out;
}

export type DeletionRequest = {
  id: number;
  status: 'pending' | 'closed' | 'refused' | 'withdrawn';
  requested_at: string;
  /** In `GET /me/deletion-request` and the admin's list; the answer to asking has neither. */
  decided_at?: string | null;
  /** The IT admin's words on a refusal or a close. */
  note?: string | null;
};

export type AdminDeletionRequest = DeletionRequest & {
  account: { id: number; name: string; roles: string[] } | null;
  /** The account's id beside the object, for a row whose account could not be loaded. */
  account_id?: number | null;
  reason: string;
  decided_by: { id: number; name: string } | null;
};

/**
 * Whose request a row is: the account's name; without the account, "Former user #<account id>", or
 * "User #<request id>" when the row names no account id at all.
 */
export function requesterName(
  row: Pick<AdminDeletionRequest, 'id' | 'account' | 'account_id'>, former: (id: number) => string, unknown: (id: number) => string,
): string {
  if (row.account) return row.account.name;
  return row.account_id ? former(row.account_id) : unknown(row.id);
}

export const lengthOk = (text: string, min: number, max: number): boolean => text.trim().length >= min && text.trim().length <= max;
