import type { ConfirmInput, OccurrenceStatus, ScheduledDirection, ScheduledFrequency, ScheduledItem, ScheduledKind, ScheduledOccurrence, ScheduleInput } from '../types/scheduled'

/** Every kind and the way its money goes, in the order of the form. */
export const scheduledKinds = { recurring_expense: 'outflow', subscription: 'outflow', variable_bill: 'outflow', salary: 'inflow', recurring_income: 'inflow' } as const satisfies Record<ScheduledKind, ScheduledDirection>
export const kindsOf = (direction: ScheduledDirection | null): ScheduledKind[] => (Object.keys(scheduledKinds) as ScheduledKind[]).filter((kind) => !direction || scheduledKinds[kind] === direction)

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

/** Still to be decided: nothing of it counts in a balance. */
export const isOpen = (status: OccurrenceStatus): boolean => ['upcoming', 'due', 'overdue'].includes(status)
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

/** Another first day or another rhythm: the days are planned anew. Otherwise only the end can be another. */
export const isSameRhythm = (item: ScheduledItem, schedule: Rhythm & { day: string }): boolean =>
  schedule.frequency === item.schedule.frequency && schedule.interval === item.schedule.interval && (!schedule.day || schedule.day === item.schedule.continues_on)
