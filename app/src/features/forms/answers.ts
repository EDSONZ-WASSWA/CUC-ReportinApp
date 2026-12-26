/**
 * The answers of a report as an object. PHP sends an empty array as `[]`, and the editor writes answers as
 * properties of whatever it holds: on an array they would be lost when the draft is sent (the first save of a
 * form with nothing prefilled failed with "answers is required").
 */
export function asAnswers(answers: unknown): Record<string, unknown> {
  return answers && typeof answers === 'object' && !Array.isArray(answers) ? (answers as Record<string, unknown>) : {};
}
