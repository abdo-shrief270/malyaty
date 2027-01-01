import type { ConfirmInput, PlanKind, PlannedPayment, ScheduledItem, ScheduledItemInput, ScheduledOccurrence, ScheduleInput, SchedulePlan, SchedulePlanPreview, SettleInput } from '#layers/scheduled/app/types/scheduled'
import * as shell from '../../../../tests/fixtures/data'
import { fail, noContent, ok, type FakeRequest, type FakeResponse } from '../../../../tests/support/fake-api'
import { everyKey, TransactionsApi } from '../../../transactions/tests/support/transactions-api'
import { isPlanKind } from '../../app/utils/schedule-plan'
import * as data from '../fixtures/scheduled'

/** The routes of /packages/contracts/openapi/scheduled.yaml over lists in memory: enough of the rules for the screens. */
export class ScheduledApi extends TransactionsApi {
  items: ScheduledItem[] = data.items
  occurrences: ScheduledOccurrence[] = data.occurrences
  private readonly answers = new Map<string, FakeResponse>()
  private added = 700

  /** With a loan, instalments and a gam'eya beside what simply repeats. */
  static withPlans(keys?: string[]): ScheduledApi {
    const api = new ScheduledApi(keys)
    api.items = [...data.items, ...data.plans]
    api.occurrences = [...data.occurrences, ...data.planOccurrences]
    return api
  }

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

    this.on('GET', '/scheduled-items', (request) => {
      const get = (name: string, own: string) => (request.query.get(`filter[${name}]`) ?? own) === own
      return page(this.items.filter((item) => get('direction', item.direction) && get('kind', item.kind) && get('status', item.status) && get('account_id', item.account.id)), request)
    })
    this.on('POST', '/scheduled-items', ({ body, headers }) => {
      const key = headers['idempotency-key'] ?? ''
      const input = body as unknown as ScheduledItemInput
      const answer = this.answers.get(key) ?? { status: 201, body: { data: this.itemOf(data.item(`01jnew${String(++this.added).padStart(20, '0')}`, input.title), input) } }
      if (!this.answers.has(key)) this.items = [...this.items, (answer.body as { data: ScheduledItem }).data]
      this.answers.set(key, answer)
      return answer
    })
    this.on('POST', '/scheduled-items/preview', ({ body }) => {
      const bought = this.transactions.find((one) => one.id === body?.purchase_id)
      if (body?.purchase_id && (body.amount || !bought)) return fail(422, 'validation_failed', { purchase_id: ['API message for purchase_id'] })
      return ok({ data: { days: [String(body?.starts_on), '2027-02-01'], count: body?.total_occurrences ?? null, last_on: body?.total_occurrences ? '2027-06-01' : null, plan: body?.kind ? planOf(body as unknown as ScheduledItemInput & ScheduleInput, bought?.amount.amount) : null } })
    })
    const one = (answer: (found: ScheduledItem, body: Partial<ScheduledItemInput>) => FakeResponse) => ({ body }: FakeRequest, [id]: string[]) => {
      const found = this.items.find((item) => item.id === id)
      return found ? answer(found, (body ?? {}) as Partial<ScheduledItemInput>) : fail(404, 'not_found')
    }
    this.on('GET', '/scheduled-items/*', one((found) => ok({ data: found })))
    this.on('PATCH', '/scheduled-items/*', one((found, body) => (found.plan?.is_fixed && ['amount', 'direction', 'loan', 'paid_before', 'turn', 'fee', 'schedule'].some((name) => name in body) ? fail(409, 'terms_are_fixed') : ok({ data: this.put(this.itemOf(found, body)) }))))
    this.on('DELETE', '/scheduled-items/*', one((found) => {
      this.items = this.items.filter((item) => item !== found)
      this.occurrences = this.occurrences.filter((day) => day.item.id !== found.id)
      return noContent()
    }))
    this.on('POST', '/scheduled-items/*/pause', one((found) => (found.status === 'active' ? ok({ data: this.put({ ...found, status: 'paused', can: { ...found.can, pause: false, resume: true } }) }) : fail(409, 'scheduled_item_not_active'))))
    this.on('POST', '/scheduled-items/*/resume', one((found) => (found.status === 'paused' ? ok({ data: this.put({ ...found, status: 'active', can: { ...found.can, pause: true, resume: false } }) }) : fail(409, 'scheduled_item_not_paused'))))

    this.on('POST', '/scheduled-items/*/early-settle', one((found, body) => {
      if (!found.can.settle_early) return fail(409, 'nothing_to_settle')
      const { occurred_on: day } = body as SettleInput
      let isFirst = true
      this.occurrences = this.occurrences.map((item) => {
        if (item.item.id !== found.id || !item.can.skip) return item
        const transaction = { id: data.ids.moved, status: 'posted', account_id: found.account.id, amount: (body as SettleInput).amount ?? found.plan!.to_settle!, occurred_on: day ?? data.today } as const
        const now: ScheduledOccurrence = { ...item, can: { confirm: false, skip: false, reopen: false }, ...(isFirst ? { status: 'posted', transaction } : { status: 'skipped', settled_early: true }) }
        isFirst = false
        return now
      })
      return ok({ data: this.put({ ...found, status: 'completed', next_on: null, plan: { ...found.plan!, paid: found.plan!.count, left: data.egp(0), to_settle: data.egp(0), is_fixed: true }, can: { ...found.can, pause: false, settle_early: false } }) })
    }))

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

  private itemOf(before: ScheduledItem, { account_id: accountId, category_id: _category, contact_id: _contact, purchase_id: purchase, schedule, direction, loan, paid_before, turn, fee, ...fields }: Partial<ScheduledItemInput>): ScheduledItem {
    const account = this.accounts.find((one) => one.id === (accountId ?? before.account.id))!
    const kind = fields.kind ?? before.kind
    const days = schedule ? { ...before.schedule, ...schedule, last_on: schedule.total_occurrences ? '2027-06-01' : null } : before.schedule
    const common = { ...before, ...fields, amount_is_estimate: kind === 'variable_bill', account: { id: account.id, name: account.name, type: account.type }, visibility: account.visibility, schedule: days }
    if (!isPlanKind(kind)) return { ...common, direction: kind === 'salary' || kind === 'recurring_income' ? 'inflow' : 'outflow' }

    const own = before.plan
    const terms = { loan: loan ?? own?.loan ?? undefined, paid_before: paid_before ?? own?.paid_before ?? 0, turn: turn ?? own?.gameya?.turn, fee: fee === undefined ? own?.fee : fee }
    const way = kind === 'loan' ? (direction ?? before.direction) : 'outflow'
    const count = terms.paid_before + (days.total_occurrences ?? 1)
    const bought = this.transactions.find((one) => one.id === purchase)
    if (bought) this.transactions = this.transactions.map((one) => (one === bought ? { ...one, status: 'void' } : one))
    const each = bought ? data.egp(Math.floor(bought.amount.amount / count)) : (fields.amount ?? before.amount)
    const made = planOf({ ...days, ...terms, kind, direction: way, amount: each } as ScheduledItemInput & ScheduleInput)
    const total = terms.loan?.principal ?? bought?.amount ?? data.egp(each.amount * count)
    const left = data.egp(total.amount - Math.floor(total.amount / count) * terms.paid_before)
    const plan: SchedulePlan = {
      count,
      paid: terms.paid_before,
      paid_before: terms.paid_before,
      total,
      left,
      to_settle: kind === 'gameya' ? null : data.egp(left.amount + (terms.fee?.amount ?? 0)),
      is_fixed: false,
      loan: terms.loan ?? null,
      fee: terms.fee ?? null,
      gameya: terms.turn ? { turn: terms.turn, turn_on: made.payments.find((one) => one.direction === 'inflow')?.due_on ?? null, payout: data.egp(each.amount * count) } : null,
    }
    return { ...common, direction: way, amount: made.amount, plan, next_on: days.starts_on, can: { ...before.can, settle_early: kind !== 'gameya' } }
  }
}

/** The payments of these terms, by months, with interest as for the method `flat`. */
function planOf({ kind, amount, direction = 'outflow', loan, paid_before: before = 0, turn, fee, starts_on: start, total_occurrences: left }: Omit<ScheduledItemInput, 'kind'> & { kind: PlanKind } & ScheduleInput, price?: number): SchedulePlanPreview {
  const count = before + (left ?? 1)
  const whole = loan?.principal.amount ?? price
  const principal = whole ? Math.floor(whole / count) : amount!.amount
  const interest = loan ? Math.floor((principal * Math.round(Number(loan.annual_rate) * 100) * count) / 120_000) : 0
  const dayOf = (at: number): string => {
    // A shorter month has it on its last day.
    const [year, month, day] = start.split('-').map(Number) as [number, number, number]
    const last = new Date(Date.UTC(year, month + at, 0)).getUTCDate()
    return new Date(Date.UTC(year, month - 1 + at, Math.min(day, last))).toISOString().slice(0, 10)
  }
  const payments: PlannedPayment[] = []
  for (let number = before + 1; number <= count; number += 1) {
    const extra = loan ? interest : number === before + 1 ? (fee?.amount ?? 0) : 0
    const rest = whole && number === count ? whole - principal * count : 0
    const dueOn = dayOf(number - before - 1)
    payments.push({ number, due_on: dueOn, direction, amount: data.egp(principal + rest + extra), principal: data.egp(principal + rest), interest: extra ? data.egp(extra) : null })
    if (kind === 'gameya' && number === turn) payments.push({ number, due_on: dueOn, direction: 'inflow', amount: data.egp(principal * count), principal: null, interest: null })
  }
  const sum = (of: (one: PlannedPayment) => number) => data.egp(payments.filter((one) => one.direction === direction).reduce((total, one) => total + of(one), 0))
  return { amount: data.egp(principal + (loan ? interest : 0)), total: sum((one) => one.amount.amount), total_interest: sum((one) => one.interest?.amount ?? 0), payout: kind === 'gameya' && turn! > before ? data.egp(principal * count) : null, payments: payments.slice(0, 60) }
}
