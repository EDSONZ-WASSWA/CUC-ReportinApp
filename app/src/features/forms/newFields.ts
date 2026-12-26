import type { Answers, Submission } from './types';

/**
 * D45, P5R-03: after a publish moved a draft to a new version, the paths the
 * new version added (`section`, `section.field`, `section.column`,
 * `section.row`) are marked on the fill screen. The payload carries them in
 * `version_moved.new_fields` and in `answers._meta.new_fields`.
 */
export function newFieldPaths(submission: Pick<Submission, 'version_moved'> | undefined, answers?: Answers | null): Set<string> {
  const fromMove = submission?.version_moved?.new_fields;
  const fromMeta = (answers?._meta as { new_fields?: unknown } | undefined)?.new_fields;
  // The answers' own meta is the live copy (a poll replaces it); the payload field is the first load.
  const list = Array.isArray(fromMeta) ? fromMeta : Array.isArray(fromMove) ? fromMove : [];
  return new Set(list.filter((p): p is string => typeof p === 'string'));
}

export function isNewPath(paths: ReadonlySet<string> | undefined, path: string): boolean {
  return !!paths && paths.size > 0 && paths.has(path);
}
