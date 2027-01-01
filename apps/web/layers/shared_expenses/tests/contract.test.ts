import { describe, expect, it } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { errorsOf } from '../../../tests/support/contract'
import { ids } from '../../people_ledger/tests/fixtures/people'
import { ids as transactionIds } from '../../transactions/tests/fixtures/transactions'
import { SplitsApi } from './support/splits-api'

// What the fake API of this layer's tests answers follows /packages/contracts/openapi/shared_expenses.yaml.
const ask = (method: string, path: string, body?: object): unknown => new SplitsApi().handle(method, `/api/v1${path}`, { 'X-Workspace-Id': shell.ids.personal, 'Idempotency-Key': 'k' }, body ? JSON.stringify(body) : null).body
const others = (more: object = {}) => [{ contact_id: null, ...more }, { contact_id: ids.sara, ...more }]

describe('the shared expenses of the tests follow the contract', () => {
  it('one that is there, alone and in the list', () => {
    expect(errorsOf('SharedExpenseResponse', ask('GET', `/shared-expenses/${ids.dinner}`))).toEqual([])
    const { data } = ask('GET', '/shared-expenses') as { data: unknown[] }
    expect(data).toHaveLength(1)
    expect(errorsOf('SharedExpense', data[0])).toEqual([])
  })

  it('one that was made of a recorded expense, by percent', () => {
    expect(errorsOf('SharedExpenseResponse', ask('POST', '/shared-expenses', { title: 'Lunch', transaction_id: transactionIds.lunch, split_method: 'percent', shares: others({ percent: '50' }) }))).toEqual([])
  })

  it('one that is divided another way', () => {
    expect(errorsOf('SharedExpenseResponse', ask('PATCH', `/shared-expenses/${ids.dinner}`, { split_method: 'equal', shares: others() }))).toEqual([])
  })
})
