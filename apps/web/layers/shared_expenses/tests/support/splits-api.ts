import type { Due } from '#layers/contacts/app/types/contacts'
import type { SharedExpense, ShareInput, SplitChanges, SplitInput, SplitMethod } from '#layers/shared_expenses/app/types/splits'
import type { Transaction } from '#layers/transactions/app/types/transactions'
import { fail, noContent, ok, type FakeHandler, type FakeResponse } from '../../../../tests/support/fake-api'
import * as people from '../../../people_ledger/tests/fixtures/people'
import { everyKey, PeopleApi } from '../../../people_ledger/tests/support/people-api'
import { accountOf, canOf, categoryOf } from '../../../transactions/tests/fixtures/transactions'
import { divideAmount } from '../../app/utils/division'

export { everyKey }
/** A split as it is kept: what each owes stands in the dues. */
export interface KeptSplit {
  id: string
  title: string
  method: SplitMethod
  category: string | null
  transaction: string
  shares: { contact: string | null; amount: number; percent: string | null; due: string | null }[]
  group?: string | null
  dueOn?: string | null
}
const invalid = (field: string, message: string): FakeResponse => fail(422, 'validation_failed', { fields: { [field]: [message] } })

/** The routes of /packages/contracts/openapi/shared_expenses.yaml beside the dues and transactions they are made of. */
export class SplitsApi extends PeopleApi {
  splits: KeptSplit[]

  constructor(keys: string[] = everyKey, language: people.Words = 'en') {
    super(keys, language)
    const { ids } = people
    this.splits = [{ id: ids.dinner, title: people.words[language].dinner, method: 'equal', category: this.transactions.find((item) => item.id === ids.dinnerMoney)!.lines[0]!.category!.id, transaction: ids.dinnerMoney, shares: [{ contact: null, amount: 45_000, percent: null, due: null }, { contact: ids.sara, amount: 45_000, percent: null, due: ids.saraPart }, { contact: ids.youssef, amount: 45_000, percent: null, due: ids.youssefPart }] }]
    this.extend({
      nav: keys.includes('shared_expenses.view') ? [{ key: 'shared_expenses', route: '/app/shared-expenses', icon: 'split' }] : [],
      quick_actions: keys.includes('shared_expenses.create') ? ['shared_expense.create'] : [],
    })
    this.on('GET', '/shared-expenses', (request) => {
      const get = (name: string) => request.query.get(`filter[${name}]`)
      const all = this.splits.map((split) => this.splitOf(split, keys)).filter((split) => (!get('status') || split.status === get('status')) && (!get('transaction_id') || split.transaction.id === get('transaction_id')))
      return ok(this.cut(all, request))
    })
    this.on('POST', '/shared-expenses', this.once(({ body }) => {
      const input = body as unknown as SplitInput
      const found = input.transaction_id ? this.transactions.find((item) => item.id === input.transaction_id) : null
      if (this.needsApproval && !found) return fail(409, 'split_needs_approval')
      if (found?.in_use_by) return fail(409, 'expense_already_split')
      const total = found?.amount ?? input.amount!
      const parts = this.partsOf(input, total.amount)
      if (!Array.isArray(parts)) return parts
      const account = this.accounts.find((item) => item.id === input.account_id)
      const expense: Transaction = found ?? this.add(total, { account: accountOf(account!.id), visibility: account!.visibility, occurred_on: input.occurred_on, description: input.title, category: input.category_id ?? null })
      const split: KeptSplit = { id: this.ownId('spl'), title: input.title, method: input.split_method, category: input.category_id === undefined ? (expense.lines[0]!.category?.id ?? null) : input.category_id, transaction: expense.id, shares: [] }
      this.transactions = this.transactions.map((item) => (item.id === expense.id ? { ...item, in_use_by: { module: 'shared_expenses', message: 'This expense is shared with others.' }, can: people.held } : item))
      this.splits = [{ ...split, shares: this.sharesOf(split, input.shares, parts, total.currency) }, ...this.splits]
      return { status: 201, body: { data: this.splitOf(this.splits[0]!, keys) } }
    }))
    const one = (answer: (split: KeptSplit, request: Parameters<FakeHandler>[0]) => FakeResponse): FakeHandler => (request, [id]) => {
      const found = this.splits.find((split) => split.id === id)
      return found ? answer(found, request) : fail(404, 'not_found', {}, 'This was not found.')
    }
    this.on('GET', '/shared-expenses/*', one((split) => ok({ data: this.splitOf(split, keys) })))
    this.on('PATCH', '/shared-expenses/*', one((split, { body }) => {
      const input = body as unknown as SplitChanges
      let next: KeptSplit = { ...split, title: input.title ?? split.title, category: input.category_id === undefined ? split.category : input.category_id, method: input.split_method ?? split.method }
      if (input.shares) {
        const { amount: total } = this.transactions.find((item) => item.id === split.transaction)!
        const gone = split.shares.find((share) => share.due && !input.shares!.some((one) => one.contact_id === share.contact) && this.due(share.due).settled.amount)
        if (gone) return fail(409, 'due_has_payments', { contact_id: gone.contact })
        const parts = this.partsOf(input as SplitInput, total.amount)
        if (!Array.isArray(parts)) return parts
        next = { ...next, shares: this.sharesOf(next, input.shares, parts, total.currency) }
      }
      this.splits = this.splits.map((item) => (item.id === split.id ? next : item))
      return ok({ data: this.splitOf(next, keys) })
    }))
    this.on('DELETE', '/shared-expenses/*', one((split, { query }) => {
      if (split.shares.some((share) => share.due && this.due(share.due).settled.amount)) return fail(409, 'due_has_payments', { contact_id: split.shares[1]!.contact })
      const isGone = query.get('cancel_transaction') === 'true'
      this.splits = this.splits.filter((item) => item !== split)
      this.contactsApi.dues = this.contactsApi.dues.filter((due) => due.origin?.id !== split.id)
      this.transactions = this.transactions.map((item) => (item.id === split.transaction ? { ...item, in_use_by: null, status: isGone ? 'void' : 'posted', can: canOf(isGone ? 'void' : 'posted') } : item))
      return noContent()
    }))
  }

  private partsOf({ split_method: method, shares }: Pick<SplitInput, 'split_method' | 'shares'>, total: number): number[] | FakeResponse {
    if (!shares.some((share) => share.contact_id)) return invalid('shares', 'Add at least one person to share with.')
    if (method === 'equal') return divideAmount(total, shares.map(() => 1))
    if (method === 'percent') {
      const weights = shares.map((share) => Math.round(Number(share.percent) * 100))
      return weights.reduce((sum, weight) => sum + weight, 0) === 10_000 ? divideAmount(total, weights) : invalid('shares', 'The percentages have to add up to 100.')
    }
    const parts = shares.map((share) => share.amount!.amount)
    return parts.reduce((sum, part) => sum + part, 0) === total ? parts : invalid('shares', 'The parts have to add up to the amount of the expense.')
  }

  private sharesOf(split: KeptSplit, shares: ShareInput[], parts: number[], currency: string): KeptSplit['shares'] {
    return shares.map((share, at) => {
      const amount = { amount: parts[at]!, currency }
      const contact = share.contact_id
      if (!contact) return { contact, amount: amount.amount, percent: share.percent ?? null, due: null }
      const before = this.contactsApi.dues.find((due) => due.origin?.id === split.id && due.contact.id === contact)
      const settled = { ...amount, amount: before?.settled.amount ?? 0 }
      const due: Due = { ...(before ?? people.dues('en')[1]!), id: before?.id ?? this.ownId('due'), contact: { id: contact, name: this.contactsApi.contacts.find((item) => item.id === contact)!.name }, title: split.title, amount, settled, waiting: { ...amount, amount: 0 }, remaining: { ...amount, amount: amount.amount - settled.amount }, origin: { type: 'shared_expense', id: split.id } }
      return { contact, amount: amount.amount, percent: share.percent ?? null, due: this.put(due).id }
    })
  }

  splitOf(split: KeptSplit, keys: string[] = everyKey): SharedExpense {
    const { id, account, occurred_on, description, amount: total } = this.transactions.find((item) => item.id === split.transaction)!
    const inIt = (amount: number) => ({ amount, currency: total.currency })
    const shares = split.shares.map((share): SharedExpense['shares'][number] => {
      const due = share.due ? this.due(share.due) : null
      return {
        contact: due ? due.contact : null,
        amount: inIt(share.amount),
        percent: split.method === 'percent' ? share.percent : null,
        due: due && { id: due.id, status: due.status as 'open', settled: due.settled, waiting: due.waiting, remaining: due.remaining, is_overdue: due.is_overdue },
      }
    })
    const own = shares.filter((share) => !share.contact).reduce((sum, share) => sum + share.amount.amount, 0)
    const left = shares.reduce((sum, share) => sum + (share.due?.remaining.amount ?? 0), 0)
    const isPaid = shares.some((share) => share.due && share.due.settled.amount + share.due.waiting.amount)
    const [update, remove] = [keys.includes('shared_expenses.update'), keys.includes('shared_expenses.delete')]
    return {
      id: split.id,
      title: split.title,
      group_label: split.group ?? null,
      split_method: split.method,
      category: categoryOf(split.category),
      due_on: split.dueOn ?? null,
      total,
      own_part: inIt(own),
      others_part: inIt(total.amount - own),
      still_owed: inIt(left),
      status: left ? 'open' : 'settled',
      transaction: { id, account, occurred_on, description },
      shares,
      created_at: '2026-12-19T20:00:00Z',
      can: { update, delete: remove && !isPaid, cancel_transaction: remove && !isPaid && keys.includes('transactions.delete') },
    }
  }
}
