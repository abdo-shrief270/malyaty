import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/accounts'
import { AccountsApi } from './support/accounts-api'

/** As the fake API answers it, with and without a correction that waits. */
function balance(checks = [] as typeof data.checks): unknown {
  const api = new AccountsApi()
  api.checks = { [data.ids.cash]: checks }
  return (api.handle('GET', `/api/v1/accounts/${data.ids.cash}/balance`, {}, null).body as { data: unknown }).data
}

// The fixtures of this layer's tests follow /packages/contracts/openapi/accounts.yaml.
describe('account fixtures follow the contract', () => {
  it.each<[string, unknown[]]>([
    ['Account', [...data.accounts, data.custody]],
    ['AccountTotals', [data.totals(), data.totals({ is_converted: false, rates_on: null, missing_currencies: ['SDG'] })]],
    ['Reconciliation', data.checks],
    ['AccountBalanceOnDay', [balance(), balance(data.checks)]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })

  it('would notice a field that is not in the contract', () => {
    expect(errorsOf('Account', { ...data.accounts[0], limit: 1 })).not.toEqual([])
  })
})
