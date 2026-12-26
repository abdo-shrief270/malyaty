import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import * as data from './fixtures/contacts'
import { ContactsApi } from './support/contacts-api'

// The fixtures of this layer's tests, and what its fake API works out from them, follow /contracts/openapi/contacts.yaml.
const headers = { 'x-workspace-id': '01jtest0000000000000000010' }
const answer = (path: string) => new ContactsApi().handle('GET', `/api/v1${path}`, headers, null).body as { data: unknown; meta?: { totals: unknown } }

describe('contact and due fixtures follow the contract', () => {
  it.each<[string, unknown[]]>([
    ['Contact', [...data.contacts, ...(answer('/contacts').data as unknown[])]],
    ['Due', data.dues],
    ['ContactBalanceInBase', [data.balance, answer(`/contacts/${data.ids.delta}/balance`).data]],
    ['DueTotals', [answer('/dues').meta?.totals]],
  ])('%s', (schema, values) => {
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })

  it('works out the balance as the sample has it', () => {
    expect(answer(`/contacts/${data.ids.delta}/balance`).data).toEqual(data.balance)
  })

  it('would notice a field that is not in the contract', () => {
    expect(errorsOf('Due', { ...data.dues[0], paid: true })).not.toEqual([])
  })
})
