import { useInfiniteQuery } from '@tanstack/react-query';

import { api } from '../../lib/api';
import { staffPath, type StaffFilters, type StaffPage } from './model';

export type { StaffMember, StaffPosting } from './model';

/** `GET /staff` (staff.view, D19, L227): approved accounts of the caller's conference, by name, in pages. Read-only. */
export function useStaff(filters: StaffFilters, enabled = true) {
  return useInfiniteQuery({
    queryKey: ['staff', staffPath(filters, 1)],
    enabled,
    initialPageParam: 1,
    queryFn: ({ pageParam }) => api<StaffPage>(staffPath(filters, pageParam)),
    getNextPageParam: (last) => (last.meta.current_page < last.meta.last_page ? last.meta.current_page + 1 : undefined),
  });
}

/** A phone number reduced to what `tel:` accepts. */
export function telHref(phone: string): string {
  return `tel:${phone.replace(/[^\d+]/g, '')}`;
}
