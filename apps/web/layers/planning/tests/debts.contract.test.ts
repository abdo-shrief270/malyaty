import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/debts'
import { DebtsApi } from './support/debts-api'

const headers = { 'x-workspace-id': '01jtest0000000000000000010' }
const answer = (query: string) => (new DebtsApi().handle('GET', `/api/v1/debt-plan${query}`, headers, null).body as { data: unknown }).data

describe('what the tests use follows the contract', () => {
  it('DebtPlan', () => {
    const stuck = { ...data.planOf('avalanche', 0), ends_on: null, interest: null, interest_of_least: null, kept: null, debts: [{ ...data.card, ends_on: null, problem: 'never_ends' }], leaves_out: ['dues'], without_rate: [{ record: data.fridge.record, name: 'Visa', left: { amount: 5, currency: 'AED' } }] }
    for (const plan of [answer(''), answer('?method=snowball&extra=150000'), data.empty, stuck]) expect(errorsOf('DebtPlan', plan)).toEqual([])
  })
})
