import { describe, expect, it } from 'vitest'
import { parse } from 'yaml'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import Ajv2020 from 'ajv/dist/2020'
import { errorsOf } from '../../../tests/support/contract'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import * as data from './fixtures/reports'

// The fixtures of this layer's tests follow /packages/contracts/openapi/reports.yaml. The answers of the reports have no schema of
// their own there: theirs is taken from the path.
const files = ['reports', 'kernel'].map((name) => parse(readFileSync(join(import.meta.dirname, '..', '..', '..', '..', '..', 'packages', 'contracts', 'openapi', `${name}.yaml`), 'utf8')))
const ajv = new Ajv2020({ strict: false, validateFormats: false, allErrors: true })
ajv.addSchema({ $id: 'reports', components: { schemas: Object.assign({}, ...files.map((file) => file.components?.schemas)) } })

function errorsOfAnswer(view: string, value: unknown): unknown {
  const schema = files[0].paths[`/reports/${view}`].get.responses['200'].content['application/json'].schema
  const validate = ajv.compile(JSON.parse(JSON.stringify(schema).replaceAll('"#/', '"reports#/')))
  return validate({ data: value }) ? [] : validate.errors
}
const year = { from: '2026-01-10', to: '2026-12-31' }

describe('reports follow the contract', () => {
  it.each<[string, unknown[]]>([
    ['by-category', [data.byCategory, data.received, data.nothingSpent]],
    ['trend', [data.trend(year), data.trend(year, 'week')]],
    ['cash-flow', [data.cashFlow(year, -500, () => ({ income: 5, moved_out: 3, rate_difference: -1 }), { missing_currencies: ['USD'], is_converted: true })]],
  ])('%s', (view, values) => {
    for (const value of values) expect(errorsOfAnswer(view, value)).toEqual([])
  })

  it.each<[string, unknown[]]>([
    ['MonthSummaryWidget', [data.monthSummary, data.emptyMonth]],
    ['TopCategoriesWidget', [data.topCategories, data.noCategories]],
    ['CustomReportAnswer', [data.customSpending, data.customFlow, data.nothingCustom].map((report) => ({ data: report }))],
    ['ReportExportAnswer', [data.queuedFile, data.readyFile].map((file) => ({ data: file }))],
    ['CustomReportQuestion', [{ show: 'spending', by: 'category', from: '2026-01-01', to: '2026-12-31', filter: { account_id: accountIds.cash } }]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })

  it('groups', () => expect(errorsOfAnswer('groups', data.groups)).toEqual([]))

  it('would notice a field that is not in the contract', () => {
    expect(errorsOfAnswer('trend', { ...data.trend(year), extra: 1 })).not.toEqual([])
  })
})
