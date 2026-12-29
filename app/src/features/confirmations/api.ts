import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { api } from '../../lib/api';
import { answerPath, type Answer, type Confirmation } from './model';

export function useConfirmations(enabled: boolean) {
  return useQuery({
    queryKey: ['me-confirmations'],
    enabled,
    queryFn: () => api<{ data: Confirmation[] }>('me/confirmations'),
    select: (d) => d.data,
    refetchOnMount: 'always',
  });
}

export function useAnswerConfirmation() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ item, answer }: { item: Confirmation; answer: Answer }) =>
      api<{ confirmation: Confirmation }>(answerPath(item, answer), { method: 'POST' }),
    // After a refusal too: the list is what still waits.
    onSettled: () => {
      void qc.invalidateQueries({ queryKey: ['me-confirmations'] });
      void qc.invalidateQueries({ queryKey: ['account-changes'] });
    },
  });
}
