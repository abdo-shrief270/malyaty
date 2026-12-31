import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import type { Due } from '#layers/contacts/app/types/contacts'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import { ids as transactionIds } from '../../transactions/tests/fixtures/transactions'
import * as data from './fixtures/contacts'
import { ContactsApi } from './support/contacts-api'
import { SettleApi } from './support/settle-api'

// The fixtures of this layer's tests, and what its fake API works out from them, follow /packages/contracts/openapi/contacts.yaml.
const headers = { 'x-workspace-id': '01jtest0000000000000000010' }
const answer = (path: string) => new ContactsApi().handle('GET', `/api/v1${path}`, headers, null).body as { data: unknown; meta?: { totals: unknown } }

describe('contact and due fixtures follow the contract', () => {
  it.each<[string, unknown[]]>([
    ['Contact', [...data.contacts, ...(answer('/contacts').data as unknown[])]],
    ['Due', [...data.dues, ...(answer('/dues').data as unknown[])]],
    ['DueWithPayments', [answer(`/dues/${data.ids.kitchen}`).data, answer(`/dues/${data.ids.settled}`).data, answer(`/dues/${data.ids.dinner}`).data]],
    ['ContactBalanceInBase', [data.balance, answer(`/contacts/${data.ids.delta}/balance`).data]],
    ['DueTotals', [answer('/dues').meta?.totals]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })

  it('answers a payment as the contract has it, and sends what it takes', () => {
    const api = new SettleApi()
    const settle = (id: string, body: object, key: string) => api.handle('POST', `/api/v1/dues/${id}/settle`, { ...headers, 'idempotency-key': key }, JSON.stringify(body))
    const recorded = { account_id: accountIds.cash, amount: data.egp(10000), occurred_on: data.today, status: 'posted' }
    expect(errorsOf('DuePaymentToRecord', recorded)).toEqual([])
    const first = settle(data.ids.dinner, recorded, 'one')
    expect(first.status).toBe(201)
    expect(errorsOf('DueWithPayments', (first.body as { data: unknown }).data)).toEqual([])
    const linked = { transaction_id: transactionIds.salary }
    expect(errorsOf('DuePaymentToLink', linked)).toEqual([])
    const second = settle(data.ids.dinner, linked, 'two').body as { data: Due }
    expect(errorsOf('DueWithPayments', second.data)).toEqual([])
    expect(second.data).toMatchObject({ status: 'settled', settled: data.egp(45050) })
  })

  it('works out the balance as the sample has it', () => {
    expect(answer(`/contacts/${data.ids.delta}/balance`).data).toEqual(data.balance)
  })

  it('would notice a field that is not in the contract', () => {
    expect(errorsOf('Due', { ...data.dues[0], paid: true })).not.toEqual([])
  })
})
