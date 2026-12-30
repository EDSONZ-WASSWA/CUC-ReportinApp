import type { TFunction } from 'i18next';

import { ApiError } from '../../lib/api';
import { hiddenProblemsCount } from './editReview';

/** The words for a failed edit or ask-to-edit call (L176, L182): known codes and being offline are translated. */
export function editErrorText(e: unknown, t: TFunction): string {
  if (e instanceof ApiError) {
    if (e.status === 0) return t('reports.edit_needs_connection');
    switch (e.code) {
      case 'edit_window_closed': return t('reports.edit_window_closed');
      case 'period_audited': {
        const by = (e.details as { by?: string | null } | undefined)?.by;
        return by ? t('p11.audit.period_audited', { name: by }) : t('p11.refused.period_audited_unnamed');
      }
      case 'rollup_locked': return t('p11.rollup.locked_edit');
      case 'hidden_problems': return t('reports.edit_hidden_blocked', { count: Math.max(1, hiddenProblemsCount(e.details)) });
      case 'warnings_unacknowledged': return t('reports.edit_warnings_unacknowledged');
      case 'edit_conflict':
      case 'version_conflict':
      case 'draft_conflict':
      case 'stale_version': return t('reports.edit_conflict');
      case 'edit_request_exists':
      case 'already_requested': return t('reports.ask_already');
      case 'forbidden': return t('reports.edit_forbidden');
      default: if (e.status === 403) return t('reports.edit_forbidden');
    }
  }
  return t('reports.edit_failed');
}
