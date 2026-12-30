import { createContext } from 'react';

/** Told when a text field takes or loses the cursor: no save or poll writes over the field that has it. */
export const FieldFocus = createContext<((focused: boolean) => void) | null>(null);
