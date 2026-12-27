import { createContext, useContext, useMemo, useState, type ReactNode } from 'react';

import { useAuth } from './auth';
import { viewKind, type ViewKind, type ViewScope } from './viewScope';

type Scope = ViewScope;
type Value = ViewKind & { scope: Scope; setScope: (s: Scope) => void };

const Ctx = createContext<Value | null>(null);

/** Holds the view choice (district, zone, department) of a dual-role user, so Home, Reports and the menu follow it. */
export function ViewScopeProvider({ children }: { children: ReactNode }) {
  const { user } = useAuth();
  const kind = useMemo(() => viewKind(user), [user]);
  const [chosen, setChosen] = useState<Scope | null>(null);
  const scope: Scope = kind.dual && chosen && kind.views.includes(chosen) ? chosen : kind.start;
  const value = useMemo(() => ({ ...kind, scope, setScope: setChosen }), [kind, scope]);
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}

export function useViewScope(): Value {
  const v = useContext(Ctx);
  if (!v) throw new Error('useViewScope must be used inside ViewScopeProvider');
  return v;
}
