import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/currency'
import { CurrencyApi } from './support/currency-api'

// The fixtures of this layer's tests follow /packages/contracts/openapi/currency.yaml.
describe('currency fixtures follow the contract', () => {
  const api = new CurrencyApi()
  api.own = [{ on: data.today, base: 'EGP', quote: 'LBP', rate: '1650' }]

  it.each<[string, unknown[]]>([
    ['Currency', [...data.currenciesIn('ar'), ...data.currenciesIn('en')]],
    ['ExchangeRate', [data.rate(), ...api.rates(data.today)]],
    ['ExchangeRateOverrideInput', api.own],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })

  it('would notice a rate that is a number', () => {
    expect(errorsOf('ExchangeRate', { ...data.rate(), rate: 54.23 })).not.toEqual([])
  })
})
