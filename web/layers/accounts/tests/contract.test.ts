import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/accounts'

// The fixtures of this layer's tests follow /contracts/openapi/accounts.yaml.
describe('account fixtures follow the contract', () => {
  it.each<[string, unknown[]]>([
    ['Account', [...data.accounts, data.custody]],
    ['AccountTotals', [data.totals(), data.totals({ is_converted: false, rates_on: null, missing_currencies: ['SDG'] })]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })

  it('would notice a field that is not in the contract', () => {
    expect(errorsOf('Account', { ...data.accounts[0], limit: 1 })).not.toEqual([])
  })
})
