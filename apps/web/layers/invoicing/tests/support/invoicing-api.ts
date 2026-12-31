import type { DuePaymentToRecord, InvoiceInput, InvoiceItem, InvoiceSettings, InvoiceTotals, InvoiceWithItems } from '#layers/invoicing/app/types/invoicing'
import * as shell from '../../../../tests/fixtures/data'
import { fail, noContent, ok, type FakeHandler, type FakeResponse } from '../../../../tests/support/fake-api'
import { nameKey } from '../../../categories/app/utils/names'
import { payment } from '../../../contacts/tests/fixtures/contacts'
import { egp, today } from '../../../projects/tests/fixtures/projects'
import { addDays } from '../../../projects/app/utils/work'
import { everyKey as beforeKeys, TimeApi } from '../../../time_tracking/tests/support/time-api'
import { hoursOf, lineAmount, quantityText, readQuantity } from '../../app/utils/invoice-amounts'
import * as data from '../fixtures/invoices'

export const everyKey = [...beforeKeys, ...data.invoiceKeys]
const refused = (status: number, code: string): FakeResponse => fail(status, code, {}, `API message for ${code}`)
const invalid = (field: string, message: string): FakeResponse => fail(422, 'validation_failed', { fields: { [field]: [message] } })

/** The routes of /packages/contracts/openapi/invoicing.yaml over a list in memory: enough of the rules for the screens. */
export class InvoicingApi extends TimeApi {
  invoices: InvoiceWithItems[] = data.invoices
  settings: InvoiceSettings = data.settings

  constructor(keys: string[] = everyKey) {
    super(keys)
    if (keys.includes('invoicing.view')) this.extend({ nav: [{ key: 'invoices', route: '/app/invoices', icon: 'file-text' }], widgets: [{ key: 'invoices_unpaid', size: 'md' }], quick_actions: keys.includes('invoicing.create') ? ['invoice.create'] : [] })
    this.widgetData.invoices_unpaid = () => ({ data: this.unpaid().sort((a, b) => a.due_on!.localeCompare(b.due_on!)).slice(0, 5).map(data.summaryOf), meta: { totals: this.invoiceTotals(this.invoices) } })

    const once = (answer: FakeHandler): FakeHandler => (request, params) => {
      const key = request.headers['idempotency-key']
      if (!key) return fail(400, 'no_key')
      const sent = JSON.stringify([request.path, request.body])
      const before = this.kept.get(key)
      if (before) return before.sent === sent ? before.answer : refused(422, 'idempotency_key_reused')
      const now = answer(request, params)
      if ((now.status ?? 200) < 400) this.kept.set(key, { sent, answer: now })
      return now
    }
    const one = (answer: (found: InvoiceWithItems, body: Record<string, unknown>) => FakeResponse): FakeHandler => ({ body }, [id]) => {
      const found = this.invoices.find((invoice) => invoice.id === id)
      return found ? answer(found, body ?? {}) : fail(404, 'not_found')
    }

    this.on('GET', '/invoices', (request) => {
      const get = (name: string) => request.query.get(`filter[${name}]`)
      const [status, search] = [get('status')?.split(','), nameKey(get('search') ?? '')]
      const fits = (invoice: InvoiceWithItems) => {
        const isUnpaid = ['sent', 'partial'].includes(invoice.status)
        return !status || status.some((wanted) => wanted === invoice.status || (wanted === 'unpaid' && isUnpaid) || (wanted === 'overdue' && invoice.is_overdue))
      }
      const found = this.invoices.filter((invoice) => fits(invoice) && (!search || [invoice.number ?? '', invoice.contact.name].some((name) => nameKey(name).includes(search))))
      return this.page(found.map(data.summaryOf), request, { totals: this.invoiceTotals(found) })
    })
    this.on('POST', '/invoices', once(({ body }) => {
      const made = this.write(data.invoice(this.makeOwnId(), [], { status: 'draft', from: { name: this.settings.business_name ?? 'x', tagline: this.settings.tagline, address: null, payment_details: this.settings.payment_details } }), body as unknown as InvoiceInput)
      if ('status' in made && 'body' in made) return made as FakeResponse
      this.invoices = [made as InvoiceWithItems, ...this.invoices]
      return { status: 201, body: { data: made } }
    }))
    this.on('GET', '/invoices/*', one((found) => ok({ data: found })))
    this.on('PATCH', '/invoices/*', one((found, body) => {
      if (found.status !== 'draft') return refused(409, 'invoice_not_draft')
      const now = this.write(found, body as Partial<InvoiceInput>)
      return 'body' in now ? (now as FakeResponse) : ok({ data: this.putInvoice(now as InvoiceWithItems) })
    }))
    this.on('DELETE', '/invoices/*', one((found) => {
      if (found.status !== 'draft') return refused(409, 'invoice_not_draft')
      this.invoices = this.invoices.filter((invoice) => invoice !== found)
      return noContent()
    }))
    this.on('POST', '/invoices/*/issue', once(one((found) => this.issue(found) ?? ok({ data: this.current(found) }))))
    this.on('POST', '/invoices/*/send', once(one((found, body) => {
      if (!this.user!.email_verified) return refused(403, 'email_not_verified')
      if (found.status === 'void') return refused(409, 'invoice_is_void')
      const to = (body.to as string | undefined) ?? found.to.email
      if (!to) return invalid('to', 'This client has no email address. Enter one.')
      const problem = found.status === 'draft' ? this.issue(found) : null
      if (problem) return problem
      const now = this.current(found)
      return ok({ data: this.putInvoice({ ...now, last_sent_at: '2026-12-22T09:00:00Z', last_sent_to: to, sent_count: now.sent_count + 1 }) })
    })))
    this.on('POST', '/invoices/*/pay', once(one((found, body) => this.pay(found, body as unknown as DuePaymentToRecord))))
    this.on('POST', '/invoices/*/void', one((found) => {
      if (found.status === 'draft') return refused(409, 'invoice_is_draft')
      if (found.status === 'void') return refused(409, 'invoice_is_void')
      if (found.paid.amount || found.waiting.amount) return refused(409, 'due_has_payments')
      return ok({ data: this.putInvoice({ ...found, status: 'void', is_overdue: false, remaining: egp(0), can: data.canOf.void }) })
    }))
    this.on('GET', '/invoices/*/pdf', one(() => ok('%PDF-1.7 the file itself')))

    this.on('GET', '/invoice-settings', () => ok({ data: this.settings }))
    this.on('PATCH', '/invoice-settings', ({ body }) => {
      const now = { ...this.settings, ...body } as InvoiceSettings
      this.settings = { ...now, next_number_text: this.numberText(now) }
      return ok({ data: this.settings })
    })
    this.on('DELETE', '/invoice-settings/logo', () => {
      this.settings = { ...this.settings, logo: null }
      return noContent()
    })
  }

  putInvoice(now: InvoiceWithItems): InvoiceWithItems {
    this.invoices = this.invoices.map((invoice) => (invoice.id === now.id ? now : invoice))
    return now
  }

  private readonly numberText = ({ prefix, next_number: next, digits }: InvoiceSettings) => `${prefix}${String(next).padStart(digits, '0')}`
  private readonly current = ({ id }: InvoiceWithItems) => this.invoices.find((invoice) => invoice.id === id)!
  private readonly unpaid = () => this.invoices.filter((invoice) => ['sent', 'partial'].includes(invoice.status))

  private invoiceTotals(found: InvoiceWithItems[]): InvoiceTotals {
    const counted = found.filter(({ status }) => !['draft', 'void'].includes(status))
    const sum = (of: InvoiceWithItems[], what: 'total' | 'paid' | 'remaining') => egp(of.reduce((all, invoice) => all + invoice[what].amount, 0))
    return { billed: sum(counted, 'total'), paid: sum(counted, 'paid'), open: sum(counted, 'remaining'), overdue: sum(counted.filter((invoice) => invoice.is_overdue), 'remaining'), paid_this_month: sum(counted, 'paid'), is_converted: false, unconverted_currencies: [] }
  }

  /** The draft with what was sent, or why not. */
  private write(before: InvoiceWithItems, input: Partial<InvoiceInput>): InvoiceWithItems | FakeResponse {
    const project = input.project_id === undefined ? before.project && this.projects.find((item) => item.id === before.project!.id) : this.projects.find((item) => item.id === input.project_id)
    const contact = project?.contact ?? this.contactsApi.contacts.find((item) => item.id === input.contact_id) ?? before.contact
    const items: InvoiceItem[] = []
    if (project && !project.can.update && input.items?.some((line) => line.milestone_id)) return refused(403, 'forbidden')
    if ((input.items ?? []).flatMap((line) => line.time_entry_ids ?? []).length > 1000) return invalid('items', 'At most 1,000 time entries fit on one invoice.')
    if (before.discount.amount && input.currency && input.currency !== before.currency && input.discount === undefined) return invalid('discount', 'Send the discount in the new currency.')
    for (const [at, line] of (input.items ?? []).entries()) {
      const stage = project?.milestones.find((item) => item.id === line.milestone_id)
      if (line.milestone_id && (!stage || (stage.invoice && stage.invoice.id !== before.id))) return refused(409, 'work_already_invoiced')
      const entries = this.entries.filter((entry) => line.time_entry_ids?.includes(entry.id))
      if (entries.some((entry) => entry.invoice && entry.invoice.id !== before.id)) return refused(409, 'work_already_invoiced')
      const quantity = entries.length ? hoursOf(entries.reduce((sum, entry) => sum + entry.minutes, 0)) : readQuantity(line.quantity ?? '1')
      if (!quantity) return invalid(`items.${at}.quantity`, 'Enter a number above zero.')
      items.push(data.item(line.description, quantityText(quantity), line.unit_amount.amount, lineAmount(quantity, line.unit_amount.amount)!, { milestone_id: line.milestone_id ?? null, time_entry_ids: line.time_entry_ids ?? [] }))
    }
    const { project_id: _project, contact_id: _contact, items: _items, discount, ...fields } = input
    const own = contact as { id: string; name: string; email?: string | null }
    const now = data.invoice(before.id, [], {
      ...before,
      ...fields,
      items: input.items ? items : before.items,
      discount: discount === undefined ? before.discount : (discount ?? egp(0)),
      contact: { id: own.id, name: own.name },
      project: project ? { id: project.id, name: project.name } : null,
      to: own.id === before.contact.id ? before.to : { name: own.name, email: this.contactsApi.contacts.find((item) => item.id === own.id)?.email ?? null, phone: null },
    })
    const subtotal = now.items.reduce((sum, item) => sum + item.amount.amount, 0)
    const total = subtotal - now.discount.amount
    const mark = { id: now.id, number: now.number, status: 'draft' as const, due_on: now.due_on }
    const used = new Set(now.items.flatMap((item) => item.time_entry_ids))
    this.entries = this.entries.map((entry) => (used.has(entry.id) ? { ...entry, is_invoiced: true, invoice: mark } : entry.invoice?.id === now.id ? { ...entry, is_invoiced: false, invoice: null } : entry))
    return { ...now, subtotal: egp(subtotal), total: egp(total) }
  }

  private issue(found: InvoiceWithItems): FakeResponse | null {
    if (found.status !== 'draft') return refused(409, 'invoice_not_draft')
    if (found.items.some((line) => line.milestone_id) && this.projects.some((project) => project.id === found.project?.id && !project.can.update)) return refused(403, 'forbidden')
    if (!found.total.amount) return refused(422, 'invoice_total_zero')
    const issuedOn = found.issued_on ?? today
    const number = found.number ?? this.settings.next_number_text
    this.settings = { ...this.settings, next_number: this.settings.next_number + 1 }
    this.settings = { ...this.settings, next_number_text: this.numberText(this.settings) }
    this.putInvoice({ ...found, status: 'sent', number, issued_on: issuedOn, due_on: found.due_on ?? addDays(issuedOn, this.settings.due_days), remaining: found.total, due_id: data.ids.due, issued_at: '2026-12-22T09:00:00Z', can: data.canOf.sent })
    return null
  }

  private pay(found: InvoiceWithItems, body: DuePaymentToRecord): FakeResponse {
    if (found.status === 'draft') return refused(409, 'invoice_is_draft')
    const left = found.remaining.amount - found.waiting.amount
    if (body.amount.amount > left) return fail(409, 'due_over_settled', { remaining: egp(left) }, 'API message for due_over_settled')
    const isPosted = body.status === 'posted'
    const made = payment(this.makeOwnId(), body.amount, { occurred_on: body.occurred_on, status: body.status, created_by: { id: shell.ids.user, name: 'Omar Adel' } })
    const paid = found.paid.amount + (isPosted ? body.amount.amount : 0)
    const remaining = found.total.amount - paid
    const status = !remaining ? 'paid' : paid ? 'partial' : 'sent'
    const now = this.putInvoice({ ...found, status, paid: egp(paid), remaining: egp(remaining), waiting: egp(found.waiting.amount + (isPosted ? 0 : body.amount.amount)), is_overdue: found.is_overdue && remaining > 0, payments: [...found.payments, made], can: data.canOf[status] })
    return { status: 201, body: { data: now, meta: { payment_id: made.id } } }
  }
}

/** A member who may only look. */
export function invoiceViewer(...more: string[]): InvoicingApi {
  const api = new InvoicingApi(['invoicing.view', ...more])
  api.invoices = data.invoices.map((invoice) => ({ ...invoice, can: data.canOf.void }))
  api.settings = { ...data.settings, can: { update: false } }
  return api
}
