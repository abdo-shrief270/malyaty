import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/budgets'
import { BudgetsApi } from './support/budgets-api'

// The fixtures of this layer's tests follow /packages/contracts/openapi/budgets.yaml.
const headers = { 'x-workspace-id': '01jtest0000000000000000010' }
function answers(set: (api: BudgetsApi) => void, method: string, path: string, body?: object): unknown {
  const api = new BudgetsApi()
  api.projectLimits = data.projectLimits
  set(api)
  return api.handle(method, `/api/v1${path}`, headers, body ? JSON.stringify(body) : null).body
}
const to = (mode: 'category_limit' | 'envelope' | 'percentage' | 'none') => (api: BudgetsApi) => void (api.mode = mode)
const status = (mode: Parameters<typeof to>[0], query = '') => answers(to(mode), 'GET', `/budgets/status${query}`)
const widget = (mode: Parameters<typeof to>[0]) => (answers(to(mode), 'GET', '/dashboard?keys=budgets') as { widgets: { data: unknown }[] }).widgets[0]!.data

describe('what the tests use follows the contract', () => {
  it.each<[string, unknown[]]>([
    ['BudgetStatusResponse', [status('category_limit'), status('percentage'), status('envelope'), status('none'), status('category_limit', '?month=2027-02'), answers(to('category_limit'), 'PUT', '/budgets/category-limits', { limits: [{ category_id: data.ids.food, amount: data.egp(100), rollover: true, alert_thresholds: [] }] })]],
    ['EnvelopesResponse', [answers(to('envelope'), 'GET', '/envelopes'), answers(to('envelope'), 'PUT', '/envelopes', { envelopes: [{ category_id: data.ids.gifts, amount: data.egp(5) }] })]],
    ['BudgetResponse', [answers(to('none'), 'POST', '/budgets', { scope_type: 'project', scope_id: '01jprj00000000000000000003', period: 'monthly', amount: data.egp(5), rollover: false, alert_thresholds: [80] }), answers(to('none'), 'PATCH', `/budgets/${data.ids.websiteLimit}`, { amount: data.egp(7) })]],
    ['BudgetsWidget', [widget('category_limit'), widget('envelope'), widget('percentage'), widget('none')]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
