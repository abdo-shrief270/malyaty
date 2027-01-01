import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests } from '../../../tests/support/nuxt'
import { egp, ids as projectIds } from '../../projects/tests/fixtures/projects'
import { arrive, holdAnswers, loseAnswers, onFixtureDay, openPage, pause, toShop, type Page } from '../../transactions/tests/support/view'
import * as data from './fixtures/invoices'
import { everyKey, InvoicingApi, invoiceViewer } from './support/invoicing-api'

// The list, sending, one invoice with its payments, and the widget of the home page.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids } = data
const bare = (text: string) => text.replace(/[\u2066-\u2069]/g, '').replace(/\u00a0/g, ' ').replace(/\s+/g, ' ')
const shownIds = (view: Page) => view.wrapper.findAll('[data-invoice-id]').map((item) => item.attributes('data-invoice-id'))
const row = (view: Page, id: string) => bare(view.wrapper.get(`[data-invoice-id="${id}"]`).text())
const chip = (view: Page, key: string) => view.click(view.wrapper.get(`[data-chip="${key}"]`).element)
const page = (id: string) => `/en/app/invoices/${id}`

describe('the list', () => {
  it('says how far each one is', async () => {
    const view = await openPage('/en/app/invoices', new InvoicingApi())
    expect(shownIds(view)).toHaveLength(6)
    expect(row(view, ids.draft)).toMatch(/منى عادل.*Draft.*4,800.*Not sent yet/)
    expect(row(view, ids.twelve)).toMatch(/Delta Marketing.*INV-0012 · due 14 Jan 2027.*20,000.*Sent/)
    expect(row(view, ids.eleven)).toMatch(/was due 11 Dec 2026.*12,000.*11 days late/)
    expect(row(view, ids.ten)).toMatch(/18,000.*EGP 10,000 left/)
    expect(row(view, ids.nine)).toMatch(/INV-0009 · 10 Dec 2026.*Paid/)
    expect(row(view, ids.eight)).toContain('Cancelled')
    expect(bare(view.text('invoice-totals'))).toMatch(/Waiting to be paid.*42,000.*Late.*12,000.*Paid in December.*\+23,000/)
  })

  it('reads in Arabic', async () => {
    const view = await openPage('/app/invoices', new InvoicingApi())
    expect(row(view, ids.eleven)).toMatch(/كانت تستحق.*متأخرة 11 يومًا/)
    expect(row(view, ids.ten)).toContain('باقي 10,000 ج.م')
    expect(bare(view.text('invoice-totals'))).toContain('دُفع في ديسمبر')
  })

  it('has fewer behind chips and a search in the address, while the totals stay', async () => {
    const api = new InvoicingApi()
    const view = await openPage('/en/app/invoices', api)
    await chip(view, 'waiting')
    expect(shownIds(view)).toEqual([ids.twelve, ids.eleven, ids.ten])
    await chip(view, 'late')
    expect(shownIds(view)).toEqual([ids.eleven])
    await chip(view, 'all')
    await view.wrapper.get('[name="search"]').setValue('0009')
    await pause()
    expect(shownIds(view)).toEqual([ids.nine])
    expect(view.path()).toBe('/en/app/invoices?search=0009')
    expect(bare(view.text('invoice-totals'))).toContain('42,000')
    await view.wrapper.get('[name="search"]').setValue('nobody')
    await pause()
    expect(view.text('none-match')).toContain('nobody')
    await view.press('show-all')
    expect(shownIds(view)).toHaveLength(6)
  })

  it('leads to the first one', async () => {
    const api = new InvoicingApi()
    api.invoices = []
    const view = await openPage('/en/app/invoices', api)
    expect(view.get('empty-state').get('a').attributes('href')).toBe('/en/app/invoices/new')
  })

  it('can be tried again', async () => {
    const api = new InvoicingApi()
    api.on('GET', '/invoices', fail(503, 'server_error'))
    const view = await openPage('/en/app/invoices', api)
    const good = new InvoicingApi()
    api.on('GET', '/invoices', (request) => good.handle('GET', `/api/v1/invoices?${request.query}`, request.headers, null))
    await view.retry()
    expect(shownIds(view)).toHaveLength(6)
  })

  it('has nothing to add for a viewer, and asks nothing where the module is off', async () => {
    const api = new InvoicingApi(everyKey.filter((key) => !key.startsWith('invoicing.')))
    const view = await openPage('/en/app/invoices', api)
    expect(view.wrapper.text()).toContain('does not include this page')
    expect(api.calls('GET', '/invoices')).toHaveLength(0)
  })

  it('shows nothing of one workspace in the next, also when an answer comes late', async () => {
    const api = new InvoicingApi()
    const view = await openPage('/en/app/invoices', api)
    const held = holdAnswers('GET', '/invoices')
    await chip(view, 'paid')
    held.stop()
    api.invoices = []
    await toShop()
    await held.release()
    expect(shownIds(view)).toEqual([])
  })
})

describe('sending', () => {
  const send = `${page(ids.draft)}/send`
  const verified = () => new InvoicingApi()

  it('says what happens before it does, and emails it', async () => {
    const api = verified()
    const view = await openPage(send, api)
    expect(bare(view.text('what-happens'))).toBe('It gets its number and its date now, and EGP 4,800 is added to what منى عادل owes you. After that it can be cancelled, but not changed.')
    expect(bare(view.text('sheet'))).toMatch(/INV-0013.*December 22, 2026.*January 5, 2027/)
    expect(view.field('message')).toBe('Hello,\nHere is the invoice for A small shop.\nThank you, Abdo')
    await view.submit('send-form')
    expect(view.wrapper.text()).toContain('Enter the email address of the client.')
    await view.fill({ to: 'mona@' })
    expect(view.wrapper.text()).toContain('like name@example.com')
    await view.fill({ to: 'mona@example.com' })
    await view.submit('send-form')
    expect(api.calls('POST', `/invoices/${ids.draft}/send`)[0]!.body).toEqual({ to: 'mona@example.com', message: 'Hello,\nHere is the invoice for A small shop.\nThank you, Abdo', copy_me: true })
    await arrive(page(ids.draft))
    expect(bare(view.toasts())).toContain('INV-0013 is on its way to mona@example.com.')
  })

  it('writes to the client in the language of the invoice', async () => {
    const view = await openPage(`/app/invoices/${ids.draft}/send`, verified())
    expect(view.field('message')).toBe('Hello,\nHere is the invoice for A small shop.\nThank you, Abdo')
  })

  it('can be sent by hand: it takes its number, and the PDF is offered', async () => {
    const api = verified()
    const view = await openPage(send, api)
    await view.press('send-myself')
    await arrive(new RegExp(`${ids.draft}(\\?ready=1)?$`))
    expect(api.calls('POST', `/invoices/${ids.draft}/issue`)).toHaveLength(1)
    expect(api.calls('POST', `/invoices/${ids.draft}/send`)).toHaveLength(0)
    expect(bare(view.text('invoice-ready'))).toContain('INV-0013 is ready.')
    // Cancelled, it is not for sending any more.
    await view.press('invoice-more')
    await view.inDialog('confirm')
    expect(bare(view.text('invoice-hero'))).toContain('Cancelled.')
    expect(view.has('invoice-ready')).toBe(false)
  })

  it('needs the own email address of the sender confirmed first', async () => {
    const api = new InvoicingApi()
    api.user = { ...shell.user, email_verified: false }
    const view = await openPage(send, api)
    expect(view.text('verify')).toContain('Confirm your own email first')
    await view.press('verify-resend')
    expect(api.calls('POST', '/auth/email/resend')).toHaveLength(1)
    expect(view.text('verify')).toContain('Look in your inbox')
    await view.fill({ to: 'mona@example.com' })
    await view.submit('send-form')
    expect(view.path()).toBe(send)
    expect(view.field('to')).toBe('mona@example.com')
  })

  it('says how many can be sent when that is reached', async () => {
    const api = verified()
    api.on('POST', '/invoices/*/send', fail(429, 'rate_limited', { retry_after: 1800 }))
    const view = await openPage(send, api)
    await view.fill({ to: 'mona@example.com' })
    await view.submit('send-form')
    expect(view.text('form-error')).toContain('10 in an hour')
  })

  it('says so when no mail can go to that address, also to the one the client has', async () => {
    const api = verified()
    api.on('POST', '/invoices/*/send', fail(422, 'validation_failed', { fields: { to: ['No mail can be sent to this address.'] } }))
    const view = await openPage(`${page(ids.twelve)}/send`, api)
    await view.submit('send-form')
    expect(view.wrapper.text()).toContain('No mail can be sent to this address.')
    expect((document.activeElement as HTMLInputElement).name).toBe('to')
    expect(view.field('to')).toBe('accounts@delta.example')
  })

  const withStage = (can = data.canOf.draft) => data.invoice(ids.draft, [data.item('Launch', '1', 1_500_000, 1_500_000, { milestone_id: projectIds.launch })], { status: 'draft', project: { id: projectIds.website, name: 'Website redesign' }, can })
  const held = { ...data.canOf.draft, issue: false, send: false }

  it('is for who may change the project when a stage of it is on the draft', async () => {
    const api = verified()
    api.putInvoice(withStage(held))
    const view = await openPage(send, api)
    expect(view.text('no-send')).toContain('only somebody who may change the project can send it')
  })

  it('is not offered on the page of such a draft, with the reason', async () => {
    const api = verified()
    api.putInvoice(withStage(held))
    const view = await openPage(page(ids.draft), api)
    expect(view.has('invoice-send')).toBe(false)
    expect(view.text('held-by-stage')).toContain('take the stage off')
  })

  it('says why when that changed meanwhile', async () => {
    const api = verified()
    api.putInvoice(withStage())
    const view = await openPage(`/app/invoices/${ids.draft}/send`, api)
    api.projects = api.projects.map((project) => ({ ...project, can: { update: false, delete: false } }))
    await view.press('send-myself')
    expect(view.wrapper.text()).toContain('فلا يرسلها إلا من يمكنه تعديل المشروع')
  })

  it('went out after all when only the answer got lost', async () => {
    const api = verified()
    const view = await openPage(send, api)
    await view.fill({ to: 'mona@example.com' })
    loseAnswers('POST', `/invoices/${ids.draft}/send`)
    await view.submit('send-form')
    await arrive(page(ids.draft))
    expect(view.toasts()).toContain('is on its way')
  })

  it('does not say that when nobody knows, and keeps the message', async () => {
    const api = verified()
    api.on('POST', '/invoices/*/send', fail(504, 'server_error'))
    const view = await openPage(send, api)
    await view.fill({ to: 'mona@example.com', message: 'My own words' })
    await view.submit('send-form')
    expect(view.text('unsure')).toContain('may have been sent')
    expect(view.field('message')).toBe('My own words')
  })

  it('shows nothing to send when there is nothing to pay', async () => {
    const api = verified()
    api.putInvoice(data.invoice(ids.draft, [data.item('Free', '1', 0, 0)], { status: 'draft' }))
    const view = await openPage(send, api)
    expect(view.has('nothing-to-pay')).toBe(true)
    expect(view.get('send-email').attributes('disabled')).toBeDefined()
  })

  it('sends one again without a word about its number', async () => {
    const view = await openPage(`${page(ids.twelve)}/send`, verified())
    expect(bare(view.wrapper.get('h1').text())).toBe('Send INV-0012 again')
    expect(view.has('what-happens')).toBe(false)
    expect(view.field('to')).toBe('accounts@delta.example')
  })

  it('is not for who may not, nor for one that is cancelled', async () => {
    const view = await openPage(`${page(ids.eight)}/send`, verified())
    expect(view.text('no-send')).toContain('cancelled')
  })
})

describe('one invoice', () => {
  it('says who owes what until when, and what happened', async () => {
    const view = await openPage(page(ids.twelve), new InvoicingApi())
    expect(bare(view.text('invoice-hero'))).toMatch(/Delta Marketing owes you.*20,000.*to be paid by 14 Jan 2027, in 23 days/)
    expect(bare(view.text('sheet'))).toMatch(/Extra programming.*Hours in December.*12\.50.*400.*5,000/)
    expect(view.get('invoice-project').get('a').attributes('href')).toBe(`/en/app/projects/${projectIds.website}`)
    expect(bare(view.text('invoice-history'))).toMatch(/Emailed to the client.*accounts@delta\.example.*Today, .*Made.*by you/i)
    expect(view.text('invoice-payments')).toContain('Nothing has been paid yet.')
  })

  it('says how late it is, in Arabic too', async () => {
    const view = await openPage(`/app/invoices/${ids.eleven}`, new InvoicingApi())
    expect(bare(view.text('invoice-hero'))).toMatch(/لك عند Delta Marketing.*كان يُدفع قبل 11 ديسمبر 2026، متأخرة 11 يومًا/)
  })

  it('records a payment for all that is left', async () => {
    const api = new InvoicingApi()
    const view = await openPage(page(ids.twelve), api)
    await view.press('invoice-pay')
    expect(bare(view.dialog().text())).toMatch(/INV-0012 · Delta Marketing.*All that is left/)
    expect(view.get('payment-save').text()).toContain('20,000')
    const balances = api.calls('GET', '/accounts').length
    await view.submit('payment-form')
    expect(api.calls('POST', `/invoices/${ids.twelve}/pay`)[0]!.body).toMatchObject({ amount: egp(2_000_000), occurred_on: '2026-12-22', status: 'posted' })
    expect(bare(view.text('invoice-hero'))).toContain('Delta Marketing paid all of it')
    expect(bare(view.toasts())).toContain('EGP 20,000 is recorded.')
    expect(view.has('invoice-pay')).toBe(false)
    expect(document.activeElement).not.toBe(document.body)
    expect(api.calls('GET', '/accounts').length).toBeGreaterThan(balances)
  })

  it('records a part, and no more than is left', async () => {
    const api = new InvoicingApi()
    const view = await openPage(page(ids.ten), api)
    await view.press('invoice-pay')
    await view.fill({ amount: '10001' })
    expect(bare(view.dialog().text())).toContain('Only EGP 10,000 is left to pay.')
    await view.submit('payment-form')
    expect(api.calls('POST', `/invoices/${ids.ten}/pay`)).toHaveLength(0)
    await view.fill({ amount: '4000', occurred_on: '2026-12-25' })
    expect(view.has('ahead')).toBe(true)
    await view.submit('payment-form')
    expect(api.calls('POST', `/invoices/${ids.ten}/pay`)[0]!.body).toMatchObject({ amount: egp(400_000), status: 'pending' })
    expect(bare(view.text('invoice-hero'))).toMatch(/EGP 8,000 of EGP 18,000 is paid.*EGP 4,000 is recorded and waits/)
  })

  it('knows a payment that was recorded after all', async () => {
    const api = new InvoicingApi()
    const view = await openPage(page(ids.twelve), api)
    await view.press('invoice-pay')
    loseAnswers('POST', `/invoices/${ids.twelve}/pay`)
    await view.submit('payment-form')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(bare(view.text('invoice-hero'))).toContain('paid all of it')
  })

  it('keeps what is typed when nobody knows, and records it once', async () => {
    const api = new InvoicingApi()
    const view = await openPage(page(ids.twelve), api)
    await view.press('invoice-pay')
    api.on('POST', '/invoices/*/pay', fail(504, 'server_error'))
    await view.fill({ amount: '500' })
    await view.submit('payment-form')
    expect(view.dialog().get('[data-testid="unsure"]').text()).toContain('may have been recorded')
    expect(view.field('amount')).toBe('500')
    await view.submit('payment-form')
    const [first, second] = api.calls('POST', `/invoices/${ids.twelve}/pay`)
    expect(second!.headers['idempotency-key']).toBe(first!.headers['idempotency-key'])
  })

  it('opens its PDF with the workspace of the page', async () => {
    const api = new InvoicingApi()
    const view = await openPage(page(ids.twelve), api)
    const tab = { opener: {} as unknown, location: { replace: vi.fn() }, close: vi.fn() }
    vi.spyOn(window, 'open').mockReturnValue(tab as never)
    vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:invoice')
    await view.press('invoice-pdf')
    expect(api.calls('GET', `/invoices/${ids.twelve}/pdf`)[0]!.headers['x-workspace-id']).toBe(shell.ids.personal)
    expect(tab.location.replace).toHaveBeenCalledWith('blob:invoice')
    expect(tab.opener).toBeNull()
  })

  it('closes the tab again when there is no PDF, and says why', async () => {
    const api = new InvoicingApi()
    api.on('GET', '/invoices/*/pdf', fail(503, 'service_unavailable'))
    const view = await openPage(page(ids.twelve), api)
    const tab = { opener: null, location: { replace: vi.fn() }, close: vi.fn() }
    vi.spyOn(window, 'open').mockReturnValue(tab as never)
    await view.press('invoice-pdf')
    expect(tab.close).toHaveBeenCalled()
    expect(view.toasts().length).toBeGreaterThan(5)
  })

  it('is cancelled after a question', async () => {
    const api = new InvoicingApi()
    const view = await openPage(page(ids.twelve), api)
    await view.press('invoice-more')
    expect(bare(view.dialog().text())).toMatch(/Cancel INV-0012\?.*owes nothing for it any more/)
    await view.inDialog('confirm')
    expect(bare(view.text('invoice-hero'))).toContain('Cancelled.')
    expect(view.has('invoice-more')).toBe(false)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('says why it is not cancelled while something is paid', async () => {
    const api = new InvoicingApi()
    const view = await openPage(page(ids.ten), api)
    await view.press('invoice-more')
    expect(view.dialog().text()).toContain('Take the payments off first')
    expect(view.dialog().find('[data-testid="confirm"]').exists()).toBe(false)
  })

  it('says so too when it was paid meanwhile', async () => {
    const api = new InvoicingApi()
    const view = await openPage(page(ids.twelve), api)
    await view.press('invoice-more')
    api.putInvoice({ ...api.invoices[1]!, status: 'partial', paid: egp(100), can: data.canOf.partial })
    await view.inDialog('confirm')
    expect(view.dialog().text()).toContain('Take the payments off first')
  })

  it('is deleted while it is a draft', async () => {
    const view = await openPage(page(ids.draft), new InvoicingApi())
    expect(view.get('invoice-edit').attributes('href')).toBe(`${page(ids.draft)}/edit`)
    expect(view.text('sheet-stamp')).toBe('Draft')
    await view.press('invoice-more')
    await view.inDialog('confirm')
    await arrive('/en/app/invoices')
    expect(shownIds(view)).not.toContain(ids.draft)
    expect(view.toasts()).toContain('The draft was deleted.')
  })

  it('is only to be read for a viewer', async () => {
    const view = await openPage(page(ids.twelve), invoiceViewer())
    expect(view.has('sheet')).toBe(true)
    expect(view.has('invoice-pdf')).toBe(true)
    for (const gone of ['invoice-pay', 'invoice-send', 'invoice-edit', 'invoice-more', 'pay-again']) expect(view.has(gone)).toBe(false)
    expect(view.get('invoice-project').find('a').exists()).toBe(false)
  })

  it('says when it is gone', async () => {
    const view = await openPage(page('01jinv00000000000000000099'), new InvoicingApi())
    expect(view.has('gone')).toBe(true)
  })
})

describe('the home page', () => {
  it('has what clients owe, the first day first, and leads to a new one', async () => {
    const view = await openPage('/en/app', new InvoicingApi())
    const widget = view.get('invoices-widget')
    expect(widget.findAll('[data-invoice-id]').map((item) => item.attributes('data-invoice-id'))).toEqual([ids.eleven, ids.ten, ids.twelve])
    expect(bare(widget.text())).toMatch(/42,000.*EGP 12,000 late.*was due 11 Dec 2026.*11 days late.*10,000.*of EGP 18,000/)
    expect(view.wrapper.get('[data-testid="quick-actions"]').html()).toContain('href="/en/app/invoices/new"')
  })
})
