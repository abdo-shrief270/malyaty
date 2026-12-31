import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { ids as contactIds } from '../../contacts/tests/fixtures/contacts'
import { egp, ids as projectIds } from '../../projects/tests/fixtures/projects'
import { entry, ids as timeIds } from '../../time_tracking/tests/fixtures/time'
import { arrive, holdAnswers, leave, loseAnswers, onFixtureDay, openPage, toShop, type Page } from '../../transactions/tests/support/view'
import * as data from './fixtures/invoices'
import { everyKey, InvoicingApi, invoiceViewer } from './support/invoicing-api'

// Writing an invoice and changing a draft: by hand, from a stage, from hours; what the client sees; every way saving can go.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids } = data
const bare = (text: string) => text.replace(/[\u2066-\u2069]/g, '').replace(/\u00a0/g, ' ').replace(/\s+/g, ' ')
const page = '/en/app/invoices/new'
const edit = `/en/app/invoices/${ids.draft}/edit`
const lines = (view: Page) => view.wrapper.findAll('[data-line]')
const inLine = async (view: Page, at: number, values: Record<string, string>) => {
  for (const [name, value] of Object.entries(values)) await lines(view)[at]!.get(`[name="${name}"]`).setValue(value)
  await settle()
}
const lineText = (view: Page, at: number) => bare(lines(view)[at]!.text())
const valueOf = (view: Page, at: number, name: string) => (lines(view)[at]!.get(`[name="${name}"]`).element as HTMLInputElement).value
const client = (view: Page, name: string) => view.pick(view.get('contact-picker').element, name, true)
const project = (view: Page, name: string) => view.pick(view.get('project-picker').element, name, true)
const sheet = (view: Page) => bare(view.text('sheet'))

describe('a new invoice', () => {
  it('is written by hand, and shows what the client will see', async () => {
    const api = new InvoicingApi()
    const view = await openPage(page, api)
    expect(sheet(view)).toMatch(/Omar Hassan.*Web design and development.*Invoice.*INV-0013.*December 22, 2026.*January 5, 2027/)
    await client(view, 'Delta')
    await inLine(view, 0, { description: 'Logo\nThree drafts', quantity: '2.5', price: '1,000.50' })
    expect(lineText(view, 0)).toContain('EGP2,501.25')
    expect(sheet(view)).toMatch(/Delta Marketing.*accounts@delta.example.*Logo.*Three drafts.*2\.50.*1,000\.50.*2,501\.25.*Total to pay.*EGP2,501\.25.*How to pay.*Nile Bank.*Thank you/)
    await view.press('save-draft')
    expect(api.calls('POST', '/invoices')[0]!.body).toEqual({
      project_id: null, contact_id: contactIds.delta, currency: 'EGP', issued_on: null, due_on: null, language: 'en', notes: 'Thank you for working with me.', discount: null,
      items: [{ description: 'Logo\nThree drafts', quantity: '2.50', unit_amount: egp(100_050) }],
    })
    await arrive(/\/en\/app\/invoices\/01jnew\d+$/)
    expect(view.toasts()).toContain('The draft was saved.')
    expect(sheet(view)).toMatch(/Logo.*2,501\.25/)
  })

  it('says what is missing and goes there', async () => {
    const api = new InvoicingApi()
    const view = await openPage(page, api)
    await inLine(view, 0, { quantity: '0' })
    await view.press('save-draft')
    for (const said of ['Choose the client.', 'Write what it is for.', 'Enter a number above zero', 'Enter the price.']) expect(view.wrapper.text()).toContain(said)
    expect(document.activeElement?.closest('[data-testid="invoice-form"]')).toBeTruthy()
    expect(api.calls('POST', '/invoices')).toHaveLength(0)
  })

  it('cannot take off more than there is, and does not send nothing', async () => {
    const api = new InvoicingApi()
    const view = await openPage(page, api)
    await client(view, 'Delta')
    await inLine(view, 0, { description: 'Work', price: '100' })
    await view.fill({ discount: '100.01' })
    await view.press('save-draft')
    expect(view.wrapper.text()).toContain('This is more than the lines come to.')
    await view.fill({ discount: '100' })
    await view.press('save-send')
    expect(view.text('total-problem')).toContain('There is nothing to pay on it yet.')
    await view.fill({ discount: '40' })
    expect(sheet(view)).toMatch(/Subtotal.*100.*Discount.*-40.*Total to pay.*EGP60/)
    await view.press('save-send')
    await arrive(/\/send$/)
    expect(api.calls('POST', '/invoices')[0]!.body).toMatchObject({ discount: egp(4_000) })
  })

  it('moves the day to pay by with the date, until somebody chose it', async () => {
    const view = await openPage(page, new InvoicingApi())
    await view.fill({ issued_on: '2026-12-25' })
    expect(view.field('due_on')).toBe('2027-01-08')
    await view.fill({ due_on: '2027-01-01' })
    await view.fill({ issued_on: '2026-12-28' })
    expect(view.field('due_on')).toBe('2027-01-01')
    await view.fill({ due_on: '2026-12-01' })
    await view.press('save-draft')
    expect(view.wrapper.text()).toContain('This cannot be before the date of the invoice.')
  })

  it('is in Arabic when its language is, whatever the app is in', async () => {
    const view = await openPage(page, new InvoicingApi())
    await view.fill({ language: 'ar' })
    expect(sheet(view)).toMatch(/فاتورة.*التاريخ.*22 ديسمبر 2026.*البيان.*المطلوب دفعه/)
    expect(view.get('sheet').attributes('dir')).toBe('rtl')
  })

  it('is left without a question while nothing is typed', async () => {
    const view = await openPage(page, new InvoicingApi())
    expect(view.path()).toBe(page)
    await leave('/en/app/projects')
    await arrive('/en/app/projects')
  })

  it('keeps what is typed when somebody stays', async () => {
    const view = await openPage(page, new InvoicingApi())
    await inLine(view, 0, { description: 'Half' })
    await leave('/en/app/projects')
    expect(view.path()).toBe(page)
    expect(view.text('unsaved')).toContain('not saved')
    expect(valueOf(view, 0, 'description')).toBe('Half')
  })

  it('may be saved when no answer came, and saving again makes no second one', async () => {
    const api = new InvoicingApi()
    const before = api.invoices.length
    const view = await openPage(page, api)
    await client(view, 'Delta')
    await inLine(view, 0, { description: 'Work', price: '100' })
    const lost = loseAnswers('POST', '/invoices')
    await view.press('save-draft')
    expect(view.text('unsure')).toContain('may have been saved')
    expect(view.wrapper.get('[data-testid="look-in-list"]').attributes('href')).toBe('/en/app/invoices?show=drafts')
    lost.stop()
    await view.press('save-draft')
    await arrive(/\/en\/app\/invoices\/01jnew\d+$/)
    expect(api.invoices).toHaveLength(before + 1)
  })

  it('puts what the API refuses next to its field', async () => {
    const api = new InvoicingApi()
    api.on('POST', '/invoices', fail(422, 'validation_failed', { fields: { 'items.1.description': ['Not this.'] } }))
    const view = await openPage(page, api)
    await client(view, 'Delta')
    await inLine(view, 0, { description: 'Work', price: '100' })
    await view.press('add-line')
    expect(document.activeElement?.closest('[data-line]')).toBe(lines(view)[1]!.element)
    await inLine(view, 1, { description: 'More', price: '0' })
    await view.press('save-draft')
    expect(lineText(view, 1)).toContain('Not this.')
    expect(document.activeElement?.closest('[data-line]')).toBe(lines(view)[1]!.element)
  })

  it('is not there for who may not write one', async () => {
    const view = await openPage(page, invoiceViewer())
    expect(view.has('invoice-editor')).toBe(false)
    expect(view.wrapper.text()).toContain('does not include this page')
  })
})

describe('for a project', () => {
  const start = `${page}?project=${projectIds.website}`

  it('has its client, a stage and its hours', async () => {
    const api = new InvoicingApi()
    const view = await openPage(start, api)
    expect((view.get('contact-picker').element as HTMLInputElement).value).toBe('Delta Marketing')
    expect(bare(view.text('ready'))).toMatch(/5 h of work is ready to invoice.*Website redesign, worth EGP 2,000/)
    await view.press('add-ready')
    expect(lines(view)).toHaveLength(1)
    expect([valueOf(view, 0, 'quantity'), valueOf(view, 0, 'price')]).toEqual(['5', '400'])
    expect(valueOf(view, 0, 'description')).toBe('Work on Website redesign\n14 Dec 2026 to 22 Dec 2026')
    expect(lineText(view, 0)).toMatch(/From 2 time entries/)
    expect(view.has('ready')).toBe(false)

    await view.press('add-stage')
    expect(view.dialog().findAll('[data-stage]').map((stage) => stage.attributes('data-stage'))).toEqual([projectIds.launch])
    await view.click(view.dialog().get('[data-stage]').element)
    expect(valueOf(view, 1, 'price')).toBe('15,000')
    expect(lineText(view, 1)).toContain('From the project stage')

    await view.press('save-draft')
    expect(api.calls('POST', '/invoices')[0]!.body).toMatchObject({
      project_id: projectIds.website,
      items: [{ time_entry_ids: [timeIds.before, timeIds.layout], unit_amount: egp(40_000) }, { description: 'Launch', quantity: '1', unit_amount: egp(1_500_000), milestone_id: projectIds.launch }],
    })
    expect(api.calls('POST', '/invoices')[0]!.body).not.toHaveProperty('contact_id')
  })

  it('takes all its hours at once from the page of the time', async () => {
    const view = await openPage(`${start}&hours=all`, new InvoicingApi())
    expect(valueOf(view, 0, 'quantity')).toBe('5')
    // Nobody typed anything: leaving asks nothing.
    await leave('/en/app/projects')
    await arrive('/en/app/projects')
  })

  it('is where the hours on the page of a project lead', async () => {
    const view = await openPage(`/en/app/time?project=${projectIds.website}`, new InvoicingApi())
    await view.press('invoice-hours')
    await arrive(`${start}&hours=all`)
    expect(valueOf(view, 0, 'quantity')).toBe('5')
  })

  it('names the hours in the language of the invoice', async () => {
    const view = await openPage(`/app/invoices/new?project=${projectIds.website}&hours=all`, new InvoicingApi())
    expect(valueOf(view, 0, 'description')).toBe('Work on Website redesign\n14 Dec 2026 to 22 Dec 2026')
  })

  it('takes the hours that are chosen', async () => {
    const view = await openPage(start, new InvoicingApi())
    await view.press('add-hours')
    expect(view.dialog().findAll('[data-hours]')).toHaveLength(2)
    await view.click(view.dialog().get(`[data-hours="${timeIds.before}"] input`).element)
    expect(view.get('hours-add').text()).toContain('Add 3 h 30 min')
    await view.inDialog('hours-add')
    expect(valueOf(view, 0, 'quantity')).toBe('3.50')
    expect(bare(view.text('ready'))).toContain('1 h 30 min')
    await view.press('line-remove')
    expect(bare(view.text('ready'))).toContain('5 h')
  })

  it('goes on without the lines of the project when the client is another one', async () => {
    const view = await openPage(start, new InvoicingApi())
    await view.press('add-ready')
    await client(view, 'منى')
    expect(view.text('taken-off')).toContain('taken off')
    expect(lines(view)).toHaveLength(1)
    expect((view.get('project-picker').element as HTMLInputElement).value).toBe('')
    await project(view, 'Menu')
    expect(bare(view.text('ready'))).toContain('3 h')
  })

  it('has no hours where time is not to be seen, and asks for none', async () => {
    const api = new InvoicingApi(everyKey.filter((key) => !key.startsWith('time_tracking.')))
    const view = await openPage(start, api)
    expect(view.has('add-stage')).toBe(true)
    for (const gone of ['ready', 'add-hours']) expect(view.has(gone)).toBe(false)
    expect(api.calls('GET', '/time-entries')).toHaveLength(0)
  })

  it('offers stages only to who may change the project, and says why one was refused', async () => {
    const api = new InvoicingApi()
    const locked = () => (api.projects = api.projects.map((project) => ({ ...project, can: { update: false, delete: false } })))
    const view = await openPage(start, api)
    await view.press('add-stage')
    await view.click(view.dialog().get('[data-stage]').element)
    locked()
    await view.press('save-draft')
    expect(view.text('form-error')).toContain('only for somebody who may change the project')
    expect(view.has('add-stage')).toBe(false)
    expect(view.has('add-hours')).toBe(true)
    // Without the stage it goes.
    await view.press('line-remove')
    await view.press('add-line')
    await inLine(view, 0, { description: 'Work', price: '10' })
    await view.press('save-draft')
    await arrive(/\/01jnew\d+$/)
  })

  it('takes 1,000 time entries at most, the oldest first, and says that the rest stays', async () => {
    const api = new InvoicingApi()
    const own = (at: number) => `01jtime${String(at).padStart(19, '0')}`
    api.entries = Array.from({ length: 1003 }, (_, at) => entry(own(at), at < 3 ? '2026-12-20' : '2026-12-10', 60, null))
    const view = await openPage(start, api)
    await view.press('add-hours')
    expect(view.text('hours-limit')).toContain('up to 1,000 time entries')
    expect(view.get('hours-add').text()).toContain('1,000 h')
    await view.click(view.dialog().get(`[data-hours="${own(0)}"] input`).element)
    expect(view.text('hours-limit')).toContain('Choose fewer')
    expect(view.get('hours-add').attributes('disabled')).toBeDefined()
    await view.press('hours-close')

    await view.press('add-ready')
    expect(valueOf(view, 0, 'quantity')).toBe('1000')
    expect(bare(view.text('ready'))).toMatch(/3 h of work is ready.*The rest stays for the next one/)
    expect(view.has('add-ready')).toBe(false)
    expect(view.get('add-hours').attributes('disabled')).toBeDefined()
    await view.press('save-draft')
    const [line] = (api.calls('POST', '/invoices')[0]!.body as { items: { time_entry_ids: string[] }[] }).items
    expect(line!.time_entry_ids).toHaveLength(1000)
    expect(line!.time_entry_ids).not.toContain(own(0))
  })

  it('says which line went on another invoice meanwhile', async () => {
    const api = new InvoicingApi()
    const view = await openPage(start, api)
    await view.press('add-ready')
    api.entries = api.entries.map((entry) => (entry.id === timeIds.before ? { ...entry, is_invoiced: true, invoice: { id: ids.eleven, number: 'INV-0011', status: 'sent', due_on: null } } : entry))
    await view.press('save-draft')
    expect(view.text('form-error')).toContain('on another invoice already')
    expect(lines(view)[0]!.get('[data-testid="line-problem"]').text()).toContain('Remove it and choose the hours again.')
  })

  it('shows nothing of one workspace in the next, also when an answer comes late', async () => {
    const view = await openPage(page, new InvoicingApi())
    const held = holdAnswers('GET', `/projects/${projectIds.menu}`)
    await project(view, 'Menu')
    held.stop()
    await toShop()
    await held.release()
    expect(view.has('ready')).toBe(false)
  })
})

describe('a draft', () => {
  it('sends only what is different', async () => {
    const api = new InvoicingApi()
    const view = await openPage(edit, api)
    expect(valueOf(view, 0, 'price')).toBe('4,800')
    await inLine(view, 0, { price: '5000' })
    await view.press('save-draft')
    expect(api.calls('PATCH', `/invoices/${ids.draft}`)[0]!.body).toEqual({ items: [{ description: 'A small shop', quantity: '1', unit_amount: egp(500_000) }] })
    await arrive(`/en/app/invoices/${ids.draft}`)
  })

  it('sends its discount and its lines with another currency', async () => {
    const api = new InvoicingApi()
    api.putInvoice(data.invoice(ids.draft, [data.item('A small shop', '1', 480_000, 480_000)], { status: 'draft', discount: egp(10_000) }))
    const view = await openPage(edit, api)
    await view.pick(view.wrapper.get('[name="currency"]').element, 'USD', true)
    await view.press('save-draft')
    expect(api.calls('PATCH', `/invoices/${ids.draft}`)[0]!.body).toEqual({
      currency: 'USD',
      discount: { amount: 10_000, currency: 'USD' },
      items: [{ description: 'A small shop', quantity: '1', unit_amount: { amount: 480_000, currency: 'USD' } }],
    })
  })

  it('that did not change is sent without saving', async () => {
    const api = new InvoicingApi()
    const view = await openPage(edit, api)
    await view.press('save-send')
    await arrive(`/en/app/invoices/${ids.draft}/send`)
    expect(api.calls('PATCH', `/invoices/${ids.draft}`)).toHaveLength(0)
  })

  it('was saved after all when only the answer got lost', async () => {
    const api = new InvoicingApi()
    const view = await openPage(edit, api)
    await view.fill({ notes: 'Another note' })
    loseAnswers('PATCH', `/invoices/${ids.draft}`)
    await view.press('save-draft')
    await arrive(`/en/app/invoices/${ids.draft}`)
    expect(api.calls('PATCH', `/invoices/${ids.draft}`)[0]!.body).toEqual({ notes: 'Another note' })
  })

  it('keeps what is typed when it was not saved', async () => {
    const api = new InvoicingApi()
    const view = await openPage(edit, api)
    api.on('PATCH', '/invoices/*', fail(503, 'server_error'))
    await view.fill({ notes: 'Another note' })
    await view.press('save-draft')
    expect(view.path()).toBe(edit)
    expect(view.has('change-unsure')).toBe(true)
    expect(view.field('notes')).toBe('Another note')
  })

  it('leads to the invoice when somebody else sent it meanwhile', async () => {
    const api = new InvoicingApi()
    const view = await openPage(edit, api)
    api.putInvoice({ ...api.invoices[0]!, status: 'sent', number: 'INV-0013', can: data.canOf.sent })
    await view.fill({ notes: 'Late' })
    await view.press('save-draft')
    await arrive(`/en/app/invoices/${ids.draft}`)
    expect(view.toasts()).toContain('not a draft any more')
  })

  it('can take off its hours and put them back before it is saved', async () => {
    const api = new InvoicingApi()
    api.putInvoice(data.invoice(ids.draft, [data.item('Hours', '1', 40_000, 40_000, { time_entry_ids: [timeIds.survey] })], { status: 'draft', project: { id: projectIds.website, name: 'Website redesign' } }))
    const view = await openPage(edit, api)
    expect(bare(view.text('ready'))).toContain('5 h')
    await view.press('line-remove')
    expect(bare(view.text('ready'))).toContain('6 h')
  })

  it('cannot be changed once it is sent', async () => {
    const view = await openPage(`/en/app/invoices/${ids.twelve}/edit`, new InvoicingApi())
    expect(view.has('no-change')).toBe(true)
    expect(view.has('invoice-editor')).toBe(false)
  })
})
