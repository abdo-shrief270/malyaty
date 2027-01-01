import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/planned'
import { PlannedApi } from './support/planned-api'

// What the tests of the layers forecast, planning and calendar use follows /packages/contracts/openapi/{forecast,planning,calendar}.yaml.
const headers = { 'x-workspace-id': '01jtest0000000000000000010', 'idempotency-key': 'one' }
const api = new PlannedApi()
api.movements = [data.salaryWaits, data.noorPays, data.sofa, ...api.movements]
const empty = new PlannedApi().startEmpty()
const answer = (method: string, path: string, body?: object, from = api) => from.handle(method, `/api/v1${path}`, headers, body ? JSON.stringify(body) : null).body as { data: unknown }
const everyAdjustment = [{ type: 'purchase', title: null, on: '2027-03-01', amount: data.egp(5) }, { type: 'monthly', title: 'Gym', direction: 'out', on: '2027-02-01', amount: data.egp(5) }, { type: 'leave_out', item_id: data.ids.rent }, { type: 'change_item', item_id: data.ids.salary, from: '2027-02', amount: data.egp(5) }]

describe('what the tests use follows the contract', () => {
  it.each<[string, unknown[]]>([
    ['SafeToSpend', [answer('GET', '/safe-to-spend').data, answer('GET', '/safe-to-spend', undefined, empty).data]],
    ['Forecast', [answer('GET', '/forecast?months=12').data, answer('GET', '/forecast', undefined, empty).data]],
    ['ForecastSettingsResponse', [answer('GET', '/forecast/settings'), answer('PUT', '/forecast/settings', { card_payment: 'minimum', with_goals: true })]],
    ['ScenarioForecastResponse', [answer('GET', `/scenarios/${data.ids.phone}/forecast?months=6`), answer('POST', '/scenarios/preview', { adjustments: everyAdjustment })]],
    ['ScenarioAdjustments', [everyAdjustment]],
    ['ScenarioResponse', [answer('POST', '/scenarios', { name: 'All of it', adjustments: everyAdjustment }), answer('PATCH', `/scenarios/${data.ids.flat}`, { name: 'Flat' })]],
    ['Scenario', (answer('GET', '/scenarios?months=3').data as unknown[])],
    ['CalendarFeedResponse', [answer('POST', '/calendar-feeds', { name: 'x', include: ['in'], shows_amounts: true })]],
    ['CalendarEntry', (answer('GET', '/calendar?from=2027-01-01&to=2027-01-31').data as { days: { entries: unknown[] }[] }).days.flatMap((day) => day.entries)],
  ])('%s', (schema, values) => {
    expect(values.length).toBeGreaterThan(0)
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
