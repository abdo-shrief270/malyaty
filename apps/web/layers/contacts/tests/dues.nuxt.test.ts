import { afterEach, describe, expect, it, vi } from 'vitest'
import { useDueFilter } from '#imports'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { useFakeUploads } from '../../attachments/tests/support/fake-upload'
import * as data from './fixtures/contacts'
import { ContactsApi, viewer } from './support/contacts-api'
import { arrive, go, holdAnswers, loseAnswers, openPage, pause, toShop, type Page } from './support/view'

// What is owed: the list, one amount, and the form, under /app/dues.
isolateTests()
afterEach(() => vi.restoreAllMocks())

const { ids } = data
const path = '/en/app/dues'
const of = (id: string) => `${path}/${id}`
const only = (...keys: string[]) => new ContactsApi(keys)
const withoutFiles = () => only(...data.contactKeys, ...data.dueKeys)

/** Chooses a contact, as somebody typing would. */
const choose = async (view: Page, name: string) => {
  await view.get('contact-picker').setValue(name)
  await pause()
  await view.get('contact-picker').trigger('keydown', { key: 'Enter' })
  await settle()
}
const fillNew = async (view: Page) => {
  await view.wrapper.get('input[value="receivable"]').setValue(true)
  await choose(view, 'احمد')
  await view.fill({ title: 'Lunch', amount: '120.50' })
}
const attach = async (view: Page, ...names: string[]) => {
  vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:test/1')
  vi.spyOn(URL, 'revokeObjectURL').mockReturnValue()
  const input = view.get('file-input')
  const files = names.map((name) => new File(['picture'], name, { type: 'image/jpeg' }))
  Object.defineProperty(input.element, 'files', { value: files, configurable: true })
  await input.trigger('change')
  await settle()
}
const keyOf = (request: { headers: Record<string, string> } | undefined) => request?.headers['idempotency-key']

describe('the list', () => {
  it('is in the navigation for who may see it, without the contacts', async () => {
    const view = await openPage('/en/app', only('dues.view'))
    expect(view.wrapper.findAll('a[href="/en/app/dues"]').length).toBeGreaterThan(0)
    expect(view.wrapper.findAll('a[href="/en/app/contacts"]')).toHaveLength(0)
  })

  it('has the two directions apart, the late ones first and marked in words', async () => {
    const view = await openPage(path, new ContactsApi())
    expect(view.rows('due')).toEqual([ids.kitchen, ids.invoice, ids.website, ids.dinner])
    expect(view.asked('/dues')).toMatchObject({ sort: 'due_on', 'filter[status]': 'open,partial' })
    const late = view.row('due', ids.kitchen).text()
    expect(late).toContain('Late')
    expect(late).toMatch(/2,500.* of .*10,000.* paid/)
    expect(late).toContain('7,500')
    expect(view.row('due', ids.dinner).text()).toContain('no date')
    expect(view.row('due', ids.dinner).text()).not.toContain('Late')
    await view.press('direction-payable')
    expect(view.rows('due')).toEqual([ids.paper])
    expect(view.get('direction-payable').attributes('aria-pressed')).toBe('true')
  })

  it('shows the totals of the API, and names the currencies that are not in them', async () => {
    const api = new ContactsApi()
    api.rates = { EGP: 1 }
    const view = await openPage(path, api)
    // 7,500 + 18,500 + 450.50; the dollars are named, not added.
    expect(view.text('direction-receivable')).toContain('26,450.50')
    expect(view.text('direction-receivable')).not.toContain('about')
    expect(view.text('direction-payable')).toContain('2,200')
    expect(view.get('direction-receivable').get('[data-testid="without"]').text()).toBe('Without USD: no exchange rate')
    expect(view.get('direction-payable').find('[data-testid="without"]').exists()).toBe(false)
  })

  it('names what is missing in both directions, and shows no zero where nothing could be converted', async () => {
    const api = new ContactsApi()
    api.rates = { EGP: 1 }
    api.dues = [...api.dues.filter((item) => item.direction === 'receivable'), data.due(ids.paper, ids.delta, 'Paper', { direction: 'payable', amount: data.usd(100) })]
    const view = await openPage(path, api)
    // The other one is pressed.
    expect(view.get('direction-payable').attributes('aria-pressed')).toBe('false')
    expect(view.text('direction-payable')).toMatch(/^You owe ?No total: no exchange rate for USD$/)
    expect(view.text('direction-receivable')).toContain('Without USD: no exchange rate')
  })

  it('shows a zero where there is nothing', async () => {
    const api = new ContactsApi()
    api.dues = []
    const view = await openPage(path, api)
    expect(view.text('direction-payable')).toMatch(/EGP ?0$/)
    expect(view.has('without')).toBe(false)
  })

  it('says that a total holds other currencies', async () => {
    const view = await openPage(path, new ContactsApi())
    expect(view.text('direction-receivable')).toContain('71,450.50')
    expect(view.text('direction-receivable')).toContain('about')
    expect(view.has('converted')).toBe(true)
  })

  it('filters by status, by what is late, by kind, contact and day', async () => {
    const view = await openPage(path, new ContactsApi())
    await view.press('late-only')
    expect(view.rows('due')).toEqual([ids.kitchen])
    await view.press('late-only')
    await view.wrapper.get('select[name="status"]').setValue('settled')
    await settle()
    expect(view.rows('due')).toEqual([ids.settled])
    expect(view.has('late-only')).toBe(false)
    await view.wrapper.get('select[name="status"]').setValue('owed')

    await view.press('more-filters')
    await view.wrapper.get('select[name="kind"]').setValue('invoice')
    await settle()
    expect(view.rows('due')).toEqual([ids.invoice])
    expect(view.text('more-filters')).toBe('More filters (1)')
    await view.wrapper.get('select[name="kind"]').setValue('')
    await choose(view, 'delta')
    expect(view.rows('due')).toEqual([ids.invoice, ids.website])
    expect(view.path()).toBe(path)
    await view.wrapper.get('input[name="from"]').setValue('2027-01-01')
    await pause()
    expect(view.rows('due')).toEqual([ids.website])
    await view.wrapper.get('input[name="to"]').setValue('2026-12-31')
    await pause()
    expect(view.wrapper.text()).toContain('This is before the first day.')
    await view.use('show-all')
    expect(view.rows('due')).toHaveLength(4)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('counts nothing for amounts that were cancelled', async () => {
    const view = await openPage(path, new ContactsApi())
    await view.wrapper.get('select[name="status"]').setValue('cancelled')
    await settle()
    expect(view.rows('due')).toEqual([ids.forgiven])
    expect(view.row('due', ids.forgiven).text()).toContain('Cancelled')
    expect(view.has('direction-total')).toBe(false)
  })

  it('stands without the contacts: no filter by contact, and nothing to add', async () => {
    const api = only(...data.dueKeys)
    const view = await openPage(path, api)
    expect(view.rows('due')).toHaveLength(4)
    expect(view.row('due', ids.website).text()).toContain('Delta Marketing')
    expect(view.has('add-due')).toBe(false)
    await view.press('more-filters')
    expect(view.has('contact-picker')).toBe(false)
    expect(api.requests.some((request) => request.path.startsWith('/contacts'))).toBe(false)
  })

  it('has words for nobody who owes anything', async () => {
    const api = new ContactsApi()
    api.dues = []
    const view = await openPage(path, api)
    expect(view.wrapper.text()).toContain('Nobody owes you anything.')
    await view.press('direction-payable')
    expect(view.wrapper.text()).toContain('You owe nobody anything.')
  })

  it('can be loaded again after a failure', async () => {
    const working = new ContactsApi()
    const api = new ContactsApi().on('GET', '/dues', fail(500, 'server_error'))
    const view = await openPage(path, api)
    api.on('GET', '/dues', () => working.handle('GET', '/api/v1/dues?sort=due_on', {}, null))
    await view.retry()
    expect(view.rows('due').length).toBeGreaterThan(0)
  })

  it('is closed without the permission, and asks for nothing', async () => {
    const api = only('contacts.view')
    const view = await openPage(path, api)
    expect(view.has('no-access')).toBe(true)
    expect(api.calls('GET', '/dues')).toHaveLength(0)
  })

  it('keeps its filters while one amount is looked at, and drops them with the workspace', async () => {
    const view = await openPage(path, new ContactsApi())
    await view.press('direction-payable')
    await go(of(ids.paper))
    await go(path)
    expect(view.rows('due')).toEqual([ids.paper])
    await toShop()
    expect(useDueFilter().value.direction).toBe('receivable')
  })
})

describe('the page of one', () => {
  it('says what is left, what was paid, when, and for what', async () => {
    const view = await openPage(of(ids.kitchen), new ContactsApi())
    expect(view.text('due-direction')).toMatch(/منى عادل.* owes you/)
    expect(view.text('due-remaining')).toContain('7,500')
    expect(view.text('due-paid')).toMatch(/^Paid.*2,500/)
    expect(view.text('due-left')).toMatch(/^Left.*7,500/)
    expect(view.has('due-waiting')).toBe(false)
    expect(view.text('due-day')).toContain('Dec')
    expect(view.text('due-status')).toContain('Late')
    expect(view.get('due-contact').attributes('href')).toBe(`/en/app/contacts/${ids.mona}`)
    // Something was paid: it cannot be cancelled or deleted.
    expect(view.has('due-edit')).toBe(true)
    expect(view.has('due-cancel')).toBe(false)
    expect(view.has('due-delete')).toBe(false)
  })

  it('names the contact without a link where contacts are closed', async () => {
    const view = await openPage(of(ids.kitchen), only('dues.view'))
    expect(view.text('due-contact')).toBe('منى عادل')
    expect(view.get('due-contact').attributes('href')).toBeUndefined()
  })

  it('says that one of another record is changed there', async () => {
    const view = await openPage(of(ids.invoice), new ContactsApi())
    expect(view.text('due-origin')).toContain('comes from another record (Invoice)')
    expect(view.text('due-origin')).toContain('changed, cancelled and deleted there')
    for (const button of ['due-edit', 'due-cancel', 'due-reopen', 'due-delete']) expect(view.has(button)).toBe(false)
    expect(view.has('due-invoice')).toBe(false)
  })

  it('leads from the amount of an invoice to the invoice, for who may see it', async () => {
    const view = await openPage(of(ids.invoice), new ContactsApi([...data.allKeys, 'invoicing.view']))
    expect(view.get('due-invoice').attributes('href')).toMatch(/^\/en\/app\/invoices\/01/)
  })

  it.each<[string, string, string[], string | null]>([
    ['a loan', 'open-loan', ['people_ledger.view'], `/en/app/people/loans/${ids.dinner}`],
    ['a loan, for who may not see it,', 'due-loan', [], null],
    ['a shared expense', 'due-split', ['shared_expenses.view'], '/en/app/shared-expenses/01jsplit'],
    ['a shared expense, for who may not see it,', 'due-split', [], null],
  ])('leads to the record behind it: %s', async (name, link, keys, to) => {
    const api = new ContactsApi([...data.allKeys, ...keys])
    const due = data.dues.find((item) => item.id === ids.dinner)!
    api.dues = [name.startsWith('a loan') ? { ...due, kind: 'loan' } : { ...due, kind: 'shared_expense', origin: { type: 'shared_expense', id: '01jsplit' } }]
    const view = await openPage(of(due.id), api)
    if (to) expect(view.get(link).attributes('href')).toBe(to)
    else expect(view.has(link)).toBe(false)
  })

  it('is not deleted while it is a loan whose money moved, and leads to where that is cancelled', async () => {
    const api = new ContactsApi([...data.allKeys, 'people_ledger.view'])
    const loan = { ...data.dues.find((item) => item.id === ids.dinner)!, kind: 'loan' as const }
    api.dues = [{ ...loan, can: { ...loan.can, delete: false } }]
    const view = await openPage(of(loan.id), api)
    expect(view.has('due-delete')).toBe(false)
    // That nobody owes it any more is something else.
    expect(view.has('due-cancel')).toBe(true)
    expect(view.text('due-loan')).toContain('you can cancel it there if it was a mistake')
    expect(view.has('open-loan')).toBe(true)
  })

  it('says what to do instead when the API needs it, and offers it no more', async () => {
    const words = 'Cancel the loan instead: that takes the money back too.'
    const api = new ContactsApi().on('DELETE', '/dues/*', fail(409, 'due_in_use', { module: 'people_ledger' }, words))
    const view = await openPage(of(ids.dinner), api)
    api.dues = api.dues.map((item) => (item.id === ids.dinner ? { ...item, can: { ...item.can, delete: false } } : item))
    await view.press('due-delete')
    await view.inDialog('confirm')
    expect(view.dialog().text()).toContain(words)
    expect(view.has('due-delete')).toBe(false)
  })

  it('has nothing to change for who may only look', async () => {
    const view = await openPage(of(ids.dinner), viewer())
    expect(view.text('due-notes')).toBe('He pays on Sunday.')
    for (const button of ['due-edit', 'due-cancel', 'due-delete']) expect(view.has(button)).toBe(false)
  })

  it('is cancelled after asking, and can be owed again', async () => {
    const api = new ContactsApi()
    const view = await openPage(of(ids.dinner), api)
    await view.use('due-cancel')
    expect(view.dialog().text()).toContain('no longer owed?')
    await view.inDialog('confirm')
    expect(api.calls('PATCH', `/dues/${ids.dinner}`)[0]?.body).toEqual({ is_cancelled: true })
    expect(view.text('due-status')).toBe('Cancelled')
    expect(view.text('due-direction')).toMatch(/owed you/)
    expect(document.activeElement).not.toBe(document.body)
    await view.use('due-reopen')
    expect(api.calls('PATCH', `/dues/${ids.dinner}`)[1]?.body).toEqual({ is_cancelled: false })
    expect(view.has('due-cancel')).toBe(true)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('is deleted after asking', async () => {
    const view = await openPage(of(ids.dinner), new ContactsApi())
    await view.press('due-delete')
    await view.inDialog('confirm')
    await arrive(path)
    expect(view.rows('due')).not.toContain(ids.dinner)
  })

  it('says what changed when something was paid meanwhile', async () => {
    const api = new ContactsApi().on('DELETE', '/dues/*', fail(409, 'due_has_payments'))
    const view = await openPage(of(ids.dinner), api)
    api.dues = api.dues.map((item) => (item.id === ids.dinner ? { ...item, settled: data.egp(5000), remaining: data.egp(40050), status: 'partial', can: { update: true, cancel: false, delete: false } } : item))
    await view.press('due-delete')
    await view.inDialog('confirm')
    expect(view.dialog().text()).toContain('Something was paid of this amount')
    expect(view.text('due-paid')).toContain('50')
  })

  it.each(['cancel', 'delete'])('notices that the %s was done though its answer got lost', async (what) => {
    const view = await openPage(of(ids.dinner), new ContactsApi())
    const net = loseAnswers(what === 'delete' ? 'DELETE' : 'PATCH', `/dues/${ids.dinner}`)
    await view.press(`due-${what}`)
    await view.inDialog('confirm')
    if (what === 'delete') await arrive(path)
    else expect(view.text('due-status')).toBe('Cancelled')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    net.stop()
  })

  it('says when it is gone', async () => {
    const view = await openPage(of('01jnothing0000000000000001'), new ContactsApi())
    expect(view.text('gone')).toContain('This amount is not here any more.')
  })

  it('does not name in one workspace what was done late in another', async () => {
    const view = await openPage(of(ids.dinner), new ContactsApi())
    const net = holdAnswers('DELETE', `/dues/${ids.dinner}`)
    await view.press('due-delete')
    await view.inDialog('confirm')
    await toShop()
    const before = view.path()
    await net.release()
    expect(view.path()).toBe(before)
    expect(view.toasts()).not.toContain('deleted')
    net.stop()
  })
})

describe('noting an amount', () => {
  it('sends it once with a key of its own, and opens it', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await fillNew(view)
    await view.fill({ due_on: '2027-01-05', notes: ' At the club ' })
    await view.submit('due-form')
    const [request, ...others] = api.calls('POST', '/dues')
    expect(others).toHaveLength(0)
    expect(request?.body).toEqual({ contact_id: ids.ahmed, direction: 'receivable', title: 'Lunch', amount: { amount: 12050, currency: 'EGP' }, due_on: '2027-01-05', notes: 'At the club' })
    expect(keyOf(request)).toMatch(/^[0-9a-f]{32}$/)
    await arrive(/\/en\/app\/dues\/01jnew/)
    expect(view.toasts()).toContain('The amount was added.')
  })

  it('starts with the contact and the direction it was opened with', async () => {
    const view = await openPage(`${path}/new?contact=${ids.mona}&direction=payable`, withoutFiles())
    expect((view.get('contact-picker').element as HTMLInputElement).value).toBe('منى عادل')
    expect((view.wrapper.get('input[value="payable"]').element as HTMLInputElement).checked).toBe(true)
    expect(view.get('back').attributes('href')).toBe(`/en/app/contacts/${ids.mona}`)
  })

  it('works when the contact it was opened with is gone or archived', async () => {
    const view = await openPage(`${path}/new?contact=${ids.old}`, withoutFiles())
    expect((view.get('contact-picker').element as HTMLInputElement).value).toBe('')
    expect(view.has('due-form')).toBe(true)
  })

  it('says what is missing, and goes to the first of it', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await view.submit('due-form')
    const text = view.text('due-form')
    for (const sentence of ['Choose who owes whom.', 'Choose a contact.', 'Write what it is for.', 'Write the amount.']) expect(text).toContain(sentence)
    expect(document.activeElement?.getAttribute('name')).toBe('direction')
    expect(api.calls('POST', '/dues')).toHaveLength(0)
    await fillNew(view)
    await view.fill({ amount: '0' })
    await view.submit('due-form')
    expect(view.text('due-form')).toContain('more than zero')
  })

  it('says who will see it, unless nobody else is there', async () => {
    const api = withoutFiles()
    const alone = await openPage(`${path}/new`, api)
    expect(alone.has('due-shared')).toBe(false)
  })

  it('says who will see it in a personal workspace with others', async () => {
    const api = withoutFiles()
    const mine = api.capabilities[shell.ids.personal]!
    api.capabilities[shell.ids.personal] = { ...mine, limits: { ...mine.limits, members: { used: 2, limit: 5, period: null } } }
    const view = await openPage(`${path}/new`, api)
    expect(view.text('due-shared')).toContain('Everybody in this workspace who may see money owed')
  })

  it('keeps the key over a lost answer, so that it is recorded once', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await fillNew(view)
    const net = loseAnswers('POST', '/dues')
    await view.submit('due-form')
    expect(view.text('due-unsure')).toContain('may have been added')
    expect(view.field('title')).toBe('Lunch')
    expect(document.activeElement).not.toBe(document.body)
    net.stop()
    await view.submit('due-form')
    const [first, second] = api.calls('POST', '/dues')
    expect(keyOf(second)).toBe(keyOf(first))
    expect(api.dues.filter((item) => item.title === 'Lunch')).toHaveLength(1)
    await arrive(/\/en\/app\/dues\/01jnew/)
  })

  it('still says that it may be recorded when the corrected one is refused', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await fillNew(view)
    const net = loseAnswers('POST', '/dues')
    await view.submit('due-form')
    net.stop()
    api.on('POST', '/dues', fail(422, 'validation_failed', { fields: { title: ['This is too long.'] } }))
    await view.fill({ title: 'Dinner' })
    await view.submit('due-form')
    expect(view.text('due-form')).toContain('This is too long.')
    expect(view.text('due-unsure')).toContain('may have been added')
  })

  it('takes a new key for what was corrected', async () => {
    const api = withoutFiles().on('POST', '/dues', fail(422, 'validation_failed', { fields: { title: ['This is too long.'] } }))
    const view = await openPage(`${path}/new`, api)
    await fillNew(view)
    await view.submit('due-form')
    expect(view.text('due-form')).toContain('This is too long.')
    expect(document.activeElement?.getAttribute('name')).toBe('title')
    await view.fill({ title: 'Dinner' })
    await view.submit('due-form')
    const [first, second] = api.calls('POST', '/dues')
    expect(keyOf(second)).not.toBe(keyOf(first))
  })

  it('has a way on when the API keeps answering that it failed', async () => {
    const api = withoutFiles().on('POST', '/dues', fail(500, 'server_error'))
    const view = await openPage(`${path}/new`, api)
    await fillNew(view)
    await view.submit('due-form')
    expect(view.get('look-in-list').attributes()).toMatchObject({ href: path, target: '_blank' })
    await view.submit('due-form')
    await view.press('save-as-new')
    const keys = api.calls('POST', '/dues').map(keyOf)
    expect(keys[1]).toBe(keys[0])
    expect(keys[2]).not.toBe(keys[0])
  })

  it('waits for a first attempt that is still running, and is recorded once', async () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-22T09:00:00Z') })
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await fillNew(view)
    const net = loseAnswers('POST', '/dues')
    await view.submit('due-form')
    net.stop()
    api.on('POST', '/dues', fail(409, 'idempotency_in_progress'))
    // Again and again, for as long as a request can take.
    for (const seconds of [2, 30, 85]) {
      vi.setSystemTime(Date.now() + seconds * 1000)
      await view.submit('due-form')
      expect(view.text('due-unsure')).toContain('still being saved')
      expect(view.has('look-in-list')).toBe(true)
      expect(view.has('save-as-new')).toBe(false)
      expect(view.field('title')).toBe('Lunch')
      expect(view.get('due-save').attributes('disabled')).toBeUndefined()
    }
    expect(new Set(api.calls('POST', '/dues').map(keyOf)).size).toBe(1)
  })

  it('has a way on when the first attempt broke down and holds its key', async () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-22T09:00:00Z') })
    const api = withoutFiles().on('POST', '/dues', fail(409, 'idempotency_in_progress'))
    const view = await openPage(`${path}/new`, api)
    await fillNew(view)
    await view.submit('due-form')
    expect(view.has('save-as-new')).toBe(false)
    vi.setSystemTime(Date.now() + 121_000)
    await view.submit('due-form')
    await view.press('save-as-new')
    const keys = api.calls('POST', '/dues').map(keyOf)
    expect(keys[1]).toBe(keys[0])
    expect(keys[2]).not.toBe(keys[0])
    // The new one waits for itself again.
    expect(view.has('save-as-new')).toBe(false)
  })

  it('offers no second one after the answer of a proxy that heard nothing', async () => {
    const view = await openPage(`${path}/new`, withoutFiles().on('POST', '/dues', fail(504, 'server_error')))
    await fillNew(view)
    await view.submit('due-form')
    expect(view.text('due-unsure')).toContain('Press "Add" again as it is')
    expect(view.has('save-as-new')).toBe(false)
  })

  it('asks before what was typed is left behind', async () => {
    const view = await openPage(`${path}/new`, withoutFiles())
    await view.fill({ title: 'Lunch' })
    await view.press('due-cancel')
    expect(view.path()).toBe(`${path}/new`)
    await view.get('unsaved').get('[data-testid="cancel"]').trigger('click')
    await settle()
    expect(view.field('title')).toBe('Lunch')
    await view.press('due-cancel')
    await view.get('unsaved').get('[data-testid="confirm"]').trigger('click')
    await arrive(path)
  })

  it('says so when another workspace is opened over it, and sends nothing there', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ title: 'Lunch' })
    await toShop()
    expect(view.toasts()).toContain('What you typed was not saved.')
    expect(api.calls('POST', '/dues')).toHaveLength(0)
  })

  it('adds a contact on the way', async () => {
    const api = withoutFiles()
    const view = await openPage(`${path}/new`, api)
    await view.fill({ title: 'Lunch' })
    await choose(view, 'Karim')
    const form = document.querySelector<HTMLFormElement>('dialog[open] form')!
    // Somebody they know, in a personal workspace.
    expect(form.querySelector<HTMLInputElement>('[name="is_person"]')!.checked).toBe(true)
    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()
    expect((view.get('contact-picker').element as HTMLInputElement).value).toBe('Karim')
    expect(view.field('title')).toBe('Lunch')
    expect(api.calls('POST', '/dues')).toHaveLength(0)
  })

  it.each([['dues.view', 'dues.create'], ['contacts.view', 'dues.view'], ['contacts.view', 'dues.create']])('is closed with only %s and %s', async (...keys) => {
    const view = await openPage(`${path}/new`, only(...keys))
    expect(view.has('no-access')).toBe(true)
    expect(view.has('due-form')).toBe(false)
  })
})

describe('files with a new amount', () => {
  it('offers none to who may not add files', async () => {
    const view = await openPage(`${path}/new`, withoutFiles())
    expect(view.wrapper.find('input[type="file"]').exists()).toBe(false)
  })

  it('sends them after the amount is saved, and then opens it', async () => {
    const api = new ContactsApi()
    const uploads = useFakeUploads(api)
    const view = await openPage(`${path}/new`, api)
    await fillNew(view)
    await attach(view, '1.jpg', '2.jpg')
    expect(uploads.all).toHaveLength(0)
    await view.submit('due-form')
    await arrive(/\/en\/app\/dues\/01jnew/)
    const added = api.dues.at(-1)!
    expect(uploads.all.map((upload) => upload.body.attachable_id)).toEqual([added.id, added.id])
    expect(added.attachments).toHaveLength(2)
    expect(api.calls('POST', '/dues')).toHaveLength(1)
  })

  it('does not save the amount again when a file did not arrive', async () => {
    const api = new ContactsApi().on('POST', '/attachments', fail(503, 'service_unavailable'))
    useFakeUploads(api)
    const view = await openPage(`${path}/new`, api)
    await fillNew(view)
    await attach(view, '1.jpg')
    await view.submit('due-form')
    expect(view.has('due-files')).toBe(true)
    expect(view.has('due-form')).toBe(false)
    expect(view.text('due-files')).toContain('Only its files are left.')
    expect(document.activeElement).not.toBe(document.body)
    // Leaving now loses a file: asked first.
    await view.press('due-open')
    expect(view.get('unsaved').get('[data-testid="cancel"]').text()).toBe('Stay here')
    expect(view.text('unsaved')).toContain('some of its files have not arrived')
    await view.get('unsaved').get('[data-testid="cancel"]').trigger('click')
    await settle()
    const working = new ContactsApi()
    api.on('POST', '/attachments', ({ body }) => working.handle('POST', '/api/v1/attachments', {}, JSON.stringify(body)))
    await view.press('retry-upload')
    await arrive(/\/en\/app\/dues\/01jnew/)
    expect(api.calls('POST', '/dues')).toHaveLength(1)
  })
})

describe('changing an amount', () => {
  const edit = (id: string) => `${of(id)}/edit`

  it('sends only what is different', async () => {
    const api = new ContactsApi()
    const view = await openPage(edit(ids.dinner), api)
    expect(view.field('title')).toBe('Dinner on Thursday')
    await view.fill({ amount: '500', notes: '' })
    await view.submit('due-form')
    expect(api.calls('PATCH', `/dues/${ids.dinner}`)[0]?.body).toEqual({ amount: { amount: 50000, currency: 'EGP' }, notes: null })
    await arrive(of(ids.dinner))
    expect(view.text('due-remaining')).toContain('500')
  })

  it('keeps what the payments are about once something was paid', async () => {
    const api = new ContactsApi()
    const view = await openPage(edit(ids.kitchen), api)
    expect(view.text('due-fixed')).toContain('are fixed')
    expect(view.get('contact-picker').attributes('disabled')).toBeDefined()
    expect(view.wrapper.get('fieldset').attributes('disabled')).toBeDefined()
    await view.fill({ amount: '2000' })
    await view.submit('due-form')
    expect(view.text('due-form')).toMatch(/2,500.* was paid of it, so it cannot be less\./)
    expect(api.calls('PATCH', `/dues/${ids.kitchen}`)).toHaveLength(0)
    await view.fill({ amount: '3000' })
    await view.submit('due-form')
    expect(api.calls('PATCH', `/dues/${ids.kitchen}`)[0]?.body).toEqual({ amount: { amount: 300000, currency: 'EGP' } })
  })

  it('shows it when something was paid while it was being changed', async () => {
    const api = new ContactsApi().on('PATCH', '/dues/*', fail(409, 'due_has_payments'))
    const view = await openPage(edit(ids.dinner), api)
    await view.fill({ title: 'Dinner' })
    await view.wrapper.get('input[value="payable"]').setValue(true)
    api.dues = api.dues.map((item) => (item.id === ids.dinner ? { ...item, settled: data.egp(5000), status: 'partial' } : item))
    await view.submit('due-form')
    expect(view.text('due-form-error')).toContain('Something was paid of this amount')
    expect(view.has('due-fixed')).toBe(true)
    expect(view.field('title')).toBe('Dinner')
    expect((view.wrapper.get('input[value="receivable"]').element as HTMLInputElement).checked).toBe(true)
  })

  it('sees that a change was made though no answer came', async () => {
    const view = await openPage(edit(ids.dinner), new ContactsApi())
    await view.fill({ title: 'Dinner' })
    const net = loseAnswers('PATCH', `/dues/${ids.dinner}`)
    await view.submit('due-form')
    await arrive(of(ids.dinner))
    net.stop()
  })

  it('says when it cannot know', async () => {
    const api = new ContactsApi()
    const view = await openPage(edit(ids.dinner), api)
    await view.fill({ title: 'Dinner' })
    api.on('PATCH', '/dues/*', fail(500, 'server_error'))
    await view.submit('due-form')
    expect(view.text('due-unsure')).toContain('your changes may not be saved')
    expect(view.has('save-as-new')).toBe(false)
    expect(view.field('title')).toBe('Dinner')
  })

  it('says what became of the typed text when the right to change it goes away', async () => {
    const api = new ContactsApi().on('PATCH', '/dues/*', fail(403, 'forbidden'))
    const view = await openPage(edit(ids.dinner), api)
    await view.fill({ title: 'Dinner' })
    api.dues = api.dues.map((item) => ({ ...item, can: { update: false, cancel: false, delete: false } }))
    await view.submit('due-form')
    expect(view.has('no-change')).toBe(true)
    expect(view.path()).toBe(edit(ids.dinner))
    expect(view.toasts()).toContain('What you typed was not saved.')
  })

  it('changes nothing of another record, or without the permission', async () => {
    const other = await openPage(edit(ids.invoice), new ContactsApi())
    expect(other.has('due-form')).toBe(false)
    expect(other.has('due-origin')).toBe(true)
  })

  it('is closed to who may only look', async () => {
    const view = await openPage(edit(ids.dinner), viewer())
    expect(view.has('no-change')).toBe(true)
    expect(view.has('due-form')).toBe(false)
  })
})

it('has nobody\'s name, number or notes in an address or in the browser', async () => {
  const api = withoutFiles()
  const log = [vi.spyOn(console, 'log'), vi.spyOn(console, 'warn'), vi.spyOn(console, 'error')]
  const view = await openPage(`${path}/new?contact=${ids.ahmed}`, api)
  await view.wrapper.get('input[value="receivable"]').setValue(true)
  await view.fill({ title: 'Secret title', amount: '10', notes: 'Secret note' })
  await view.submit('due-form')
  await arrive(/\/en\/app\/dues\/01jnew/)
  const kept = JSON.stringify([{ ...window.localStorage }, { ...window.sessionStorage }, document.cookie, window.history.state, view.path(), log.map((spy) => spy.mock.calls.map(String))])
  for (const secret of ['Secret', 'أحمد', '01001234567', 'ahmed@']) expect(kept).not.toContain(secret)
  expect(api.requests.filter(({ query }) => /Secret|أحمد/.test(query.toString()))).toEqual([])
})

it('speaks Arabic', async () => {
  const view = await openPage('/app/dues', new ContactsApi())
  expect(view.wrapper.get('h1').text()).toBe('لك وعليك')
  expect(view.row('due', ids.kitchen).text()).toContain('متأخر')
})
