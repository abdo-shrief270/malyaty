import type { Money } from '~/types/api'
import type { ForecastMovement } from '#layers/forecast/app/types/forecast'

// The shapes of /packages/contracts/openapi/calendar.yaml.

/** What is planned, or what was recorded in the same shape: then it has no `group` and no `worth`. */
export type CalendarEntry = Omit<ForecastMovement, 'group'> & { group: ForecastMovement['group'] | null; is_done: boolean }

export interface CalendarDay {
  on: string
  /** At most five. */
  entries: CalendarEntry[]
  /** How many more there are. */
  more: number
}

export interface CalendarAnswer {
  from: string
  to: string
  today: string
  still_in: Money
  still_out: Money
  /** Only the days with something. */
  days: CalendarDay[]
  missing_currencies: string[]
}

export type CalendarInclude = 'in' | 'out' | 'dues'
export interface CalendarFeed {
  id: string
  name: string
  include: CalendarInclude[]
  shows_amounts: boolean
  can: { update: boolean; delete: boolean }
  created_at: string
}
