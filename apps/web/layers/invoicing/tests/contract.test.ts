import { describe, expect, it } from 'vitest'
import { errorsOf } from '../../../tests/support/contract'
import { ids as contactIds } from '../../contacts/tests/fixtures/contacts'
import { egp } from '../../projects/tests/fixtures/projects'
import * as data from './fixtures/invoices'
import { InvoicingApi } from './support/invoicing-api'

// The fixtures of this layer's tests, and what its forms send, follow /packages/contracts/openapi/invoicing.yaml.
let key = 0
const headers = () => ({ 'x-workspace-id': '01jtest0000000000000000010', 'idempotency-key': `k${++key}` })
const api = new InvoicingApi()
const answer = (method: string, path: string, body?: object) => api.handle(method, `/api/v1${path}`, headers(), body ? JSON.stringify(body) : null).body as Record<string, unknown>
const input = { project_id: null, contact_id: contactIds.delta, currency: 'EGP', issued_on: null, due_on: null, language: 'en', notes: null, discount: egp(100), items: [{ description: 'Work', quantity: '1.50', unit_amount: egp(1000) }] }
const payment = { account_id: '01jacct0000000000000000001', amount: egp(100_000), occurred_on: '2026-12-22', status: 'posted' }

describe('what the tests use follows the contract', () => {
  it.each<[string, () => unknown[]]>([
    ['InvoiceInput', () => [input]],
    ['DuePaymentToRecord', () => [payment]],
    ['Invoice', () => data.invoices.map(data.summaryOf)],
    ['InvoiceWithItems', () => [...data.invoices, (answer('POST', `/invoices/${data.ids.eleven}/pay`, payment)).data]],
    ['InvoiceResponse', () => [answer('POST', '/invoices', input), answer('PATCH', `/invoices/${data.ids.draft}`, { notes: null }), answer('POST', `/invoices/${data.ids.draft}/issue`), answer('POST', `/invoices/${data.ids.twelve}/send`, {})]],
    ['InvoiceSettings', () => [data.settings, { ...data.settings, logo: data.logo }]],
    ['InvoiceTotals', () => [(answer('GET', '/invoices').meta as { totals: unknown }).totals]],
    ['UnpaidInvoicesWidget', () => [(answer('GET', '/dashboard?keys=invoices_unpaid').widgets as { data: unknown }[])[0]!.data]],
  ])('%s', (schema, values) => {
    for (const value of values()) expect(errorsOf(schema, value)).toEqual([])
  })
})
