import type { TimeEntry } from '#layers/time_tracking/app/types/time'
import * as shell from '../../../../tests/fixtures/data'
import { ids as projectIds, invoiceOf } from '../../../projects/tests/fixtures/projects'

// Sample answers of /packages/contracts/openapi/time_tracking.yaml, checked against it by tests/contract.test.ts.
// Today is Tuesday, 22 December 2026: the week began on Saturday the 19th.

const id = (n: number): string => `01jtim${String(n).padStart(20, '0')}`
export const ids = { layout: id(1), call: id(2), survey: id(3), menu: id(4), before: id(5) }
export const timeKeys = ['time_tracking.view', 'time_tracking.create', 'time_tracking.update', 'time_tracking.delete', 'time_tracking.manage']

export const website = { id: projectIds.website, name: 'Website redesign' }
export const menuApp = { id: projectIds.menu, name: 'Menu app' }

export const entry = (own: string, day: string, minutes: number, note: string | null, changes: Partial<TimeEntry> = {}): TimeEntry => ({
  id: own,
  project: website,
  user: { id: shell.ids.user, name: 'Omar Adel' },
  worked_on: day,
  minutes,
  note,
  billable: true,
  is_invoiced: false,
  invoice: null,
  can: { update: true, delete: true },
  created_at: `${day}T09:00:00Z`,
  ...changes,
})

export const entries: TimeEntry[] = [
  entry(ids.layout, '2026-12-22', 210, 'Home page layout'),
  entry(ids.call, '2026-12-22', 45, 'Call with the client', { billable: false }),
  entry(ids.menu, '2026-12-20', 180, 'Order screen', { project: menuApp, user: { id: '01jusr00000000000000000002', name: 'Nadia' } }),
  entry(ids.survey, '2026-12-19', 60, null, { is_invoiced: true, invoice: invoiceOf(), can: { update: false, delete: false } }),
  entry(ids.before, '2026-12-14', 90, 'Sketches'),
]
