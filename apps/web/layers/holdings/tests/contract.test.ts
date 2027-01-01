import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/holdings'
import { HoldingsApi } from './support/holdings-api'

// The fixtures of this layer's tests follow /packages/contracts/openapi/holdings.yaml.
const headers = { 'x-workspace-id': '01jtest0000000000000000010', 'idempotency-key': 'one' }
const answer = (method: string, path: string, body?: object) => new HoldingsApi().handle(method, `/api/v1${path}`, headers, body ? JSON.stringify(body) : null).body as Record<string, unknown>
const valued = answer('POST', `/holdings/${data.ids.car}/valuations`, { amount: data.egp(5), valued_on: data.today }) as { data: unknown; meta: { holding: unknown } }
const unpriced = { ...data.gold, worth: { ...data.gold.worth, amount: null, base: null, on: null, price_per_gram: null } }
const ended = data.holdingOf({ ...data.certificate, matures_on: '2026-12-01' })
const shared = data.holdingOf({ ...data.certificate, visibility: 'private' })

describe('what the tests use follows the contract', () => {
  it.each<[string, unknown[]]>([
    ['Holding', [...data.holdings, ended, shared, unpriced, valued.meta.holding]],
    ['HoldingResponse', [answer('POST', '/holdings', { type: 'certificate', name: 'x', purchase_amount: data.egp(100), payout_frequency: 'yearly', payout_account_id: data.ids.bank }), answer('PATCH', `/holdings/${data.ids.car}`, { is_archived: true, ended_on: data.today })]],
    ['HoldingValuation', [...data.carValuations, valued.data]],
    ['MetalPrice', [...data.prices, ...data.unknownPrices(), answer('PUT', '/metal-prices/override', { metal: 'gold', karat: 21, price_on: data.today, price_per_gram: data.egp(700_000) }).data]],
    ['NetWorth', [answer('GET', '/net-worth').data, data.netWorthOf([unpriced], [data.owedToMore, data.owedToModule])]],
    ['NetWorthPoint', data.points],
    ['NetWorth', [{ ...data.netWorthOf(data.holdings), leaves_out: ['accounts', 'dues', 'scheduled'] }]],
    ['NetWorthWidget', [(answer('GET', '/dashboard?keys=net_worth') as { widgets: { data: unknown }[] }).widgets[0]!.data]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})

it('knows a plan that is over, and one that others would see', () => {
  expect([ended.payout!.status, shared.payout!.status]).toEqual(['ended', 'incomplete'])
})
