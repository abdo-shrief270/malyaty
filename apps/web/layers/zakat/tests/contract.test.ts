import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/zakat'
import { ZakatApi } from './support/zakat-api'

// The fixtures of this layer's tests follow /packages/contracts/openapi/zakat.yaml.
const headers = { 'x-workspace-id': '01jtest0000000000000000010', 'idempotency-key': 'one' }
const api = new ZakatApi()
const answer = (method: string, path: string, body?: object, key = 'one') => api.handle(method, `/api/v1${path}`, { ...headers, 'idempotency-key': key }, body ? JSON.stringify(body) : null).body as Record<string, { id: string }>
const kept = answer('POST', '/zakat/calculate')
const paid = answer('POST', `/zakat/calculations/${kept.data!.id}/pay`, { account_id: data.ids.bank, occurred_on: '2026-12-22', amount: data.egp(100) }, 'two')

describe('what the tests use follows the contract', () => {
  it.each<[string, unknown[]]>([
    ['ZakatEstimate', [data.estimate(), data.estimate(data.withoutNisab), data.estimate({ due_on: null, due_on_hijri: null, calculation: data.lastYear }), answer('GET', '/zakat').data]],
    ['ZakatProfile', [data.profile, data.noProfile]],
    ['ZakatProfileResponse', [answer('PUT', '/zakat/profile', { calendar: 'gregorian', choices: [] })]],
    ['ZakatCalculation', [data.lastYear]],
    ['ZakatCalculationResponse', [kept, paid]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })
})
