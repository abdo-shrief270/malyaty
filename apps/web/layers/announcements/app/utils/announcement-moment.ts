// A moment in a form: `2027-01-01T09:00`, as <input type="datetime-local"> has it, in the time zone of this browser.

/** What the API sent, for the field. Seconds are not shown. */
export function toMomentField(iso: string | null): string {
  if (!iso) return ''
  const at = new Date(iso)
  const two = (part: number): string => String(part).padStart(2, '0')
  return `${at.getFullYear()}-${two(at.getMonth() + 1)}-${two(at.getDate())}T${two(at.getHours())}:${two(at.getMinutes())}`
}

/** What is in the field, for the API. */
export const fromMomentField = (text: string): string | null => (text ? new Date(text).toISOString() : null)
