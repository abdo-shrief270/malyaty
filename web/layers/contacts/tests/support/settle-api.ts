import type { Money } from '~/types/api'
import type { Due, DuePayment, DuePaymentToLink, DuePaymentToRecord } from '#layers/contacts/app/types/contacts'
import type { Transaction } from '#layers/transactions/app/types/transactions'
import * as shell from '../../../../tests/fixtures/data'
import { fail, type FakeResponse } from '../../../../tests/support/fake-api'
import * as transactionData from '../../../transactions/tests/fixtures/transactions'
import { everyKey, TransactionsApi } from '../../../transactions/tests/support/transactions-api'
import * as data from '../fixtures/contacts'

const invalid = (field: string, message: string): FakeResponse => fail(422, 'validation_failed', { fields: { [field]: [message] } })
const refused = (status: number, code: string, details = {}): FakeResponse => fail(status, code, details, `API message for ${code}`)

/** Dues beside accounts and transactions: POST /dues/{id}/settle records in the one and counts in the other. */
export class SettleApi extends TransactionsApi {
  private readonly answers = new Map<string, { sent: string; answer: FakeResponse }>()
  private paid = 500

  constructor(keys: string[] = [...everyKey, ...data.dueKeys]) {
    super(keys)
    const { contactsApi } = this
    for (const [method, path] of [['GET', '/dues'], ['GET', '/dues/*'], ['PATCH', '/dues/*'], ['DELETE', '/dues/*'], ['DELETE', '/dues/*/payments/*'], ['GET', '/contacts/*/balance'], ['PATCH', '/contacts/*']] as const) {
      this.on(method, path, ({ path: own, query, headers, body }) => contactsApi.handle(method, `/api/v1${own}?${query}`, headers, body && JSON.stringify(body)))
    }
    this.on('POST', '/dues/*/settle', ({ body, headers, path }, [id]) => {
      const key = headers['idempotency-key']
      if (!key) return fail(400, 'no_key')
      const sent = JSON.stringify([path, body])
      const before = this.answers.get(key)
      if (before) return before.sent === sent ? before.answer : refused(422, 'idempotency_key_reused')
      const answer = this.settle(this.due(id!), body as unknown as DuePaymentToRecord & DuePaymentToLink)
      if (answer.status === 201) this.answers.set(key, { sent, answer })
      return answer
    })
  }

  due(id: string): Due {
    return this.contactsApi.dues.find((item) => item.id === id)!
  }

  private settle(due: Due, body: DuePaymentToRecord & DuePaymentToLink): FakeResponse {
    const left = due.remaining.amount - due.waiting.amount
    if (due.status === 'cancelled') return refused(409, 'due_cancelled')
    if (body.amount && body.amount.currency !== due.amount.currency) return refused(422, 'due_currency_mismatch', { currency: due.amount.currency })
    if (left <= 0 || (body.amount?.amount ?? 0) > left) return refused(409, 'due_over_settled', { remaining: { ...due.amount, amount: left } })
    if (body.transaction_id) return this.link(due, body, left)

    if (this.contactsApi.contacts.find((item) => item.id === due.contact.id)?.is_archived) return refused(409, 'contact_is_archived')
    const account = this.accounts.find((item) => item.id === body.account_id && !item.is_archived)
    if (!account) return invalid('account_id', 'Choose an account.')
    const isOther = account.currency !== due.amount.currency
    if (isOther !== !!body.paid) return invalid('paid', isOther ? 'Enter what moved in the account.' : 'Leave this out.')
    const amount = body.amount ?? { ...due.amount, amount: left }
    const status = body.status === 'posted' && this.needsApproval ? 'pending' : body.status
    const isIncome = due.direction === 'receivable'
    const moved = this.add(body.paid ?? amount, {
      type: isIncome ? 'income' : 'expense',
      direction: isIncome ? 'in' : 'out',
      status,
      account: { id: account.id, name: account.name, type: account.type },
      visibility: account.visibility,
      occurred_on: body.occurred_on,
      description: body.description ?? due.title,
      contact: due.contact,
      category: body.category_id ?? null,
    })
    return this.tie(due, amount, moved)
  }

  private link(due: Due, body: DuePaymentToLink, left: number): FakeResponse {
    const found = this.transactions.find((item) => item.id === body.transaction_id)
    if (!found || found.status === 'void') return invalid('transaction_id', 'Choose a transaction.')
    if (due.payments?.some((payment) => payment.transaction_id === found.id)) return refused(409, 'transaction_already_linked')
    if (!body.amount && found.amount.currency !== due.amount.currency) return invalid('amount', 'Enter what it is worth.')
    const used = this.contactsApi.dues.flatMap((item) => item.payments ?? []).reduce((sum, payment) => sum + (payment.transaction_id === found.id ? payment.amount.amount : 0), 0)
    const free = found.amount.amount - used
    if (!free || (found.amount.currency === due.amount.currency && (body.amount?.amount ?? 0) > free)) return refused(409, 'transaction_over_used', { remaining: { ...found.amount, amount: free } })
    return this.tie(due, body.amount ?? { ...due.amount, amount: Math.min(left, free) }, found)
  }

  /** Records one, as somebody would beside the page. */
  add(amount: Money, changes: Parameters<typeof transactionData.transaction>[2]): Transaction {
    const made = transactionData.transaction(this.nextOwn('txn'), amount, changes)
    this.transactions = [made, ...this.transactions]
    return made
  }

  tie(due: Due, amount: Money, { id, occurred_on: day, status }: Transaction, changes: Partial<DuePayment> = {}): FakeResponse {
    const payment = data.payment(this.nextOwn('pay'), amount, { transaction_id: id, occurred_on: day, status, created_by: { id: shell.ids.user, name: 'Omar Adel' }, ...changes })
    const now = this.contactsApi.pay(due, [...(due.payments ?? []), payment])
    return { status: 201, body: { data: now, meta: { payment_id: payment.id } } }
  }

  private nextOwn(kind: string): string {
    this.paid += 1
    return `01j${kind}${String(this.paid).padStart(20, '0')}`
  }
}
