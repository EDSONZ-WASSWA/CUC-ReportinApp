import { useState } from 'react';

import { useConfig } from '../../lib/ConfigProvider';

/** The print language choice of a paper (default English, as the originals); offered only with more than one language. */
export function usePaperLanguages() {
  const { config } = useConfig();
  const [value, set] = useState('en');
  const options = config.languages.enabled.map((l) => ({ value: l, label: l.toUpperCase() }));
  return { value, set, options };
}
