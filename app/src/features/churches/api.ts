import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { api } from '../../lib/api';

export type Church = {
  id: number;
  district_id: number;
  district: string | null;
  zone: string | null;
  name: string;
  type: 'organised' | 'company' | 'branch';
  active: boolean;
  sort: number;
};

export function useChurches(districtId?: number) {
  const params = districtId ? `?district=${districtId}` : '';
  return useQuery({
    queryKey: ['churches', districtId ?? 'own'],
    queryFn: () => api<{ data: Church[] }>(`churches${params}`),
    select: (d) => d.data,
  });
}

export function useSaveChurch() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ id, ...body }: { id?: number; district_id?: number; name: string; type: string; active?: boolean; sort?: number }) =>
      id
        ? api<{ church: Church }>(`churches/${id}`, { method: 'PUT', body })
        : api<{ church: Church }>('churches', { method: 'POST', body }),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ['churches'] }),
  });
}
