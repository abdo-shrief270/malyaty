import { westernDigits } from '../../../../app/utils/two-factor'
import { MINUTES_OF_DAY } from '../../../projects/app/utils/work'
import type { ProjectSummary } from '#layers/projects/app/types/projects'
import type { TimeEntry, TimeEntryInput } from '../types/time'

/** What somebody fills in about time they worked. Hours and minutes stay as they are typed. */
export interface TimeDraft {
  project: ProjectSummary | null
  day: string
  hours: string
  minutes: string
  note: string
  billable: boolean
}

export const timeDraftOf = (entry: TimeEntry): TimeDraft => ({
  project: { ...entry.project },
  day: entry.worked_on,
  hours: String(Math.floor(entry.minutes / 60)),
  minutes: String(entry.minutes % 60),
  note: entry.note ?? '',
  billable: entry.billable,
})

const whole = (text: string): number | null => {
  const digits = westernDigits(text).trim()
  return !digits ? 0 : /^\d{1,4}$/.test(digits) ? Number(digits) : null
}

export type DurationProblem = 'missing' | 'hours' | 'minutes' | 'long'

/** The minutes of `hours` and `minutes` as typed, or what is wrong with them. Empty is none of it. */
export function readDuration(hours: string, minutes: string): { minutes: number; problem: null } | { minutes: null; problem: DurationProblem } {
  const refused = (problem: DurationProblem) => ({ minutes: null, problem })
  const [h, m] = [whole(hours), whole(minutes)]
  if (h === null) return refused('hours')
  // "90" minutes are an hour and a half, as people say it; with hours beside them they are a slip.
  if (m === null || (h > 0 && m > 59)) return refused('minutes')
  const all = h * 60 + m
  if (!all) return refused('missing')
  return all > MINUTES_OF_DAY ? refused('long') : { minutes: all, problem: null }
}

export function timeInput(draft: TimeDraft): TimeEntryInput {
  return { project_id: draft.project!.id, worked_on: draft.day, minutes: readDuration(draft.hours, draft.minutes).minutes!, note: draft.note.trim() || null, billable: draft.billable }
}

export interface TimeDay {
  day: string
  entries: TimeEntry[]
  /** Null while there may be more of this day on the next page. */
  minutes: number | null
}

/** The entries by day, in the order they came. */
export function timeDays(entries: TimeEntry[], hasMore: boolean): TimeDay[] {
  const days: TimeDay[] = []
  for (const entry of entries) {
    const last = days.at(-1)
    if (last?.day === entry.worked_on) last.entries.push(entry)
    else days.push({ day: entry.worked_on, entries: [entry], minutes: 0 })
  }
  return days.map((day, at) => ({ ...day, minutes: hasMore && at === days.length - 1 ? null : day.entries.reduce((sum, entry) => sum + entry.minutes, 0) }))
}

export const monthStart = (day: string): string => `${day.slice(0, 8)}01`

export interface UnbilledProject extends ProjectSummary {
  minutes: number
}

/** The time that can go on an invoice, by project, the most first. */
export function unbilledByProject(entries: TimeEntry[]): UnbilledProject[] {
  const found = new Map<string, UnbilledProject>()
  for (const { project, minutes } of entries) found.set(project.id, { ...project, minutes: (found.get(project.id)?.minutes ?? 0) + minutes })
  return [...found.values()].sort((a, b) => b.minutes - a.minutes)
}
