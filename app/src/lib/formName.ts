/**
 * The name a list, chart, roster or picker gives a form (L213.1): its display name, else what the
 * route sends (`title` or `name`). The paper keeps its own title and never reads this.
 */
export function formName(form: { display_name?: string | null; title?: string | null; name?: string | null }): string {
  return form.display_name || form.title || form.name || '';
}
