import type { TimeEntry, TimeEntryInput, TimeTotals } from '#layers/time_tracking/app/types/time'
import { fail, noContent, ok, type FakeHandler, type FakeResponse } from '../../../../tests/support/fake-api'
import { everyKey as beforeKeys, ProjectsApi } from '../../../projects/tests/support/projects-api'
import { egp, today } from '../../../projects/tests/fixtures/projects'
import * as data from '../fixtures/time'

export const everyKey = [...beforeKeys, ...data.timeKeys]

const rate = 40_000

/** The routes of /packages/contracts/openapi/time_tracking.yaml over a list in memory. */
export class TimeApi extends ProjectsApi {
  entries: TimeEntry[] = data.entries
  private readonly maySeeProjects: boolean

  constructor(keys: string[] = everyKey) {
    super(keys)
    this.maySeeProjects = keys.includes('projects.view')
    if (keys.includes('time_tracking.view')) this.extend({ nav: [{ key: 'time', route: '/app/time', icon: 'clock' }], widgets: [{ key: 'time_week', size: 'sm' }], quick_actions: keys.includes('time_tracking.create') ? ['time.create'] : [] })
    this.widgetData.time_week = () => {
      const week = this.entries.filter((entry) => entry.worked_on >= '2026-12-19')
      return { from: '2026-12-19', to: today, minutes: this.minutesIn(week), not_invoiced_minutes: this.minutesIn(this.openOf(this.entries)) }
    }

    this.on('GET', '/time-entries', (request) => {
      const get = (name: string) => request.query.get(`filter[${name}]`)
      const [from, to] = [request.query.get('filter[worked_on][from]'), request.query.get('filter[worked_on][to]')]
      const found = this.entries.filter((entry) =>
        (!get('project_id') || entry.project.id === get('project_id')) &&
        (!from || entry.worked_on >= from) && (!to || entry.worked_on <= to) &&
        (!get('billable') || String(entry.billable) === get('billable')) &&
        (!get('invoiced') || String(entry.is_invoiced) === get('invoiced')))
      return this.page([...found].sort((a, b) => b.worked_on.localeCompare(a.worked_on)), request, { totals: this.timeTotals(found) })
    })
    this.on('POST', '/time-entries', ({ body }) => {
      const input = body as unknown as TimeEntryInput
      if (input.worked_on > today) return fail(422, 'validation_failed', { worked_on: ['Choose today or a day before.'] })
      const made = this.entryOf(data.entry(this.makeOwnId(), input.worked_on, input.minutes, input.note), input)
      this.entries = [made, ...this.entries]
      return { status: 201, body: { data: made } }
    })
    const one = (answer: (found: TimeEntry, body: Record<string, unknown>) => FakeResponse): FakeHandler => ({ body }, [id]) => {
      const found = this.entries.find((entry) => entry.id === id)
      return found ? answer(found, body ?? {}) : fail(404, 'not_found')
    }
    this.on('GET', '/time-entries/*', one((found) => ok({ data: found })))
    this.on('PATCH', '/time-entries/*', one((found, body) => {
      if (found.is_invoiced) return fail(409, 'time_entry_invoiced')
      const now = this.entryOf(found, body)
      this.entries = this.entries.map((entry) => (entry === found ? now : entry))
      return ok({ data: now })
    }))
    this.on('DELETE', '/time-entries/*', one((found) => {
      if (found.is_invoiced) return fail(409, 'time_entry_invoiced')
      this.entries = this.entries.filter((entry) => entry !== found)
      return noContent()
    }))
  }

  private readonly minutesIn = (entries: TimeEntry[]) => entries.reduce((sum, entry) => sum + entry.minutes, 0)
  private readonly openOf = (entries: TimeEntry[]) => entries.filter((entry) => entry.billable && !entry.is_invoiced)
  private timeTotals(entries: TimeEntry[]): TimeTotals {
    const open = this.minutesIn(this.openOf(entries))
    return { minutes: this.minutesIn(entries), billable_minutes: this.minutesIn(entries.filter((entry) => entry.billable)), not_invoiced_minutes: open, not_invoiced_worth: this.maySeeProjects ? egp((open * rate) / 60) : null, is_converted: false, unconverted_currencies: [] }
  }

  private entryOf(before: TimeEntry, { project_id: projectId, ...fields }: Partial<TimeEntryInput>): TimeEntry {
    const project = this.projects.find((item) => item.id === projectId)
    return { ...before, ...fields, ...(project ? { project: { id: project.id, name: project.name } } : {}) }
  }
}

/** A member who may only look. */
export function timeViewer(...more: string[]): TimeApi {
  const api = new TimeApi(['time_tracking.view', 'projects.view', ...more])
  api.entries = data.entries.map((entry) => ({ ...entry, can: { update: false, delete: false } }))
  return api
}
