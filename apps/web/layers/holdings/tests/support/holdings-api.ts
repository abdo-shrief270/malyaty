import type { Money } from '~/types/api'
import type { Holding, HoldingChanges, HoldingInput, HoldingValuation, MetalPrice, NetWorth } from '#layers/holdings/app/types/holdings'
import { fail, noContent, ok, type FakeHandler, type FakeResponse } from '../../../../tests/support/fake-api'
import { everyKey as otherKeys, ProjectsApi } from '../../../projects/tests/support/projects-api'
import * as data from '../fixtures/holdings'

export const everyKey = [...otherKeys, ...data.holdingKeys, 'dues.view', 'multi_currency.manage', 'scheduled.view', 'scheduled.create', 'entitlements.manage']
  .filter((key, index, all) => all.indexOf(key) === index)

/** The routes of /packages/contracts/openapi/holdings.yaml over lists in memory: enough of the rules for the screens. */
export class HoldingsApi extends ProjectsApi {
  holdings: Holding[] = data.holdings
  valuations: Record<string, HoldingValuation[]> = { [data.ids.car]: data.carValuations }
  prices: MetalPrice[] = data.prices
  /** What is said otherwise than the holdings give. */
  netWorth: Partial<NetWorth> = {}
  /** Whether the module `scheduled` is on. */
  hasPlans = true

  constructor(keys: string[] = everyKey) {
    super(keys)
    if (keys.includes('holdings.view')) this.extend({ nav: [{ key: 'holdings', route: '/app/worth', icon: 'gem' }], widgets: [{ key: 'net_worth', size: 'lg' }] })
    const worth = (): NetWorth => ({ ...data.netWorthOf(this.holdings), ...this.netWorth })
    this.widgetData.net_worth = () => {
      const { net, assets, liabilities, change, missing_currencies: missing, without_price: unpriced } = worth()
      return { net, assets, liabilities, change, points: data.points, missing_currencies: missing, without_price: unpriced }
    }
    this.on('GET', '/net-worth', () => ok({ data: worth() }))
    this.on('GET', '/net-worth/history', () => ok({ data: data.points, meta: { currency: 'EGP', missing_currencies: worth().missing_currencies, without_price: worth().without_price } }))

    this.on('GET', '/holdings', (request) => {
      const [type, archived] = [request.query.get('filter[type]'), request.query.get('filter[is_archived]') === 'true']
      return this.page(this.holdings.filter((holding) => holding.is_archived === archived && (!type || holding.type === type)), request)
    })
    this.on('POST', '/holdings', (request) => this.once(request, () => {
      const { worth: estimate, ...input } = request.body as unknown as HoldingInput
      const valued = estimate && data.valuation(700 + this.holdings.length, data.today, estimate.amount)
      const made = this.build({ id: this.makeOwnId(), type: input.type, name: input.name, currency: (estimate ?? input.purchase_amount)?.currency ?? 'EGP' }, { plan_payouts: true, ...input }, valued && { ...valued, amount: estimate })
      this.holdings = [made, ...this.holdings]
      if (valued) this.valuations = { ...this.valuations, [made.id]: [valued] }
      return { status: 201, body: { data: made } }
    }))
    const one = (answer: (found: Holding, body: Record<string, unknown>) => FakeResponse): FakeHandler => ({ body }, params) => {
      const found = this.holdings.find((holding) => holding.id === params[0])
      return found ? answer(found, body ?? {}) : fail(404, 'not_found')
    }
    this.on('GET', '/holdings/*', one((found) => ok({ data: found })))
    this.on('PATCH', '/holdings/*', one((found, body) => ok({ data: this.put(this.build(found, body as HoldingChanges)) })))
    this.on('DELETE', '/holdings/*', one((found) => {
      this.holdings = this.holdings.filter((holding) => holding !== found)
      return noContent()
    }))
    this.on('GET', '/holdings/*/valuations', (request, [id]) => this.page(this.valuations[id!] ?? [], request))
    this.on('POST', '/holdings/*/valuations', (request, params) => this.once(request, () =>
      one((found, body) => {
        if (found.type === 'gold') return fail(409, 'holding_follows_price')
        const { amount, valued_on: on } = body as { amount: Money; valued_on: string }
        const made = { ...data.valuation(800 + this.calls('POST', '').length, on, 0), amount }
        const all = [made, ...(this.valuations[found.id] ?? []).filter((item) => item.valued_on !== on)].sort((a, b) => (a.valued_on < b.valued_on ? 1 : -1))
        this.valuations = { ...this.valuations, [found.id]: all }
        return { status: 201, body: { data: made, meta: { holding: this.put(this.build(found, {}, all[0])) } } }
      })(request, params)))

    this.on('GET', '/metal-prices', () => ok({ data: this.prices }))
    this.on('PUT', '/metal-prices/override', ({ body }) => {
      const { metal, karat, price_on: on, price_per_gram: price } = body as unknown as { metal: string; karat: number; price_on: string; price_per_gram: Money | null }
      const feed = data.prices.find((item) => item.metal === metal && item.karat === karat)!
      const now: MetalPrice = price ? { ...feed, price_per_gram: price, price_on: on, source: 'own' } : feed
      this.prices = this.prices.map((item) => (item.metal === metal && item.karat === karat ? now : item))
      this.holdings = this.holdings.map((holding) => (holding.type === 'gold' ? this.build(holding, {}) : holding))
      return ok({ data: now })
    })
  }

  /** The holding with what was sent for it. */
  private build(before: Pick<Holding, 'id' | 'type' | 'name'> & Partial<Holding>, input: HoldingChanges, valued?: HoldingValuation): Holding {
    const { payout_frequency: frequency, payout_amount: amount, payout_account_id: accountId, plan_payouts: planned, ...fields } = input
    const had = before.payout
    const account = this.accounts.find((item) => item.id === accountId)
    const pays = {
      frequency: frequency === undefined ? had?.frequency : (frequency ?? undefined),
      ...(amount === undefined ? { amount: had?.amount, is_typed: had?.is_typed } : { amount, is_typed: !!amount }),
      account: accountId === undefined ? (had?.account ?? null) : account ? { id: account.id, name: account.name } : null,
      status: !this.hasPlans ? ('module_off' as const) : planned === undefined ? had?.status : planned ? ('planned' as const) : ('not_planned' as const),
    }
    const isBack = fields.is_archived === false
    return data.holdingOf({ ...before, ...fields, payout: pays.frequency ? pays : null, valued, ended_on: isBack ? null : (fields.ended_on ?? before.ended_on ?? null) }, this.prices)
  }

  /** As the API does with an `Idempotency-Key`: the same request again gets the same answer. */
  protected once(request: Parameters<FakeHandler>[0], answer: () => FakeResponse): FakeResponse {
    const key = request.headers['idempotency-key']
    if (!key) return fail(400, 'no_key')
    const sent = JSON.stringify([request.path, request.body])
    const before = this.kept.get(key)
    if (before) return before.sent === sent ? before.answer : fail(422, 'idempotency_key_reused')
    const now = answer()
    if (now.status === 201) this.kept.set(key, { sent, answer: now })
    return now
  }

  private put(now: Holding): Holding {
    this.holdings = this.holdings.map((holding) => (holding.id === now.id ? now : holding))
    return now
  }
}

/** Somebody who may only look. */
export function holdingViewer(...more: string[]): HoldingsApi {
  const api = new HoldingsApi(['holdings.view', 'transactions.view', 'accounts.view', ...more])
  for (const capabilities of Object.values(api.capabilities)) capabilities.permissions = capabilities.permissions.filter((key) => !key.endsWith('.manage'))
  api.holdings = data.holdings.map((holding) => ({ ...holding, can: data.nothing }))
  return api
}
