import type { ConfirmInput, ScheduledItem, ScheduledItemInput, ScheduledOccurrence } from '#layers/scheduled/app/types/scheduled'
import * as shell from '../../../../tests/fixtures/data'
import { fail, noContent, ok, type FakeRequest, type FakeResponse } from '../../../../tests/support/fake-api'
import { everyKey, TransactionsApi } from '../../../transactions/tests/support/transactions-api'
import * as data from '../fixtures/scheduled'

/** The routes of /packages/contracts/openapi/scheduled.yaml over lists in memory: enough of the rules for the screens. */
export class ScheduledApi extends TransactionsApi {
  items: ScheduledItem[] = data.items
  occurrences: ScheduledOccurrence[] = data.occurrences
  private readonly answers = new Map<string, FakeResponse>()
  private added = 700

  constructor(keys: string[] = [...everyKey, ...data.scheduledKeys]) {
    super(keys)
    for (const workspace of [shell.ids.personal, shell.ids.shop]) {
      const before = this.capabilities[workspace]!
      if (!keys.includes('scheduled.view')) continue
      this.capabilities[workspace] = { ...before, nav: [...before.nav, { key: 'scheduled', route: '/app/scheduled', icon: 'calendar-clock' }], widgets: [...before.widgets, { key: 'upcoming', size: 'md' }] }
    }
    const page = <T>(all: T[], { query }: FakeRequest) => {
      const at = Number(query.get('cursor') ?? 0)
      const limit = Number(query.get('limit') ?? 25)
      return ok({ data: all.slice(at, at + limit), meta: { next_cursor: at + limit < all.length ? String(at + limit) : null } })
    }

    this.on('GET', '/scheduled-items', (request) => page(this.items.filter((item) => item.direction === (request.query.get('filter[direction]') ?? item.direction)), request))
    this.on('POST', '/scheduled-items', ({ body, headers }) => {
      const key = headers['idempotency-key'] ?? ''
      const input = body as unknown as ScheduledItemInput
      const answer = this.answers.get(key) ?? { status: 201, body: { data: this.itemOf(data.item(`01jnew${String(++this.added).padStart(20, '0')}`, input.title), input) } }
      if (!this.answers.has(key)) this.items = [...this.items, (answer.body as { data: ScheduledItem }).data]
      this.answers.set(key, answer)
      return answer
    })
    this.on('POST', '/scheduled-items/preview', ({ body }) => ok({ data: { days: [String(body?.starts_on), '2027-02-01'], count: body?.total_occurrences ?? null, last_on: body?.total_occurrences ? '2027-06-01' : null } }))
    const one = (answer: (found: ScheduledItem, body: Partial<ScheduledItemInput>) => FakeResponse) => ({ body }: FakeRequest, [id]: string[]) => {
      const found = this.items.find((item) => item.id === id)
      return found ? answer(found, (body ?? {}) as Partial<ScheduledItemInput>) : fail(404, 'not_found')
    }
    this.on('GET', '/scheduled-items/*', one((found) => ok({ data: found })))
    this.on('PATCH', '/scheduled-items/*', one((found, body) => ok({ data: this.put(this.itemOf(found, body)) })))
    this.on('DELETE', '/scheduled-items/*', one((found) => {
      this.items = this.items.filter((item) => item !== found)
      this.occurrences = this.occurrences.filter((day) => day.item.id !== found.id)
      return noContent()
    }))
    this.on('POST', '/scheduled-items/*/pause', one((found) => (found.status === 'active' ? ok({ data: this.put({ ...found, status: 'paused', can: { ...found.can, pause: false, resume: true } }) }) : fail(409, 'scheduled_item_not_active'))))
    this.on('POST', '/scheduled-items/*/resume', one((found) => (found.status === 'paused' ? ok({ data: this.put({ ...found, status: 'active', can: { ...found.can, pause: true, resume: false } }) }) : fail(409, 'scheduled_item_not_paused'))))

    this.on('GET', '/scheduled-occurrences', (request) => {
      const get = (name: string) => request.query.get(`filter[${name}]`)
      const states = (get('status') ?? '').split(',').filter(Boolean).flatMap((status) => (status === 'open' ? ['upcoming', 'due', 'overdue'] : [status]))
      const to = get('due_on][to') ?? request.query.get('filter[due_on][to]')
      const found = this.occurrences.filter((day) => (!get('scheduled_item_id') || day.item.id === get('scheduled_item_id')) && (!states.length || states.includes(day.status)) && (!to || day.due_on <= to))
      return page([...found].sort((a, b) => a.due_on.localeCompare(b.due_on) * (request.query.get('sort') === '-due_on' ? -1 : 1)), request)
    })
    const day = (answer: (found: ScheduledOccurrence, body: ConfirmInput) => FakeResponse) => ({ body }: FakeRequest, [id]: string[]) => {
      const found = this.occurrences.find((item) => item.id === id)
      return found ? answer(found, body ?? {}) : fail(404, 'not_found')
    }
    this.on('POST', '/scheduled-occurrences/*/confirm', day((found, body) => {
      if (!found.can.confirm) return fail(409, 'occurrence_not_open')
      const status = this.needsApproval ? 'pending' : 'posted'
      const transaction = { id: data.ids.moved, status, account_id: body.account_id ?? found.item.account.id, amount: body.amount ?? found.amount, occurred_on: body.occurred_on ?? found.due_on } as const
      return ok({ data: this.decide(found, { ...(status === 'posted' ? { status } : {}), transaction, can: { confirm: false, skip: false, reopen: false } }) })
    }))
    this.on('POST', '/scheduled-occurrences/*/skip', day((found) => (found.can.skip ? ok({ data: this.decide(found, { status: 'skipped', can: { confirm: false, skip: false, reopen: true } }) }) : fail(409, 'occurrence_not_open'))))
    this.on('POST', '/scheduled-occurrences/*/reopen', day((found) => (found.can.reopen ? ok({ data: this.decide(found, { status: found.due_on < data.today ? 'overdue' : 'upcoming', can: { confirm: true, skip: true, reopen: false } }) }) : fail(409, 'occurrence_not_skipped'))))

    this.on('GET', '/dashboard', ({ query }) => {
      const open = this.occurrences.filter((item) => ['overdue', 'due', 'upcoming'].includes(item.status) && item.due_on <= '2027-01-21')
      return ok({ widgets: query.get('keys')!.split(',').map((key) => ({ key, data: key === 'upcoming' ? { occurrences: open.slice(0, 3), count: open.length } : null })) })
    })
  }

  private decide(found: ScheduledOccurrence, changes: Partial<ScheduledOccurrence>): ScheduledOccurrence {
    const now = { ...found, ...changes }
    this.occurrences = this.occurrences.map((item) => (item.id === found.id ? now : item))
    return now
  }

  private put(now: ScheduledItem): ScheduledItem {
    this.items = this.items.map((item) => (item.id === now.id ? now : item))
    return now
  }

  private itemOf(before: ScheduledItem, { account_id: accountId, category_id: _category, contact_id: _contact, schedule, ...fields }: Partial<ScheduledItemInput>): ScheduledItem {
    const account = this.accounts.find((one) => one.id === (accountId ?? before.account.id))!
    const kind = fields.kind ?? before.kind
    return {
      ...before,
      ...fields,
      direction: kind === 'salary' || kind === 'recurring_income' ? 'inflow' : 'outflow',
      amount_is_estimate: kind === 'variable_bill',
      account: { id: account.id, name: account.name, type: account.type },
      visibility: account.visibility,
      schedule: schedule ? { ...before.schedule, ...schedule } : before.schedule,
    }
  }
}
