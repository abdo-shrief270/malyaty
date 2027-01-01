// The hijri calendar of Umm al-Qura, as the browser knows it, for the pages about zakat. Days are plain dates.

export interface HijriDay {
  year: number
  month: number
  day: number
}

const written = new Intl.DateTimeFormat('en-US', { calendar: 'islamic-umalqura', numberingSystem: 'latn', year: 'numeric', month: 'numeric', day: 'numeric', timeZone: 'UTC' })
const DAY = 86_400_000

/** What a day is called in the hijri calendar. */
export function hijriOf(date: string): HijriDay {
  const parts = Object.fromEntries(written.formatToParts(new Date(`${date}T00:00:00Z`)).map(({ type, value }) => [type, value]))
  return { year: Number.parseInt(parts.year ?? '', 10), month: Number(parts.month), day: Number(parts.day) }
}

const daysInto = ({ year, month, day }: HijriDay): number => Math.round((year - 1) * 354.36708 + (month - 1) * 29.530589 + day)

/** The day itself. Null when its month has no such day: some have 29. */
export function dayOfHijri(wanted: HijriDay): string | null {
  // 1 Muharram of the year 1 was 19 July 622 (gregorian). Counted from there it is off by a few days at most.
  const near = Date.UTC(622, 6, 19) + (daysInto(wanted) - 1) * DAY
  for (let off = -4; off <= 4; off++) {
    const date = new Date(near + off * DAY).toISOString().slice(0, 10)
    const now = hijriOf(date)
    if (now.year === wanted.year && now.month === wanted.month && now.day === wanted.day) return date
  }
  return null
}
