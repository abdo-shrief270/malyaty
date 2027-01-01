// The first of two words that are one name: عبد الرحمن, أبو بكر, Abdel Rahman.
const openings = new Set(['عبد', 'أبو', 'ابو', 'أم', 'abd', 'abdel', 'abdul', 'abu', 'abo', 'el', 'al'])

/** What to call somebody on a button. */
export function firstName(name: string): string {
  const [first = '', second] = name.trim().split(/\s+/)
  return second && openings.has(first.toLowerCase()) ? `${first} ${second}` : first
}
