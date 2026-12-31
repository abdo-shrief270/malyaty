import type { Money } from '~/types/api'
import type { WorkInvoice } from '#layers/projects/app/types/projects'

// The shapes of /packages/contracts/openapi/time_tracking.yaml.

export interface TimeEntry {
  id: string
  project: { id: string; name: string }
  user: { id: string; name: string }
  worked_on: string
  minutes: number
  note: string | null
  billable: boolean
  is_invoiced: boolean
  invoice: WorkInvoice | null
  can: { update: boolean; delete: boolean }
  created_at: string
}

export interface TimeEntryInput {
  project_id: string
  worked_on: string
  minutes: number
  note: string | null
  billable: boolean
}

export interface TimeTotals {
  minutes: number
  billable_minutes: number
  not_invoiced_minutes: number
  /** Null without `projects.view`: it would tell the price of an hour. */
  not_invoiced_worth: Money | null
  is_converted: boolean
  unconverted_currencies: string[]
}

export interface TimePage {
  data: TimeEntry[]
  meta: { next_cursor: string | null; totals: TimeTotals }
}

/** The widget `time_week`. */
export interface TimeWeekData {
  from: string
  to: string
  minutes: number
  not_invoiced_minutes: number
}

/** What GET /time-entries takes. */
export interface TimeFilter {
  project_id?: string
  worked_on?: { from?: string; to?: string }
  billable?: 'true'
  invoiced?: 'false'
}
