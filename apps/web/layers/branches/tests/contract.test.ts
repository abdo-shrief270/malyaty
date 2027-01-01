import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/branches'
import { BranchesApi } from './support/branches-api'

// The fixtures of the tests of branches and departments follow /packages/contracts/openapi/branches.yaml and departments.yaml.
const answer = (method: string, path: string, body?: object) => new BranchesApi().handle(method, `/api/v1${path}`, { 'x-workspace-id': '01jtest0000000000000000010' }, body ? JSON.stringify(body) : null).body

describe('what the tests use follows the contract', () => {
  it.each<[string, unknown[]]>([
    ['Branch', [data.maadi, data.oldShop]],
    ['BranchResponse', [answer('POST', '/branches', { name: 'x', code: null }), answer('PUT', `/branches/${data.ids.nasr}/accounts`, { account_ids: [] })]],
    ['BranchListResponse', [answer('GET', '/branches')]],
    ['BranchesSummaryResponse', [answer('GET', '/branches/summary')]],
    ['Department', [data.sales, data.marketing, data.closed]],
    ['DepartmentResponse', [answer('POST', '/departments', { name: 'x', parent_id: null })]],
    ['DepartmentListResponse', [answer('GET', '/departments')]],
    ['DepartmentsSummaryResponse', [answer('GET', '/departments/summary')]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
