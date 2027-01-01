import type { Due, DueDirection } from '#layers/contacts/app/types/contacts'
import type { BalanceSide, Loan, LoanInput, PeoplePage, PersonBalance } from '#layers/people_ledger/app/types/people'
import type { Capabilities, Money } from '~/types/api'
import * as shell from '../../../../tests/fixtures/data'
import { fail, ok, type FakeHandler, type FakeRequest, type FakeResponse } from '../../../../tests/support/fake-api'
import { ids as categoryIds, uncounted, categories } from '../../../categories/tests/fixtures/categories'
import { dueKeys } from '../../../contacts/tests/fixtures/contacts'
import { SettleApi } from '../../../contacts/tests/support/settle-api'
import { everyKey as beforeKeys } from '../../../transactions/tests/support/transactions-api'
import * as data from '../fixtures/people'

export const everyKey = [...beforeKeys, ...dueKeys, ...data.peopleKeys, ...data.splitKeys]
const RATES: Record<string, number> = { EGP: 1, USD: 50 }

/** The routes of /packages/contracts/openapi/people_ledger.yaml beside the dues and transactions they are made of. */
export class PeopleApi extends SettleApi {
  /** By loan, the transaction that moved the money. */
  readonly moved = new Map<string, string>([[data.ids.lent, data.ids.lentMoney]])
  /** Loans with money in an account the caller does not see. */
  readonly hiddenLoans = new Set<string>()
  private readonly onces = new Map<string, { sent: string; answer: FakeResponse }>()
  private count = 700

  constructor(keys: string[] = everyKey, language: data.Words = 'en') {
    super(keys)
    this.contactsApi.contacts = data.contacts(language)
    this.contactsApi.dues = data.dues(language)
    this.categoriesApi.categories = [...categories, ...uncounted]
    this.transactions = [...data.transactions(language), ...this.transactions]
    const sees = keys.includes('people_ledger.view')
    this.extend({
      nav: sees ? [{ key: 'people', route: '/app/people', icon: 'handshake' }] : [],
      widgets: sees ? [{ key: 'people_balances', size: 'md' }] : [],
      quick_actions: keys.includes('people_ledger.create') ? ['loan.create'] : [],
    })

    this.on('GET', '/people-balances', (request) => ok(this.peoplePage(request)))
    this.on('GET', '/dashboard', ({ query }) => ok({ widgets: query.get('keys')!.split(',').map((key) => ({ key, data: key === 'people_balances' && keys.includes('dues.view') ? this.peoplePage({ query: new URLSearchParams('limit=5') }) : null })) }))
    this.on('GET', '/loans', (request) => {
      const contact = request.query.get('filter[contact_id]')
      return ok(this.cut(this.contactsApi.dues.filter((due) => due.kind === 'loan' && (!contact || due.contact.id === contact)).map((due) => this.loanOf(due, false)), request))
    })
    this.on('POST', '/loans', this.once(({ body }) => this.lend(body as unknown as LoanInput)))
    const one = (answer: (due: Due) => FakeResponse): FakeHandler => (_request, [id]) => {
      const found = this.contactsApi.dues.find((due) => due.id === id && due.kind === 'loan')
      return found ? answer(found) : fail(404, 'not_found', {}, 'This was not found.')
    }
    this.on('GET', '/loans/*', one((due) => ok({ data: this.loanOf(due) })))
    this.on('POST', '/loans/*/cancel', this.once(one((due) => {
      if (this.hiddenLoans.has(due.id)) return fail(409, 'loan_transaction_hidden')
      if (due.settled.amount || due.waiting.amount) return fail(409, 'due_has_payments')
      const moved = this.moved.get(due.id)
      this.transactions = this.transactions.map((item) => (item.id === moved ? { ...item, status: 'void' } : item))
      return ok({ data: this.loanOf(this.put({ ...due, status: 'cancelled', remaining: { ...due.amount, amount: 0 }, can: { update: true, cancel: false, delete: false, settle: false } })) })
    })))
  }

  protected put(due: Due): Due {
    this.contactsApi.dues = this.contactsApi.dues.some((item) => item.id === due.id) ? this.contactsApi.dues.map((item) => (item.id === due.id ? due : item)) : [...this.contactsApi.dues, due]
    return due
  }

  private lend(input: LoanInput): FakeResponse {
    const contact = this.contactsApi.contacts.find((item) => item.id === input.contact_id)
    if (!contact) return fail(422, 'validation_failed', { fields: { contact_id: ['This contact was not found.'] } })
    if (this.needsApproval && input.account_id) return fail(409, 'loan_needs_approval')
    const isLent = input.direction === 'lent'
    const due: Due = { ...data.dues('en')[0]!, id: this.ownId('lon'), contact: { id: contact.id, name: contact.name }, direction: isLent ? 'receivable' : 'payable', title: isLent ? 'Money lent' : 'Money borrowed', amount: input.amount, settled: { ...input.amount, amount: 0 }, remaining: input.amount, waiting: { ...input.amount, amount: 0 }, status: 'open', due_on: input.due_on ?? null, notes: input.notes ?? null, payments: [], can: { update: true, cancel: true, delete: !input.account_id, settle: true } }
    this.put(due)
    if (input.account_id) {
      const account = this.accounts.find((item) => item.id === input.account_id)!
      this.moved.set(due.id, this.add(input.amount, { type: isLent ? 'expense' : 'income', direction: isLent ? 'out' : 'in', account: { id: account.id, name: account.name, type: account.type }, visibility: account.visibility, occurred_on: input.occurred_on, description: due.title, contact: due.contact, in_use_by: { module: 'people_ledger', message: 'This transaction belongs to a loan.' }, can: data.held, category: isLent ? categoryIds.lent : categoryIds.borrowed }).id)
    }
    return { status: 201, body: { data: this.loanOf(due) } }
  }

  loanOf(due: Due, isWhole = true): Loan {
    const transaction = this.transactions.find((item) => item.id === this.moved.get(due.id))
    const isHidden = this.hiddenLoans.has(due.id)
    const { payments, ...rest } = due
    return {
      id: due.id,
      direction: due.direction === 'receivable' ? 'lent' : 'borrowed',
      due: isWhole ? { ...rest, payments: payments ?? [] } : rest,
      transaction: isHidden
        ? { is_hidden: true, transaction_id: null, account: null, amount: null, occurred_on: null, status: null }
        : transaction
          ? { is_hidden: false, transaction_id: transaction.id, account: transaction.account, amount: transaction.amount, occurred_on: transaction.occurred_on, status: transaction.status as 'posted' | 'void' }
          : null,
      can: { cancel: !isHidden && !due.settled.amount && !due.waiting.amount && due.status !== 'cancelled' && this.capabilities[shell.ids.personal]!.permissions.includes('people_ledger.delete') },
    }
  }

  private peoplePage(request: Pick<FakeRequest, 'query'>): PeoplePage {
    const open = this.contactsApi.dues.filter((due) => ['open', 'partial'].includes(due.status))
    const people = new Map(open.map((due) => [due.contact.id, due.contact]))
    const worth = (balance: PersonBalance): number => (balance.receivable?.remaining_in_base.amount ?? 0) + (balance.payable?.remaining_in_base.amount ?? 0)
    const all = [...people.values()].map((contact): PersonBalance => ({ contact, receivable: this.sideOf(open, contact.id, 'receivable'), payable: this.sideOf(open, contact.id, 'payable') })).sort((a, b) => worth(b) - worth(a))
    const total = (direction: DueDirection) => {
      const own = open.filter((due) => due.direction === direction)
      return { amount: this.inOwn(own.map((due) => due.amount)), remaining: this.inOwn(own.map((due) => due.remaining)) }
    }
    const page = this.cut(all, request)
    return { data: page.data, meta: { ...page.meta, totals: { receivable: total('receivable'), payable: total('payable'), ...this.convertedOf(open) } } }
  }

  private sideOf(open: Due[], contact: string, direction: DueDirection): BalanceSide | null {
    const day = (due: Due) => due.due_on ?? '9999'
    const own = open.filter((due) => due.contact.id === contact && due.direction === direction).sort((a, b) => (day(a) < day(b) ? -1 : day(a) > day(b) ? 1 : 0))
    if (!own.length) return null
    const sum = (currency: string, of: (due: Due) => Money): Money => ({ currency, amount: own.filter((due) => due.amount.currency === currency).reduce((total, due) => total + of(due).amount, 0) })
    return {
      remaining_in_base: this.inOwn(own.map((due) => due.remaining)),
      ...this.convertedOf(own),
      amounts: [...new Set(own.map((due) => due.amount.currency))].sort().map((currency) => ({ amount: sum(currency, (due) => due.amount), settled: sum(currency, (due) => due.settled), remaining: sum(currency, (due) => due.remaining) })),
      due_on: own[0]!.due_on,
      is_overdue: own.some((due) => due.is_overdue),
      count: own.length,
      dues: own.slice(0, 5).map(({ id, kind, title, amount, settled, remaining, due_on, is_overdue }) => ({ id, kind, title, amount, settled, remaining, due_on, is_overdue })),
    }
  }

  private inOwn(amounts: Money[]): Money {
    return data.egp(amounts.reduce((sum, { amount, currency }) => sum + amount * (RATES[currency] ?? 0), 0))
  }

  private convertedOf(dues: Due[]) {
    const codes = [...new Set(dues.map((due) => due.amount.currency))].sort()
    return { is_converted: codes.some((code) => code !== 'EGP' && code in RATES), unconverted_currencies: codes.filter((code) => !(code in RATES)) }
  }

  protected cut<T>(all: T[], { query }: Pick<FakeRequest, 'query'>): { data: T[]; meta: { next_cursor: string | null } } {
    const at = Number(query.get('cursor') ?? 0)
    const limit = Number(query.get('limit') ?? 25)
    return { data: all.slice(at, at + limit), meta: { next_cursor: at + limit < all.length ? String(at + limit) : null } }
  }

  /** The answer to an Idempotency-Key is kept, as the API does. */
  protected once(answer: FakeHandler): FakeHandler {
    return (request, params) => {
      const key = request.headers['idempotency-key']
      if (!key) return fail(400, 'no_key')
      const sent = JSON.stringify([request.path, request.body])
      const before = this.onces.get(key)
      if (before) return before.sent === sent ? before.answer : fail(422, 'idempotency_key_reused')
      const now = answer(request, params)
      if ((now.status ?? 200) < 400) this.onces.set(key, { sent, answer: now })
      return now
    }
  }

  protected ownId(kind: string): string {
    this.count += 1
    return `01j${kind}${String(this.count).padStart(20, '0')}`
  }

  /** What the capabilities of both workspaces have beside what they had. */
  extend(more: Partial<Pick<Capabilities, 'nav' | 'widgets' | 'quick_actions'>>): void {
    for (const workspace of [shell.ids.personal, shell.ids.shop]) {
      const before = this.capabilities[workspace]!
      this.capabilities[workspace] = { ...before, nav: [...before.nav, ...(more.nav ?? [])], widgets: [...before.widgets, ...(more.widgets ?? [])], quick_actions: [...before.quick_actions, ...(more.quick_actions ?? [])] }
    }
  }
}

/** A member who may only look: `can` says nothing may be done. */
export function viewer(): PeopleApi {
  const api = new PeopleApi(['accounts.view', 'categories.view', 'transactions.view', 'contacts.view', 'dues.view', 'people_ledger.view', 'shared_expenses.view'])
  api.contactsApi.dues = api.contactsApi.dues.map((due) => ({ ...due, can: { update: false, cancel: false, delete: false, settle: false } }))
  return api
}
