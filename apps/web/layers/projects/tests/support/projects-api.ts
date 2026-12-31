import type { Milestone, MilestoneInput, Profitability, ProjectInput, ProjectWithMilestones } from '#layers/projects/app/types/projects'
import type { Capabilities } from '~/types/api'
import * as shell from '../../../../tests/fixtures/data'
import { fail, noContent, ok, type FakeHandler, type FakeRequest, type FakeResponse } from '../../../../tests/support/fake-api'
import { everyKey as beforeKeys, TransactionsApi } from '../../../transactions/tests/support/transactions-api'
import { nameKey } from '../../../categories/app/utils/names'
import { transaction } from '../../../transactions/tests/fixtures/transactions'
import * as data from '../fixtures/projects'

export const everyKey = [...beforeKeys, ...data.projectKeys]

/** The routes of /packages/contracts/openapi/projects.yaml over a list in memory: enough of the rules for the screens. */
export class ProjectsApi extends TransactionsApi {
  projects: ProjectWithMilestones[] = data.projects
  profitability: Profitability = data.profitability()
  /** What a new project by the hour switches on. */
  switchesOn: string[] = []
  protected readonly widgetData: Record<string, () => unknown> = {
    projects_active: () => ({ data: this.projects.filter((project) => project.status === 'active').slice(0, 5).map(data.summaryOf), meta: { next_cursor: null } }),
  }
  private added = 500

  constructor(keys: string[] = everyKey) {
    super(keys)
    if (keys.includes('projects.view')) this.extend({ nav: [{ key: 'projects', route: '/app/projects', icon: 'briefcase' }], widgets: [{ key: 'projects_active', size: 'md' }], fields: { 'transaction.project': true } })
    this.transactions = [
      transaction(data.ids.hosting, data.egp(180_000), { occurred_on: '2026-12-12', description: 'Hosting for a year' }),
      transaction(data.ids.fonts, data.egp(60_000), { occurred_on: '2026-12-04', description: 'Fonts' }),
    ].map((item) => ({ ...item, lines: item.lines.map((line) => ({ ...line, project_id: data.ids.website })) }))
      .concat(this.transactions)

    this.on('GET', '/projects', (request) => {
      const get = (name: string) => request.query.get(`filter[${name}]`)
      const [status, search] = [get('status')?.split(','), nameKey(get('search') ?? '')]
      return this.page(
        this.projects.filter((project) => (!status || status.includes(project.status)) && (!get('contact_id') || project.contact.id === get('contact_id')) && (!search || [project.name, project.contact.name].some((name) => nameKey(name).includes(search)))).map(data.summaryOf),
        request,
      )
    })
    this.on('POST', '/projects', ({ body }) => {
      const input = body as unknown as ProjectInput
      const made = this.projectOf(data.project(this.makeOwnId(), input.name), input)
      this.projects = [made, ...this.projects]
      return { status: 201, body: { data: made, meta: { modules_enabled: input.billing_type === 'hourly' ? this.switchesOn : [] } } }
    })
    const one = (answer: (found: ProjectWithMilestones, body: Record<string, unknown>, params: string[]) => FakeResponse): FakeHandler => ({ body }, params) => {
      const found = this.projects.find((project) => project.id === params[0])
      return found ? answer(found, body ?? {}, params) : fail(404, 'not_found')
    }
    this.on('GET', '/projects/*', one((found) => ok({ data: found })))
    this.on('PATCH', '/projects/*', one((found, body) => {
      if (found.is_billed && ('contact_id' in body || 'currency' in body)) return fail(409, 'project_is_billed')
      return ok({ data: this.putProject(this.projectOf(found, body)), meta: { modules_enabled: [] } })
    }))
    this.on('DELETE', '/projects/*', one((found) => {
      if (found.is_billed || found.minutes?.worked) return fail(409, 'project_in_use')
      this.projects = this.projects.filter((project) => project !== found)
      return noContent()
    }))
    this.on('GET', '/projects/*/profitability', one(() => ok({ data: this.profitability })))

    this.on('POST', '/projects/*/milestones', one((found, body) => {
      const input = body as unknown as MilestoneInput
      const made = data.milestone(this.makeOwnId(), input.title, input.amount.amount, input)
      this.putStages(found, [...found.milestones, made])
      return { status: 201, body: { data: made } }
    }))
    const stage = (answer: (found: Milestone, project: ProjectWithMilestones, body: Record<string, unknown>) => FakeResponse): FakeHandler =>
      one((project, body, [, id]) => {
        const found = project.milestones.find((item) => item.id === id)
        return found ? answer(found, project, body) : fail(404, 'not_found')
      })
    const change = (found: Milestone, project: ProjectWithMilestones, changes: Partial<Milestone>) => {
      const now = { ...found, ...changes }
      this.putStages(project, project.milestones.map((item) => (item.id === found.id ? now : item)))
      return ok({ data: now })
    }
    this.on('PATCH', '/projects/*/milestones/*', stage((found, project, body) => {
      if (!found.can.update) return fail(409, 'milestone_is_fixed')
      return found.invoice && 'amount' in body ? fail(409, 'milestone_on_invoice') : change(found, project, body)
    }))
    this.on('DELETE', '/projects/*/milestones/*', stage((found, project) => {
      if (!found.can.delete) return fail(409, 'milestone_is_fixed')
      this.putStages(project, project.milestones.filter((item) => item.id !== found.id))
      return noContent()
    }))
    this.on('POST', '/projects/*/milestones/*/due', stage((found, project) =>
      found.status === 'planned' ? change(found, project, { status: 'due', due_id: data.ids.due, can: { update: true, delete: false, mark_due: false, undo: true } }) : fail(409, 'milestone_not_planned')))
    this.on('POST', '/projects/*/milestones/*/undo', stage((found, project) => {
      if (found.paid.amount) return fail(409, 'due_has_payments')
      return found.status === 'due' ? change(found, project, { status: 'planned', due_id: null, can: { update: true, delete: true, mark_due: true, undo: false } }) : fail(409, 'milestone_not_due')
    }))

    this.on('GET', '/dashboard', ({ query }) => ok({ widgets: query.get('keys')!.split(',').map((key) => ({ key, data: this.widgetData[key]?.() ?? null })) }))
    this.on('PATCH', '/modules/*', (_request, [key]) => ok({ data: { key, enabled: false }, meta: { also_enabled: [] } }))
  }

  /** What the capabilities of both workspaces have beside what they had. */
  protected extend(more: Partial<Pick<Capabilities, 'nav' | 'widgets' | 'quick_actions' | 'fields'>>): void {
    for (const workspace of [shell.ids.personal, shell.ids.shop]) {
      const before = this.capabilities[workspace]!
      this.capabilities[workspace] = {
        ...before,
        nav: [...before.nav, ...(more.nav ?? [])],
        widgets: [...before.widgets, ...(more.widgets ?? [])],
        quick_actions: [...before.quick_actions, ...(more.quick_actions ?? [])],
        fields: { ...before.fields, ...more.fields },
      }
    }
  }

  protected page<T>(all: T[], { query }: FakeRequest, meta: Record<string, unknown> = {}): FakeResponse {
    const at = Number(query.get('cursor') ?? 0)
    const limit = Number(query.get('limit') ?? 25)
    return ok({ data: all.slice(at, at + limit), meta: { next_cursor: at + limit < all.length ? String(at + limit) : null, ...meta } })
  }

  protected makeOwnId(): string {
    this.added += 1
    return `01jnew${String(this.added).padStart(20, '0')}`
  }

  protected putProject(now: ProjectWithMilestones): ProjectWithMilestones {
    this.projects = this.projects.map((project) => (project.id === now.id ? now : project))
    return now
  }

  private putStages(project: ProjectWithMilestones, milestones: Milestone[]): void {
    const planned = milestones.filter((item) => item.status === 'planned').reduce((sum, item) => sum + item.amount.amount, 0)
    this.putProject({ ...project, milestones, milestone_counts: { total: milestones.length, paid: milestones.filter((item) => item.status === 'paid').length }, amounts: { ...project.amounts, planned: { ...project.amounts.planned, amount: planned } } })
  }

  private projectOf(before: ProjectWithMilestones, { contact_id: contactId, ...fields }: Partial<ProjectInput>): ProjectWithMilestones {
    const contact = this.contactsApi.contacts.find((item) => item.id === contactId)
    return { ...before, ...fields, ...(contact ? { contact: { id: contact.id, name: contact.name } } : {}) }
  }
}

/** A member who may only look: the API answers `can` with nothing. */
export function projectViewer(...more: string[]): ProjectsApi {
  const api = new ProjectsApi(['projects.view', 'transactions.view', 'accounts.view', 'contacts.view', ...more])
  api.projects = data.projects.map((project) => ({ ...project, can: { update: false, delete: false }, milestones: project.milestones.map((item) => ({ ...item, can: data.nothing })) }))
  return api
}
