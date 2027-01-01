import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/cost-centers'
import { CostCentersApi } from './support/cost-centers-api'

// The fixtures of this layer's tests follow /packages/contracts/openapi/cost_centers.yaml.
const headers = { 'x-workspace-id': '01jtest0000000000000000010', 'idempotency-key': 'one' }
const answer = (method: string, path: string, body?: object) => new CostCentersApi().handle(method, `/api/v1${path}`, headers, body ? JSON.stringify(body) : null).body as { data: unknown; widgets: { data: unknown }[] }
const car = `/cost-centers/${data.ids.car}`

describe('what the tests use follows the contract', () => {
  it.each<[string, unknown[]]>([
    ['CostCenter', [data.car, data.home, data.generator, data.oldCar, answer('POST', '/cost-centers', { type: 'general', name: 'x', plate: null, model: null }).data]],
    ['CostCenterSummaryResponse', [answer('GET', `${car}/summary`)]],
    ['CostCenterSummary', [{ cost_center: data.home, ...data.noCosts, reminders: [], fuel_logs: [] }]],
    ['AssetLog', [...data.logs, answer('POST', `${car}/logs`, { logged_on: data.today, odometer: 91_000, fuel_liters: '41.5', is_full_tank: true, note: null, amount: data.egp(100), account_id: '01jacct0000000000000000001' }).data]],
    ['AssetReminderListResponse', [answer('GET', `${car}/reminders`)]],
    ['AssetReminder', [answer('POST', `${car}/reminders/${data.ids.oil}/done`, { done_on: data.today }).data, answer('POST', `${car}/reminders/${data.ids.licence}/snooze`, { until: '2027-01-05' }).data]],
    ['AssetRemindersWidget', [answer('GET', '/dashboard?keys=asset_reminders').widgets[0]!.data]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
