/** What the form renderer needs to know about a church's treasury report: its church, the report and the names to offer. */
import { createContext, useContext, useMemo, type ReactNode } from 'react';

import { useOnline } from '../../../offline/net';
import type { Submission } from '../../forms/types';
import { useGivers, useLocalFunds } from './api';
import { isTreasuryDefinition, type Giver, type LocalFund } from './model';

export type TreasuryForm = {
  submission: Submission;
  churchId?: number;
  /** Names kept in memory only, for the type-ahead with no connection. */
  known: Giver[];
  funds: LocalFund[] | undefined;
};

const Ctx = createContext<TreasuryForm | null>(null);
export const useTreasuryForm = (): TreasuryForm | null => useContext(Ctx);

/** Wraps a report's screen; a report that is not a treasury one passes through untouched. */
export function TreasuryProvider({ submission, editable, children }: { submission: Submission | undefined; editable: boolean; children: ReactNode }) {
  const treasury = isTreasuryDefinition(submission?.definition);
  const churchId = treasury ? submission?.subject?.church?.id ?? (submission?.subject?.type === 'church' ? submission.subject.id : undefined) : undefined;
  const online = useOnline();
  const list = useGivers(churchId, { per_page: 200 }, editable && online);
  const funds = useLocalFunds(churchId, treasury);
  const value = useMemo<TreasuryForm | null>(
    () => (treasury && submission ? { submission, churchId, known: list.data?.data ?? [], funds: funds.data?.data } : null),
    [treasury, submission, churchId, list.data, funds.data],
  );
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}
