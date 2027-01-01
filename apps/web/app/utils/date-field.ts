/**
 * Whether the date field `name` in `root` holds something that is no date: half typed, or a day that does not exist. To the
 * page such a field is empty, and only the browser knows better. Ask before an empty date is taken for "none".
 */
export function isDateHalfTyped(root: ParentNode | null | undefined, name: string): boolean {
  return root?.querySelector<HTMLInputElement>(`input[name="${name}"]`)?.validity?.badInput ?? false
}
