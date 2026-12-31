import type { Money } from '~/types/api'
import type { Attachment } from '#layers/attachments/app/types/attachments'
import type { Contact, ContactOpenBalance, Due, DueDirection, DuePayment } from '#layers/contacts/app/types/contacts'
import * as shell from '../../../../tests/fixtures/data'
import { FakeApi, fail, noContent, ok, type FakeRequest } from '../../../../tests/support/fake-api'
import { attachment } from '../../../attachments/tests/fixtures/attachments'
import { nameKey } from '../../../categories/app/utils/names'
import { currenciesIn } from '../../../currency/tests/fixtures/currency'
import * as data from '../fixtures/contacts'

const PAGE = 25

/** The routes of /packages/contracts/openapi/contacts.yaml over lists in memory: enough of the rules for the screens. */
export class ContactsApi extends FakeApi {
  contacts: Contact[] = data.contacts
  dues: Due[] = data.dues
  /** One of each currency in the workspace's own. The others have no rate. */
  rates: Record<string, number> = { EGP: 1, USD: 50 }
  /** Answers by Idempotency-Key, as the API keeps them. */
  readonly kept = new Map<string, ReturnType<typeof ok>>()
  private count = 100

  constructor(keys: string[] = data.allKeys) {
    super()
    this.grant(keys)
    const page = <T>(all: T[], { query }: FakeRequest) => {
      const at = Number(query.get('cursor') ?? 0)
      const limit = Number(query.get('limit') ?? PAGE)
      return { data: all.slice(at, at + limit), next_cursor: at + limit < all.length ? String(at + limit) : null }
    }

    this.on('GET', '/currencies', ({ headers }) => ok({ data: currenciesIn(headers['accept-language'] ?? 'en') }))

    this.on('GET', '/contacts', (request) => {
      const search = nameKey(request.query.get('filter[search]') ?? '')
      const role = request.query.get('filter[role]') as 'client' | null
      const archived = request.query.get('filter[is_archived]')
      const found = this.contacts.filter(
        (item) => (!search || [item.name, item.email, item.phone].some((text) => nameKey(text ?? '').includes(search))) && (!role || item[`is_${role}`]) && (!archived || String(item.is_archived) === archived),
      )
      const { data: rows, next_cursor } = page(found, request)
      return ok({ data: rows.map((item) => this.contactOf(item)), meta: { next_cursor } })
    })
    this.on('POST', '/contacts', ({ body }) => {
      const created = data.contact(this.nextId(), String(body?.name), body as Partial<Contact>)
      this.contacts = [...this.contacts, created]
      return { status: 201, body: { data: this.contactOf(created) } }
    })
    this.on('GET', '/contacts/*', (_request, [id]) => {
      const found = this.contacts.find((item) => item.id === id)
      return found ? ok({ data: this.contactOf(found) }) : fail(404, 'not_found')
    })
    this.on('PATCH', '/contacts/*', ({ body }, [id]) => {
      this.contacts = this.contacts.map((item) => (item.id === id ? { ...item, ...body } : item))
      const found = this.contacts.find((item) => item.id === id)
      return found ? ok({ data: this.contactOf(found) }) : fail(404, 'not_found')
    })
    this.on('DELETE', '/contacts/*', (_request, [id]) => {
      if (this.dues.some((item) => item.contact.id === id)) return fail(409, 'contact_in_use')
      this.contacts = this.contacts.filter((item) => item.id !== id)
      return noContent()
    })
    this.on('GET', '/contacts/*/balance', (_request, [id]) => {
      const open = this.balanceOf(id!)
      const [receivable, payable] = [this.inBase(open.receivable), this.inBase(open.payable)]
      const all = [...open.receivable, ...open.payable]
      return ok({ data: { contact_id: id, ...open, in_base: { receivable, payable, net: data.egp(receivable.amount - payable.amount), ...this.conversion(all) } } })
    })

    this.on('GET', '/dues', (request) => {
      const { query } = request
      const get = (name: string) => query.get(`filter[${name}]`)
      const [from, to] = [query.get('filter[due_on][from]'), query.get('filter[due_on][to]')]
      const found = this.dues.filter(
        (item) =>
          (!get('contact_id') || item.contact.id === get('contact_id')) &&
          (!get('direction') || item.direction === get('direction')) &&
          (!get('kind') || item.kind === get('kind')) &&
          (!get('status') || get('status')!.split(',').includes(item.status)) &&
          (!get('overdue') || String(item.is_overdue) === get('overdue')) &&
          (!from || (item.due_on ?? '') >= from) &&
          (!to || (item.due_on !== null && item.due_on <= to)),
      )
      const day = (item: Due) => item.due_on ?? '9999-12-31'
      const sorted = query.get('sort') === 'due_on' ? [...found].sort((a, b) => (day(a) < day(b) ? -1 : day(a) > day(b) ? 1 : 0)) : [...found].reverse()
      const { data: rows, next_cursor } = page(sorted, request)
      const counted = found.filter((item) => item.status !== 'cancelled')
      const total = (direction: DueDirection) => {
        const own = counted.filter((item) => item.direction === direction)
        return { amount: this.inBase(own.map((item) => item.amount)), remaining: this.inBase(own.map((item) => item.remaining)) }
      }
      return ok({ data: rows.map(({ payments: _payments, ...item }) => item), meta: { next_cursor, totals: { receivable: total('receivable'), payable: total('payable'), ...this.conversion(counted.map((item) => item.amount)) } } })
    })
    this.on('POST', '/dues', ({ body, headers }) => {
      const key = headers['idempotency-key'] ?? ''
      const before = this.kept.get(key)
      if (before) return before
      const { contact_id: contactId, ...fields } = body as unknown as { contact_id: string } & Partial<Due>
      const created = { ...data.due(this.nextId(), data.ids.ahmed, String(fields.title), fields), contact: this.summary(contactId), payments: [] }
      this.dues = [...this.dues, created]
      const answer = { status: 201, body: { data: created } }
      this.kept.set(key, answer)
      return answer
    })
    this.on('GET', '/dues/*', (_request, [id]) => {
      const found = this.dues.find((item) => item.id === id)
      return found ? ok({ data: { ...found, payments: found.payments ?? [] } }) : fail(404, 'not_found')
    })
    this.on('PATCH', '/dues/*', ({ body }, [id]) => {
      const { contact_id: contactId, is_cancelled: isCancelled, ...fields } = (body ?? {}) as { contact_id?: string; is_cancelled?: boolean } & Partial<Due>
      this.dues = this.dues.map((item) => {
        if (item.id !== id) return item
        const amount = fields.amount ?? item.amount
        const settled = { ...amount, amount: item.settled.amount }
        const status = isCancelled ?? item.status === 'cancelled' ? 'cancelled' : settled.amount === 0 ? 'open' : settled.amount < amount.amount ? 'partial' : 'settled'
        return { ...item, ...fields, ...(contactId ? { contact: this.summary(contactId) } : {}), settled, status, remaining: { ...amount, amount: status === 'cancelled' ? 0 : amount.amount - settled.amount } }
      })
      const found = this.dues.find((item) => item.id === id)
      return found ? ok({ data: { ...found, payments: found.payments ?? [] } }) : fail(404, 'not_found')
    })
    this.on('DELETE', '/dues/*/payments/*', (_request, [id, payment]) => {
      const found = this.dues.find((item) => item.id === id)
      if (!found?.payments?.some((item) => item.id === payment)) return fail(404, 'not_found')
      this.pay(found, found.payments.filter((item) => item.id !== payment))
      return noContent()
    })
    this.on('DELETE', '/dues/*', (_request, [id]) => {
      this.dues = this.dues.filter((item) => item.id !== id)
      return noContent()
    })
    this.on('POST', '/attachments', ({ body }) => {
      const file = body?.file as { name: string; type: string; size: number }
      const added = attachment(this.nextId(), file.name, { attachable_id: String(body?.attachable_id), mime: file.type as Attachment['mime'], size: file.size })
      this.dues = this.dues.map((item) => (item.id === added.attachable_id ? { ...item, attachments: [...item.attachments, added] } : item))
      return { status: 201, body: { data: added } }
    })
  }

  /** Gives a due these payments: what is settled, waiting and left follows from them. */
  pay(due: Due, payments: DuePayment[]): Due {
    const sum = (counts: (payment: DuePayment) => boolean): Money => ({ ...due.amount, amount: payments.filter(counts).reduce((total, { amount }) => total + amount.amount, 0) })
    const settled = sum((payment) => payment.status === 'posted')
    const waiting = sum((payment) => ['draft', 'pending'].includes(payment.status))
    const remaining = { ...due.amount, amount: due.amount.amount - settled.amount }
    const isFree = !settled.amount && !waiting.amount
    const now: Due = {
      ...due,
      settled,
      waiting,
      remaining,
      status: !remaining.amount ? 'settled' : settled.amount ? 'partial' : 'open',
      is_overdue: due.is_overdue && !!remaining.amount,
      payments,
      can: due.origin ? { ...due.can, settle: remaining.amount > waiting.amount } : { update: true, cancel: isFree, delete: isFree, settle: remaining.amount > waiting.amount },
    }
    this.dues = this.dues.map((item) => (item.id === due.id ? now : item))
    return now
  }

  /** The two entries as the API sends them to who holds the keys. */
  grant(keys: string[]): void {
    const nav = [
      ...(keys.includes('contacts.view') ? [{ key: 'contacts', route: '/app/contacts', icon: 'users' }] : []),
      ...(keys.includes('dues.view') ? [{ key: 'dues', route: '/app/dues', icon: 'hand-coins' }] : []),
    ]
    for (const workspace of [shell.ids.personal, shell.ids.shop]) {
      const before = this.capabilities[workspace]!
      const permissions = before.permissions.filter((key) => !data.allKeys.includes(key))
      this.capabilities[workspace] = { ...before, permissions: [...permissions, ...keys], nav: [...before.nav.filter((item) => !['contacts', 'dues'].includes(item.key)), ...nav] }
    }
  }

  private nextId(): string {
    this.count += 1
    return `01jnew${String(this.count).padStart(20, '0')}`
  }

  private summary(id: string) {
    return { id, name: this.contacts.find((item) => item.id === id)?.name ?? '' }
  }

  private contactOf(contact: Contact): Contact {
    return { ...contact, balance: this.capabilities[shell.ids.personal]!.permissions.includes('dues.view') ? this.balanceOf(contact.id) : null }
  }

  private balanceOf(id: string): ContactOpenBalance {
    const of = (direction: DueDirection): Money[] => {
      const sums = new Map<string, number>()
      for (const item of this.dues) {
        if (item.contact.id === id && item.direction === direction && ['open', 'partial'].includes(item.status)) sums.set(item.remaining.currency, (sums.get(item.remaining.currency) ?? 0) + item.remaining.amount)
      }
      return [...sums].sort().map(([currency, amount]) => ({ amount, currency }))
    }
    return { receivable: of('receivable'), payable: of('payable') }
  }

  private inBase(amounts: Money[]): Money {
    return data.egp(amounts.reduce((sum, { amount, currency }) => sum + amount * (this.rates[currency] ?? 0), 0))
  }

  private conversion(amounts: Money[]) {
    const currencies = [...new Set(amounts.map((money) => money.currency))].sort()
    return { is_converted: currencies.some((code) => code !== 'EGP' && code in this.rates), unconverted_currencies: currencies.filter((code) => !(code in this.rates)) }
  }
}

/** A member who may only look. */
export function viewer(): ContactsApi {
  const api = new ContactsApi(['contacts.view', 'dues.view', 'attachments.view'])
  api.contacts = data.contacts.map((item) => ({ ...item, can: { update: false, delete: false } }))
  api.dues = data.dues.map((item) => ({ ...item, payments: item.payments?.map((payment) => ({ ...payment, ...data.hidden, can: { remove: false } })), can: { update: false, cancel: false, delete: false, settle: false } }))
  return api
}
