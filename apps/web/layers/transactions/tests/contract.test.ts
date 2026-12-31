import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import { draftOf, emptyDraft, entryInput, templatePayload } from '../app/utils/entry-draft'
import * as data from './fixtures/transactions'
import { TransactionsApi } from './support/transactions-api'

// The fixtures of this layer's tests, what its fake API makes of them and what its forms send follow
// /packages/contracts/openapi/transactions.yaml.
const headers = { 'x-workspace-id': '01jtest0000000000000000010' }
const answer = (path: string) => new TransactionsApi().handle('GET', `/api/v1${path}`, headers, null).body as { data: unknown; meta?: { totals: unknown } }

describe('transactions follow the contract', () => {
  it.each<[string, unknown[]]>([
    ['Transaction', [...data.transactions, data.hidden]],
    ['TransactionTotals', [answer('/transactions').meta?.totals]],
    ['TransactionTemplate', data.templates],
    ['EntryFields', data.transactions.filter((item) => item.type !== 'transfer').map((item) => entryInput(draftOf(item), item.amount.currency, null))],
    ['TransferFields', data.transactions.filter((item) => item.type === 'transfer').map((item) => entryInput(draftOf(item), 'EGP', 'EGP'))],
    ['TemplatePayload', [...data.transactions.map((item) => templatePayload(draftOf(item), item.amount.currency, 'EGP')), templatePayload(emptyDraft('transfer'), 'EGP', null)]],
  ])('%s', (schema, values) => {
    expect(values.length).toBeGreaterThan(0)
    for (const value of values) expect(errorsOf(schema, value)).toEqual([])
  })

  it('would notice a field that is not in the contract', () => {
    expect(errorsOf('Transaction', { ...data.transactions[0], paid: true })).not.toEqual([])
  })
})
