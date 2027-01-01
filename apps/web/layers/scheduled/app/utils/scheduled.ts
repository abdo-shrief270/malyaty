import type { ConfirmInput, ScheduledDirection, ScheduledFrequency, ScheduledItem, ScheduledOccurrence, ScheduleInput, SchedulePreview, SimpleKind } from '../types/scheduled'

/** What simply repeats and the way its money goes, in the order of the form. What is paid in parts is in schedule-plan.ts. */
export const scheduledKinds = { recurring_expense: 'outflow', subscription: 'outflow', variable_bill: 'outflow', salary: 'inflow', recurring_income: 'inflow' } as const satisfies Record<SimpleKind, ScheduledDirection>
export const kindsOf = (direction: ScheduledDirection | null): SimpleKind[] => (Object.keys(scheduledKinds) as SimpleKind[]).filter((kind) => !direction || scheduledKinds[kind] === direction)

export type Rhythm = Pick<ScheduleInput, 'frequency' | 'interval'>
/** How often things mostly repeat; everything else is `other`, with a number and a unit. */
export const usualRhythms = ['weekly:1', 'weekly:2', 'monthly:1', 'quarterly:1', 'monthly:6', 'yearly:1'] as const
export const rhythmKey = ({ frequency, interval }: Rhythm): string => `${frequency}:${interval}`
export function rhythmOf(key: string): Rhythm {
  const [frequency, interval] = key.split(':')
  return { frequency: frequency as ScheduledFrequency, interval: Number(interval) }
}

/** The most the API takes for a schedule. */
export const MAX_INTERVAL = 366
export const MAX_TIMES = 1200
export const isWholeUpTo = (value: number | null, most: number): value is number => value !== null && Number.isInteger(value) && value >= 1 && value <= most

/** Its day has come. */
export const isWaitingForYou = (occurrence: ScheduledOccurrence): boolean => occurrence.status === 'due' || occurrence.status === 'overdue'

/** What a form about one day starts with: what waits already, or the plan. A day to come was paid today. */
export function startOf(occurrence: ScheduledOccurrence, today: string): Required<ConfirmInput> {
  const { transaction } = occurrence
  const day = transaction?.occurred_on ?? occurrence.due_on
  return {
    amount: transaction?.amount ?? occurrence.amount,
    occurred_on: day > today ? today : day,
    account_id: transaction?.account_id ?? occurrence.item.account.id,
  }
}

/**
 * Of the days to come the next one can be paid ahead, with everything else of that day (the turn of a gam'eya comes on the day of a
 * payment); any other can only be left out.
 */
export function mayConfirmAhead(coming: ScheduledOccurrence[], occurrence: ScheduledOccurrence): boolean {
  const next = coming.find((one) => !isWaitingForYou(one))
  return isWaitingForYou(occurrence) || occurrence.due_on === next?.due_on
}

/** Another first day or another rhythm: the days are planned anew. Otherwise only the end can be another. */
export const isSameRhythm = (item: ScheduledItem, schedule: Rhythm & { day: string }): boolean =>
  schedule.frequency === item.schedule.frequency && schedule.interval === item.schedule.interval && (!schedule.day || schedule.day === item.schedule.continues_on)

/** What a payment takes off a loan or off instalments: it stays when another amount is paid, and the rest is interest or the fee of the bank. */
export const fixedPartOf = (occurrence: ScheduledOccurrence): Money | null => (occurrence.item.kind === 'gameya' ? null : occurrence.principal)

/** How many days of a plan come before `day`, which is one of them. */
export function numberOf({ frequency, interval, starts_on }: Pick<ScheduleInput, 'frequency' | 'interval' | 'starts_on'>, day: string): number {
  const [from, to] = [new Date(`${starts_on}T00:00:00Z`), new Date(`${day}T00:00:00Z`)]
  const days = Math.round((to.getTime() - from.getTime()) / 86_400_000)
  const months = (to.getUTCFullYear() - from.getUTCFullYear()) * 12 + to.getUTCMonth() - from.getUTCMonth()
  const steps = { custom: days, weekly: days / 7, monthly: months, quarterly: months / 3, yearly: months / 12 }[frequency]
  return Math.floor(steps / interval)
}

/**
 * What is still to come of an item that keeps its days. The API counts from the very first day, and names every day from
 * today on, also those that were recorded ahead. Null when it cannot be told.
 */
export function restOf(preview: SchedulePreview, plan: ScheduledItem['schedule']): SchedulePreview | null {
  const { continues_on: next, last_on: before } = plan
  const isLeft = (day: string): boolean => (next ? day >= next : !before || day > before)
  const left = preview.days.filter(isLeft)
  if (!left.length && preview.days.length && (!preview.last_on || isLeft(preview.last_on))) {
    // There are more than the answer names.
    if (!next) return null
    left.push(next)
  }
  const [first] = left
  if (!first) return { days: [], count: null, last_on: null, plan: preview.plan }
  return { days: left, count: preview.count === null ? null : preview.count - numberOf(plan, first), last_on: preview.last_on, plan: preview.plan }
}
