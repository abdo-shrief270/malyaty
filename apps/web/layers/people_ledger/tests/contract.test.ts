import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as shell from '../../../tests/fixtures/data'
import * as data from './fixtures/people'
import { PeopleApi } from './support/people-api'

// What the fake API of this layer's tests answers follows /packages/contracts/openapi/people_ledger.yaml.
const ask = (api: PeopleApi, method: string, path: string, body?: object): unknown => api.handle(method, `/api/v1${path}`, { 'X-Workspace-Id': shell.ids.personal, 'Idempotency-Key': 'k' }, body ? JSON.stringify(body) : null).body

describe('the people fixtures follow the contract', () => {
  const api = new PeopleApi()

  it('balances', () => {
    expect(errorsOf('PeopleBalances', ask(api, 'GET', '/people-balances'))).toEqual([])
  })

  it.each([
    ['with an account', data.ids.lent],
    ['without one', data.ids.borrowed],
  ])('a loan %s', (_name, id) => {
    expect(errorsOf('LoanResponse', ask(api, 'GET', `/loans/${id}`))).toEqual([])
  })

  it('a loan with money somewhere hidden, and one that was made', () => {
    const other = new PeopleApi()
    other.hiddenLoans.add(data.ids.lent)
    expect(errorsOf('LoanResponse', ask(other, 'GET', `/loans/${data.ids.lent}`))).toEqual([])
    expect(errorsOf('LoanResponse', ask(other, 'POST', '/loans', { direction: 'lent', contact_id: data.ids.sara, amount: data.egp(100) }))).toEqual([])
  })

  it('would notice a field that is not in the contract', () => {
    expect(errorsOf('PeopleBalances', { data: [], meta: { next_cursor: null } })).not.toEqual([])
  })
})
