import type { Money } from '~/types/api'
import type { Attachment } from '#layers/attachments/app/types/attachments'
import type { BulkInput, EntryInput, EntryLineInput, Transaction, TransactionTemplate, TransactionTotals } from '#layers/transactions/app/types/transactions'
import * as shell from '../../../../tests/fixtures/data'
import { fail, noContent, ok, type FakeHandler, type FakeRequest, type FakeResponse } from '../../../../tests/support/fake-api'
import { allKeys as accountKeys } from '../../../accounts/tests/fixtures/accounts'
import { AccountsApi } from '../../../accounts/tests/support/accounts-api'
import { attachment } from '../../../attachments/tests/fixtures/attachments'
import { nameKey } from '../../../categories/app/utils/names'
import { allKeys as categoryKeys } from '../../../categories/tests/fixtures/categories'
import { CategoriesApi } from '../../../categories/tests/support/categories-api'
import { contactKeys, fileKeys } from '../../../contacts/tests/fixtures/contacts'
import { ContactsApi } from '../../../contacts/tests/support/contacts-api'
import * as data from '../fixtures/transactions'

const RATES: Record<string, number> = { EGP: 1, USD: 50, KWD: 16 }
export const everyKey = [...data.allKeys, ...accountKeys, ...categoryKeys, ...contactKeys, ...fileKeys]

/**
 * The routes of /packages/contracts/openapi/transactions.yaml over lists in memory, beside those of the accounts, categories,
 * contacts and rates: enough of the rules for the screens. An answer to an Idempotency-Key is kept, as the API does.
 */
export class TransactionsApi extends AccountsApi {
  transactions: Transaction[] = data.transactions
  templates: TransactionTemplate[] = data.templates
  /** A rule of the workspace: nothing is recorded without somebody's approval. */
  needsApproval = false
  readonly kept = new Map<string, { sent: string; answer: FakeResponse }>()
  readonly categoriesApi = new CategoriesApi([])
  readonly contactsApi = new ContactsApi([])
  private made = 100

  constructor(keys: string[] = everyKey) {
    super(keys)
    for (const workspace of [shell.ids.personal, shell.ids.shop]) {
      const before = this.capabilities[workspace]!
      const [sees, adds] = [keys.includes('transactions.view'), keys.includes('transactions.create')]
      this.capabilities[workspace] = {
        ...before,
        nav: [...before.nav, ...(sees ? [{ key: 'transactions', route: '/app/transactions', icon: 'arrow-left-right' }] : [])],
        widgets: [...before.widgets, ...(sees ? [{ key: 'recent_transactions', size: 'lg' }] : [])],
        quick_actions: adds ? ['transaction.expense', 'transaction.income', 'transaction.transfer'] : [],
      }
    }
    const pass = (method: string, path: string, to: () => CategoriesApi | ContactsApi) =>
      this.on(method, path, ({ path: own, query, headers, body }) => to().handle(method, `/api/v1${own}?${query}`, headers, body && JSON.stringify(body)))
    for (const [method, path] of [['GET', '/categories'], ['POST', '/categories'], ['GET', '/tags'], ['POST', '/tags']] as const) pass(method, path, () => this.categoriesApi)
    for (const [method, path] of [['GET', '/contacts'], ['POST', '/contacts'], ['GET', '/contacts/*']] as const) pass(method, path, () => this.contactsApi)
    this.on('GET', '/tags/*', (_request, [id]) => {
      const found = this.categoriesApi.tags.find((tag) => tag.id === id)
      return found ? ok({ data: found }) : fail(404, 'not_found')
    })

    const page = <T>(all: T[], { query }: FakeRequest) => {
      const at = Number(query.get('cursor') ?? 0)
      const limit = Number(query.get('limit') ?? 25)
      return { data: all.slice(at, at + limit), next_cursor: at + limit < all.length ? String(at + limit) : null }
    }
    const once = (answer: FakeHandler): FakeHandler => (request, params) => {
      const key = request.headers['idempotency-key']
      if (!key) return fail(400, 'no_key')
      const sent = JSON.stringify([request.path, request.body])
      const before = this.kept.get(key)
      if (before) return before.sent === sent ? before.answer : fail(422, 'idempotency_key_reused')
      const now = answer(request, params)
      // One the API refused can be sent again.
      if ((now.status ?? 200) < 400 || now.status! >= 500) this.kept.set(key, { sent, answer: now })
      return now
    }

    this.on('GET', '/transactions', (request) => {
      const all = this.matching(request)
      const { data: rows, next_cursor } = page(all, request)
      return ok({ data: rows, meta: { next_cursor, totals: this.totalsOf(all) } })
    })
    this.on('POST', '/transactions', once(({ body }) => this.record(body as EntryInput)))
    this.on('POST', '/transactions/transfer', once(({ body }) => this.record({ ...(body as EntryInput), type: 'transfer' })))
    this.on('POST', '/transactions/bulk', once(({ body }) => this.bulk(body as unknown as BulkInput)))
    const one = (answer: (found: Transaction, body: Record<string, unknown>) => FakeResponse): FakeHandler => ({ body }, [id]) => {
      const found = this.transactions.find((item) => item.id === id)
      return found ? answer(found, body ?? {}) : fail(404, 'not_found', {}, 'This was not found.')
    }
    this.on('GET', '/transactions/*', one((found) => ok({ data: found })))
    this.on('PATCH', '/transactions/*', one((found, body) => ok({ data: this.put(found, this.fieldsOf(body as EntryInput, found)) })))
    this.on('DELETE', '/transactions/*', one((found) => {
      if (found.status !== 'draft') return fail(409, 'transaction_not_a_draft', { status: found.status, use: 'void' })
      this.transactions = this.transactions.filter((item) => item.id !== found.id)
      return noContent()
    }))
    this.on('POST', '/transactions/*/post', once(one((found) => (['draft', 'pending'].includes(found.status) ? ok({ data: this.setStatus(found, this.needsApproval ? 'pending' : 'posted') }) : fail(409, 'transaction_wrong_status', { status: found.status })))))
    this.on('POST', '/transactions/*/submit', once(one((found) => (found.status === 'draft' ? ok({ data: this.setStatus(found, 'pending') }) : fail(409, 'transaction_wrong_status', { status: found.status })))))
    this.on('POST', '/transactions/*/void', once(one((found, body) => (['posted', 'pending'].includes(found.status) ? ok({ data: this.setStatus(found, 'void', String(body.reason)) }) : fail(409, 'transaction_is_void')))))

    this.on('GET', '/templates', (request) => {
      const { data: rows, next_cursor } = page([...this.templates].sort((a, b) => a.sort - b.sort), request)
      return ok({ data: rows, meta: { next_cursor } })
    })
    this.on('POST', '/templates', ({ body }) => {
      const input = body as unknown as TransactionTemplate
      const created = data.template(this.makeId(), input.name, input.payload, { is_shared: input.is_shared, is_favorite: input.is_favorite, sort: this.made })
      this.templates = [...this.templates, created]
      return { status: 201, body: { data: created } }
    })
    const of = (answer: (found: TransactionTemplate, body: Record<string, unknown>) => FakeResponse): FakeHandler => ({ body }, [id]) => {
      const found = this.templates.find((item) => item.id === id)
      return found ? answer(found, body ?? {}) : fail(404, 'not_found')
    }
    this.on('GET', '/templates/*', of((found) => ok({ data: found })))
    this.on('PATCH', '/templates/*', of((found, body) => {
      const next = { ...found, ...body }
      this.templates = this.templates.map((item) => (item.id === found.id ? next : item))
      return ok({ data: next })
    }))
    this.on('DELETE', '/templates/*', of((found) => {
      this.templates = this.templates.filter((item) => item !== found)
      return noContent()
    }))
    this.on('POST', '/templates/*/use', once(of((found, body) => this.record({ ...found.payload, ...body, type: found.payload.type } as EntryInput, 'template'))))

    this.on('POST', '/attachments', ({ body }) => {
      const file = body?.file as { name: string; type: string; size: number }
      const added = attachment(this.makeId(), file.name, { attachable_type: 'transaction', attachable_id: String(body?.attachable_id), mime: file.type as Attachment['mime'], size: file.size } as Partial<Attachment>)
      this.transactions = this.transactions.map((item) => (item.id === added.attachable_id ? { ...item, attachments: [...item.attachments, added] } : item))
      return { status: 201, body: { data: added } }
    })
  }

  private makeId(): string {
    this.made += 1
    return `01jnew${String(this.made).padStart(20, '0')}`
  }

  private put(found: Transaction, changes: Partial<Transaction>): Transaction {
    const next = { ...found, ...changes }
    this.transactions = this.transactions.map((item) => (item.id === found.id ? next : item))
    return next
  }

  /** Both sides of a transfer have one status. */
  private setStatus(found: Transaction, status: Transaction['status'], reason: string | null = null): Transaction {
    const changes = { status, can: data.canOf(status), ...(reason ? { void_reason: reason, voided_at: '2026-12-22T09:00:00Z' } : {}) }
    const other = this.transactions.find((item) => item.id === found.counterpart?.transaction_id)
    if (other) this.put(other, changes)
    return this.put(found, changes)
  }

  private fieldsOf(input: EntryInput, found?: Transaction): Partial<Transaction> {
    const accountId = input.account_id ?? input.from_account_id
    const amount = input.amount ?? found?.amount ?? data.egp(0)
    const parts = (input.lines ?? found?.lines.map((item): EntryLineInput => ({ id: item.id, category_id: item.category?.id ?? null, note: item.note, amount: item.amount })) ?? [{}]) as EntryLineInput[]
    const lines = parts.map((part) => {
      const own = part.id ? found?.lines.find((item) => item.id === part.id) : null
      return data.line(own?.id ?? this.makeId(), part.category_id === undefined ? (own?.category?.id ?? null) : part.category_id, parts.length === 1 ? amount : part.amount!, { base_amount: this.inBase(parts.length === 1 ? amount : part.amount!), note: part.note === undefined ? (own?.note ?? null) : part.note, project_id: part.project_id === undefined ? (own?.project_id ?? null) : part.project_id, cost_center_id: part.cost_center_id === undefined ? (own?.cost_center_id ?? null) : part.cost_center_id, department_id: part.department_id === undefined ? (own?.department_id ?? null) : part.department_id })
    })
    const type = input.type ?? found?.type ?? 'expense'
    return {
      type,
      direction: type === 'income' ? 'in' : 'out',
      amount,
      base_amount: this.inBase(amount),
      ...(accountId ? { account: this.accountOf(accountId), visibility: this.accounts.find((item) => item.id === accountId)!.visibility } : {}),
      ...(input.occurred_on ? { occurred_on: input.occurred_on } : {}),
      ...(input.description !== undefined ? { description: input.description } : {}),
      ...(input.contact_id !== undefined ? { contact: input.contact_id ? { id: input.contact_id, name: this.contactsApi.contacts.find((item) => item.id === input.contact_id)?.name ?? '' } : null } : {}),
      ...(input.tag_ids ? { tags: input.tag_ids.map((id) => ({ id, name: this.categoriesApi.tags.find((tag) => tag.id === id)?.name ?? '' })) } : {}),
      ...(input.branch_id !== undefined ? { branch_id: input.branch_id } : {}),
      ...(input.fx_typed !== undefined ? { fx_typed: input.fx_typed } : {}),
      lines,
    }
  }

  private record(input: EntryInput, source: Transaction['source'] = 'manual'): FakeResponse {
    if (!input.amount) return fail(422, 'validation_failed', { fields: { amount: ['Enter the amount.'] } })
    const wanted = input.status ?? 'posted'
    const status = wanted === 'posted' && this.needsApproval ? 'pending' : wanted
    const fields = this.fieldsOf(input)
    const made = data.transaction(this.makeId(), input.amount, { ...fields, status, source, can: data.canOf(status) })
    const added = [made]
    if (made.type === 'transfer') {
      const arrived = input.received ?? input.amount
      const other = { ...made, id: this.makeId(), direction: 'in' as const, amount: arrived, account: this.accountOf(input.to_account_id!), counterpart: { is_hidden: false, transaction_id: made.id, account: made.account, amount: made.amount } }
      made.counterpart = { is_hidden: false, transaction_id: other.id, account: other.account, amount: arrived }
      added.push(other)
    }
    this.transactions = [...added, ...this.transactions].sort((a, b) => (a.occurred_on < b.occurred_on ? 1 : a.occurred_on > b.occurred_on ? -1 : 0))
    return { status: 201, body: { data: made } }
  }

  private bulk({ ids, action, category_id: category, contact_id: contact, tag_ids: tags = [], reason }: BulkInput): FakeResponse {
    const errors: Record<string, { code: string; message: string }> = {}
    const refuse = (id: string, code: string) => (errors[id] = { code, message: `API message for ${code}` })
    const chosen = ids.map((id) => this.transactions.find((item) => item.id === id))
    chosen.forEach((item, at) => {
      if (!item) refuse(ids[at]!, 'not_found')
      else if (item.status === 'void') refuse(item.id, 'transaction_is_void')
      else if (action === 'set_category' && item.type === 'transfer') refuse(item.id, 'transfer_has_no_category')
      else if (action === 'set_category' && item.lines.length > 1) refuse(item.id, 'transaction_is_split')
      else if (action === 'post' && item.status === 'posted') refuse(item.id, 'transaction_wrong_status')
      else if (action === 'delete' && item.status !== 'draft') refuse(item.id, 'transaction_not_a_draft')
    })
    if (Object.keys(errors).length) return fail(422, 'bulk_refused', { errors }, 'Nothing was changed.')
    for (const item of chosen as Transaction[]) {
      if (action === 'set_category') this.put(item, { lines: item.lines.map((line) => ({ ...line, category: data.categoryOf(category ?? null) })) })
      else if (action === 'set_contact') this.put(item, this.fieldsOf({ contact_id: contact ?? null }, item))
      else if (action === 'add_tags') this.put(item, this.fieldsOf({ tag_ids: [...new Set([...item.tags.map((tag) => tag.id), ...tags])] }, item))
      else if (action === 'remove_tags') this.put(item, { tags: item.tags.filter((tag) => !tags.includes(tag.id)) })
      else if (action === 'post') this.setStatus(item, this.needsApproval ? 'pending' : 'posted')
      else if (action === 'void') this.setStatus(item, 'void', reason)
      else this.transactions = this.transactions.filter((other) => other.id !== item.id)
    }
    return ok({ data: { action, ids: [...new Set(ids)] } })
  }

  private accountOf(id: string) {
    const found = this.accounts.find((item) => item.id === id)!
    return { id: found.id, name: found.name, type: found.type }
  }

  private inBase({ amount, currency }: Money): Money {
    return data.egp(Math.round(amount * (RATES[currency] ?? 1)))
  }

  private matching({ query }: FakeRequest): Transaction[] {
    const get = (name: string) => query.get(`filter[${name}]`)
    const search = nameKey(get('search') ?? '')
    const inside = (id: string | null) => this.categoriesApi.categories.filter((item) => item.id === id || item.parent_id === id).map((item) => item.id)
    const tests: [string | null, (item: Transaction, value: string) => boolean][] = [
      [get('account_id'), (item, value) => item.account.id === value],
      [get('type'), (item, value) => item.type === value],
      [get('direction'), (item, value) => item.direction === value],
      [get('category_id'), (item, value) => item.lines.some((line) => line.category && inside(value).includes(line.category.id))],
      [get('uncategorised'), (item, value) => value !== 'true' || item.lines.some((line) => !line.category)],
      [get('tag_id'), (item, value) => item.tags.some((tag) => tag.id === value)],
      [get('contact_id'), (item, value) => item.contact?.id === value],
      [get('project_id'), (item, value) => item.lines.some((line) => line.project_id === value)],
      [get('cost_center_id'), (item, value) => item.lines.some((line) => line.cost_center_id === value)],
      [get('branch_id'), (item, value) => item.branch_id === value],
      [get('department_id'), (item, value) => item.lines.some((line) => line.department_id === value)],
      [query.get('filter[occurred_on][from]'), (item, value) => item.occurred_on >= value],
      [query.get('filter[occurred_on][to]'), (item, value) => item.occurred_on <= value],
      [query.get('filter[amount][currency]'), (item, value) => item.amount.currency === value],
      [query.get('filter[amount][from]'), (item, value) => item.amount.amount >= Number(value)],
      [query.get('filter[amount][to]'), (item, value) => item.amount.amount <= Number(value)],
      [search, (item, value) => nameKey([item.description, ...item.lines.map((line) => line.note)].join(' ')).includes(value)],
    ]
    const status = get('status')?.split(',')
    return this.transactions.filter((item) => (status ? status.includes(item.status) : item.status !== 'void') && tests.every(([value, fits]) => !value || fits(item, value)))
  }

  private totalsOf(transactions: Transaction[]): TransactionTotals {
    const sum = (type: string) => transactions.filter((item) => item.type === type && item.status === 'posted').reduce((total, item) => total + this.inBase(item.amount).amount, 0)
    const [income, expense] = [sum('income'), sum('expense')]
    return { income: data.egp(income), expense: data.egp(expense), net: data.egp(income - expense) }
  }
}

/** A member who may only look: the API answers `can` with nothing. */
export function viewer(): TransactionsApi {
  const api = new TransactionsApi(['transactions.view', 'accounts.view', 'categories.view', 'contacts.view', 'attachments.view'])
  api.transactions = data.transactions.map((item) => ({ ...item, can: data.nothing }))
  api.templates = data.templates.filter((item) => item.is_shared).map((item) => ({ ...item, can: { update: false, share: false, delete: false } }))
  return api
}
