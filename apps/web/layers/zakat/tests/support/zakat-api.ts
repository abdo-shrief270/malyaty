import type { ZakatCalculation, ZakatEstimate, ZakatPaymentInput, ZakatProfile, ZakatProfileInput } from '#layers/zakat/app/types/zakat'
import { fail, ok } from '../../../../tests/support/fake-api'
import { everyKey as otherKeys, HoldingsApi } from '../../../holdings/tests/support/holdings-api'
import * as data from '../fixtures/zakat'

export const everyKey = [...otherKeys, ...data.zakatKeys]

/** The routes of /packages/contracts/openapi/zakat.yaml: enough of the rules for the screens. */
export class ZakatApi extends HoldingsApi {
  /** What the estimate says otherwise than the fixture. */
  estimate: Partial<ZakatEstimate> = {}
  profile: ZakatProfile = data.profile
  /** The latest day first. */
  calculations: ZakatCalculation[] = [data.lastYear]
  /** A rule keeps payments waiting for somebody's approval. */
  asksFirst = false

  constructor(keys: string[] = everyKey) {
    super(keys)
    if (keys.includes('zakat.view')) this.extend({ nav: [{ key: 'zakat', route: '/app/zakat', icon: 'heart-handshake' }] })

    this.on('GET', '/zakat', () => ok({ data: this.now() }))
    this.on('GET', '/zakat/profile', () => ok({ data: this.profile }))
    this.on('PUT', '/zakat/profile', ({ body }) => {
      const { choices, ...input } = body as ZakatProfileInput
      const changed = choices ? this.profile.choices.map((choice) => ({ ...choice, counts: choices.find((item) => item.id === choice.id)?.counts ?? choice.by_default })) : this.profile.choices
      this.profile = { ...this.profile, ...input, is_saved: true, choices: changed }
      return ok({ data: this.profile })
    })
    this.on('GET', '/zakat/calculations', (request) => this.page(this.calculations, request))
    this.on('POST', '/zakat/calculate', (request) => this.once(request, () => {
      const { due, calculation, missing_currencies: currencies, zakatable } = this.now()
      if (calculation?.payments.length) return fail(409, 'zakat_has_payments')
      if (!due) return fail(409, 'metal_price_missing')
      if (currencies.length) return fail(422, 'exchange_rate_missing', { currencies })
      const made = data.calculation({ id: this.makeOwnId(), due, zakatable })
      this.calculations = [made, ...this.calculations.filter((item) => item.due_on !== made.due_on)]
      return { status: 201, body: { data: made } }
    }))
    this.on('POST', '/zakat/calculations/*/pay', (request, [id]) => this.once(request, () => {
      const found = this.calculations.find((item) => item.id === id)
      if (!found) return fail(404, 'not_found')
      const { account_id: accountId, amount, occurred_on: on } = request.body as unknown as ZakatPaymentInput
      const account = this.accounts.find((item) => item.id === accountId)!
      const open = found.left.amount - found.waiting.amount
      if (open <= 0) return fail(409, 'zakat_nothing_left')
      if (!amount && account.currency !== found.due.currency) return fail(422, 'validation_failed', { fields: { amount: ['Say how much.'] } })
      const paid = amount ?? { ...found.due, amount: open }
      const made = data.payment(this.makeOwnId(), paid.amount, on, { amount: paid, counts: !this.asksFirst, account: { id: account.id, name: account.name }, transaction_id: this.makeOwnId() })
      const now = data.calculation({ ...found, payments: [made, ...found.payments] })
      this.calculations = this.calculations.map((item) => (item.id === found.id ? now : item))
      return { status: 201, body: { data: now } }
    }))
  }

  private now(): ZakatEstimate {
    const dueOn = this.profile.hawl_starts_on ? data.ramadan.on : null
    return data.estimate({
      has_profile: this.profile.is_saved, due_on: dueOn, due_on_hijri: dueOn ? data.ramadan.hijri : null, calendar: this.profile.calendar, rate_percent: this.profile.calendar === 'hijri' ? '2.5' : '2.577',
      calculation: (dueOn ? this.calculations.find((item) => item.due_on === dueOn) : this.calculations[0]) ?? null, ...this.estimate,
    })
  }
}

/** Somebody who may only look. */
export function zakatViewer(...more: string[]): ZakatApi {
  return new ZakatApi(['zakat.view', 'holdings.view', 'transactions.view', 'accounts.view', ...more])
}
