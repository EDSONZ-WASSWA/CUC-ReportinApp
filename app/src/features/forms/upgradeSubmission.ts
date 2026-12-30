import { asAnswers } from './answers';
import { toV2 } from './upgrade';
import type { Submission } from './types';

/** Upgrades the definition inside a submission to schema v2 (L106) and makes the answers an object. Same object when nothing changes. */
export function upgradeSubmission(submission: Submission): Submission {
  if (!submission) return submission;
  const answers = submission.answers;
  const read = answers == null ? answers : asAnswers(answers, submission.definition);
  const fixed = read === answers ? submission : { ...submission, answers: read };
  const def = fixed.definition;
  if (!def) return fixed;
  const upgraded = toV2(def);
  return upgraded === def ? fixed : { ...fixed, definition: upgraded };
}
