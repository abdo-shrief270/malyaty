import type { AssetLog, AssetLogFields, AssetReminder, AssetReminderInput, CostCenter, CostCenterInput, CostCenterSummary, NewAssetLog } from '#layers/cost_centers/app/types/cost-centers'
import type { Transaction } from '#layers/transactions/app/types/transactions'
import * as shell from '../../../../tests/fixtures/data'
import { fail, noContent, ok, type FakeHandler, type FakeRequest, type FakeResponse } from '../../../../tests/support/fake-api'
import { BudgetsApi, everyKey as otherKeys } from '../../../budgets/tests/support/budgets-api'
import { transaction } from '../../../transactions/tests/fixtures/transactions'
import * as data from '../fixtures/cost-centers'

export const everyKey = [...otherKeys, ...data.costCenterKeys]

/** The routes of /packages/contracts/openapi/cost_centers.yaml over lists in memory: enough of the rules for the screens. */
export class CostCentersApi extends BudgetsApi {
  costCenters: CostCenter[] = [data.car]
  logs: Record<string, AssetLog[]> = { [data.ids.car]: data.logs }
  reminders: Record<string, AssetReminder[]> = { [data.ids.car]: [...data.reminders, data.doneReminder] }
  costs: Record<string, typeof data.costs> = { [data.ids.car]: data.costs }

  constructor(keys: string[] = everyKey) {
    super(keys)
    if (keys.includes('cost_centers.view'))
      this.extend({
        nav: [{ key: 'cost_centers', route: '/app/assets', icon: 'car' }],
        widgets: [{ key: 'asset_reminders', size: 'md' }],
        quick_actions: keys.includes('cost_centers.create') ? ['asset_log.create'] : [],
        fields: { 'transaction.cost_center': true },
      })
    const expense = (id: string, amount: number, day: string, description: string): Transaction => {
      const made = transaction(id, data.egp(amount), { occurred_on: day, description })
      return { ...made, lines: made.lines.map((line) => ({ ...line, cost_center_id: data.ids.car })) }
    }
    this.transactions = [expense(data.ids.fuelMoney, 63_000, '2026-12-20', 'Fuel'), expense(data.ids.repairs, 980_000, '2026-12-14', 'New brakes'), expense(data.ids.fuelBefore, 60_000, '2026-12-07', 'Fuel'), ...this.transactions]
    this.widgetData.asset_reminders = () => {
      const all = this.costCenters.filter((one) => !one.is_archived).flatMap(({ id }) => this.remindersOf(id)).filter((reminder) => !['done', 'snoozed'].includes(reminder.state))
      return { reminders: all.slice(0, 5), count: all.length }
    }

    this.on('GET', '/cost-centers', (request) => {
      const wanted = request.query.get('filter[is_archived]')
      return this.page(this.costCenters.filter((one) => !wanted || String(one.is_archived) === wanted), request)
    })
    this.on('POST', '/cost-centers', ({ body }) => {
      const { type, name, plate, model } = body as unknown as CostCenterInput
      const made = data.costCenter(this.makeOwnId(), name, { type, plate, model })
      this.costCenters = [made, ...this.costCenters]
      return { status: 201, body: { data: made } }
    })
    type Body = Record<string, unknown>
    const one = (answer: (found: CostCenter, body: Body, params: string[], request: FakeRequest) => FakeResponse): FakeHandler => (request, params) => {
      const found = this.costCenters.find(({ id }) => id === params[0])
      return found ? answer(found, request.body ?? {}, params, request) : fail(404, 'not_found')
    }
    this.on('GET', '/cost-centers/*', one((found) => ok({ data: found })))
    this.on('PATCH', '/cost-centers/*', one((found, body) => ok({ data: this.putCostCenter({ ...found, ...body }) })))
    this.on('DELETE', '/cost-centers/*', one((found) => {
      if (this.logsOf(found.id).length || this.remindersOf(found.id).length) return fail(409, 'cost_center_in_use')
      this.costCenters = this.costCenters.filter((item) => item !== found)
      return noContent()
    }))
    this.on('GET', '/cost-centers/*/summary', one((found) => ok({ data: this.summaryOf(found) })))

    // --- fuel and odometer ----------------------------------------------------------------------------------------------------
    this.on('GET', '/cost-centers/*/logs', one((found, _body, _params, request) => this.page(this.logsOf(found.id), request)))
    this.on('POST', '/cost-centers/*/logs', (request, params) => this.sentOnce(request, () =>
      one((found, body) => {
        if (found.is_archived) return fail(409, 'cost_center_is_archived')
        const { amount, account_id: account, category_id: category, ...fields } = body as unknown as NewAssetLog
        const odd = this.misfit(found, fields)
        if (odd) return odd
        const made = data.log(this.makeOwnId(), fields.logged_on, fields)
        if (amount) {
          const answer = this.handle('POST', '/api/v1/transactions', { 'x-workspace-id': request.headers['x-workspace-id']!, 'idempotency-key': made.id }, JSON.stringify({ type: 'expense', status: 'posted', amount, account_id: account, occurred_on: fields.logged_on, lines: [{ category_id: category ?? null, cost_center_id: found.id }] }))
          const { id, status } = (answer.body as { data: Transaction }).data
          made.expense = { transaction_id: id, amount, total: amount, status: status as 'pending' | 'posted' }
          made.can = { ...made.can, cancel_transaction: true }
        }
        this.putLogs(found, [made, ...this.logsOf(found.id)])
        return { status: 201, body: { data: made } }
      })(request, params)))
    const aLog = (answer: (found: AssetLog, one: CostCenter, body: Body, request: FakeRequest) => FakeResponse) =>
      one((costCenter, body, [, id], request) => {
        const found = this.logsOf(costCenter.id).find((log) => log.id === id)
        return found ? answer(found, costCenter, body, request) : fail(404, 'not_found')
      })
    this.on('PATCH', '/cost-centers/*/logs/*', aLog((found, costCenter, body) => {
      const now = { ...found, ...body }
      const odd = this.misfit(costCenter, now, found.id)
      if (odd) return odd
      this.putLogs(costCenter, this.logsOf(costCenter.id).map((log) => (log === found ? now : log)))
      return ok({ data: now })
    }))
    this.on('DELETE', '/cost-centers/*/logs/*', aLog((found, costCenter, _body, { query }) => {
      if (query.get('cancel_transaction') === 'true') this.transactions = this.transactions.map((item) => (item.id === found.expense?.transaction_id ? { ...item, status: 'void' } : item))
      this.putLogs(costCenter, this.logsOf(costCenter.id).filter((log) => log !== found))
      return noContent()
    }))

    // --- what is to be remembered ---------------------------------------------------------------------------------------------
    this.on('GET', '/cost-centers/*/reminders', one((found) => ok({ data: this.remindersOf(found.id) })))
    this.on('POST', '/cost-centers/*/reminders', one((found, body) => {
      const made = data.reminderOf({ id: this.makeOwnId(), ...(body as unknown as AssetReminderInput) }, found)
      this.putReminders(found, [...this.remindersOf(found.id), made])
      return { status: 201, body: { data: made } }
    }))
    const aReminder = (answer: (found: AssetReminder, one: CostCenter, body: Body) => FakeResponse) =>
      one((costCenter, body, [, id]) => {
        const found = this.remindersOf(costCenter.id).find((reminder) => reminder.id === id)
        return found ? answer(found, costCenter, body) : fail(404, 'not_found')
      })
    const change = (found: AssetReminder, costCenter: CostCenter, changes: Partial<AssetReminder>): FakeResponse => {
      const { state: _state, ...rest } = found
      const now = data.reminderOf({ ...rest, ...changes }, costCenter)
      this.putReminders(costCenter, this.remindersOf(costCenter.id).map((reminder) => (reminder === found ? now : reminder)))
      return ok({ data: now })
    }
    this.on('PATCH', '/cost-centers/*/reminders/*', aReminder((found, costCenter, body) => change(found, costCenter, { ...body, snoozed_until: null })))
    this.on('DELETE', '/cost-centers/*/reminders/*', aReminder((found, costCenter) => {
      this.putReminders(costCenter, this.remindersOf(costCenter.id).filter((reminder) => reminder !== found))
      return noContent()
    }))
    this.on('POST', '/cost-centers/*/reminders/*/done', aReminder((found, costCenter, body) => {
      if (found.state === 'done') return fail(409, 'reminder_is_done')
      const on = (body.done_on as string | undefined) ?? data.today
      const last = found.last_done_odometer
      const odometer = (body.odometer as number | undefined) ?? (costCenter.odometer || last !== null ? Math.max(costCenter.odometer?.value ?? 0, last ?? 0) : null)
      const odd = this.misfit(costCenter, { logged_on: on, odometer })
      if (odd) return odd
      if (odometer !== null && last !== null && odometer < last) return fail(422, 'validation_failed', { fields: { odometer: [`The odometer was at ${last} the last time this was done.`] } })
      const done = { last_done_on: on, last_done_odometer: odometer, snoozed_until: null }
      if (!found.repeat_months && !found.repeat_distance) return change(found, costCenter, { ...done, state: 'done' })
      const [year, month] = on.split('-').map(Number) as [number, number]
      const next = new Date(Date.UTC(year, month - 1 + (found.repeat_months ?? 0), Number(on.slice(8)))).toISOString().slice(0, 10)
      return change(found, costCenter, { ...done, due_on: found.repeat_months ? next : null, due_odometer: found.repeat_distance ? odometer! + found.repeat_distance : null })
    }))
    this.on('POST', '/cost-centers/*/reminders/*/snooze', aReminder((found, costCenter, body) => (found.state === 'done' ? fail(409, 'reminder_is_done') : change(found, costCenter, { snoozed_until: String(body.until) }))))
  }

  /** The two other things, beside the car. */
  withMore(): this {
    this.costCenters = [data.generator, data.home, data.car, data.oldCar]
    return this
  }

  logsOf = (id: string): AssetLog[] => this.logs[id] ?? []
  remindersOf = (id: string): AssetReminder[] => this.reminders[id] ?? []

  private summaryOf(one: CostCenter): CostCenterSummary {
    return { cost_center: one, ...(this.costs[one.id] ?? data.noCosts), reminders: this.remindersOf(one.id).filter((reminder) => reminder.state !== 'done'), fuel_logs: this.logsOf(one.id).filter((log) => log.fuel_liters).slice(0, 5) }
  }

  private putCostCenter(now: CostCenter): CostCenter {
    this.costCenters = this.costCenters.map((one) => (one.id === now.id ? now : one))
    return now
  }

  private putLogs(one: CostCenter, logs: AssetLog[]): void {
    const sorted = [...logs].sort((a, b) => b.logged_on.localeCompare(a.logged_on))
    this.logs = { ...this.logs, [one.id]: sorted }
    const last = sorted.find((log) => log.odometer !== null)
    this.putCostCenter({ ...one, odometer: last ? { value: last.odometer!, logged_on: last.logged_on } : null })
  }

  private putReminders(one: CostCenter, reminders: AssetReminder[]): void {
    this.reminders = { ...this.reminders, [one.id]: reminders }
  }

  /** An odometer only goes up. */
  private misfit(one: CostCenter, { logged_on: on, odometer }: Pick<AssetLogFields, 'logged_on' | 'odometer'>, without?: string): FakeResponse | null {
    if (odometer === null || odometer === undefined) return null
    const neighbour = this.logsOf(one.id).find((log) => log.id !== without && log.odometer !== null && ((log.logged_on <= on && log.odometer > odometer) || (log.logged_on > on && log.odometer < odometer)))
    return neighbour ? fail(422, 'validation_failed', { fields: { odometer: ['The odometer does not fit.'] }, neighbour: { logged_on: neighbour.logged_on, odometer: neighbour.odometer } }) : null
  }

  private sentOnce(request: FakeRequest, answer: () => FakeResponse): FakeResponse {
    const key = request.headers['idempotency-key']
    if (!key) return fail(400, 'no_key')
    const sent = JSON.stringify([request.path, request.body])
    const before = this.kept.get(key)
    if (before) return before.sent === sent ? before.answer : fail(422, 'idempotency_key_reused')
    const now = answer()
    if (now.status === 201) this.kept.set(key, { sent, answer: now })
    return now
  }
}

/** Somebody who may only look. */
export function costCenterViewer(...more: string[]): CostCentersApi {
  const api = new CostCentersApi(['cost_centers.view', 'transactions.view', 'categories.view', 'accounts.view', ...more])
  const nothing = { update: false, delete: false }
  api.costCenters = [{ ...data.car, can: nothing }]
  api.logs = { [data.ids.car]: data.logs.map((log) => ({ ...log, can: { ...nothing, cancel_transaction: false } })) }
  api.reminders = { [data.ids.car]: data.reminders.map((reminder) => ({ ...reminder, can: { ...nothing, complete: false } })) }
  return api
}

/** The module is off: neither its field nor its rights are there. */
export function withoutCostCenters(): CostCentersApi {
  const api = new CostCentersApi(otherKeys)
  for (const workspace of [shell.ids.personal, shell.ids.shop]) {
    const { 'transaction.cost_center': _off, ...fields } = api.capabilities[workspace]!.fields as Record<string, boolean>
    api.capabilities[workspace] = { ...api.capabilities[workspace]!, fields }
  }
  return api
}
