import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { holdAnswers, leave, loseAnswers, onFixtureDay, openPage, toShop, type Page } from '../../transactions/tests/support/view'
import * as data from './fixtures/time'
import { everyKey, TimeApi, timeViewer } from './support/time-api'

// Time worked: noting it, the week by day, changing and deleting, what is on no invoice yet, and the widget.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids, website } = data
const bare = (text: string) => text.replace(/[\u2066-\u2069]/g, '').replace(/\u00a0/g, ' ').replace(/\s+/g, ' ')
const shownIds = (view: Page) => view.wrapper.findAll('[data-time-id]').map((item) => item.attributes('data-time-id'))
const row = (view: Page, id: string) => view.wrapper.get(`[data-time-id="${id}"]`)
const day = (view: Page, date: string) => bare(view.wrapper.get(`[data-day="${date}"]`).text())
const openEntry = (view: Page, id: string) => view.click(row(view, id).get('[data-testid="time-open"]').element)
const choose = (view: Page, name: string) => view.pick(view.get('project-picker').element, name, true)
const page = '/en/app/time'
const withInvoices = () => new TimeApi([...everyKey, 'invoicing.view', 'invoicing.create'])

describe('this week', () => {
  it('is there by day, with who worked and the invoice', async () => {
    const view = await openPage(page, withInvoices())
    expect(shownIds(view)).toEqual([ids.layout, ids.call, ids.menu, ids.survey])
    expect(day(view, '2026-12-22')).toMatch(/^Today ?4 h 15 min.*Home page layout.*Website redesign.*3 h 30 min.*Call with the client.*45 min.*Not paid for/)
    expect(day(view, '2026-12-20')).toMatch(/^Sunday, .*3 h.*Menu app.*Nadia/)
    expect(row(view, ids.layout).text()).not.toContain('Omar')
    expect(row(view, ids.survey).get('[data-testid="time-invoice"]').text()).toContain('INV-0012')
    expect(row(view, ids.survey).find('[data-testid="time-open"]').exists()).toBe(false)
    expect(bare(view.text('time-totals'))).toMatch(/This week.*8 h 15 min.*Not invoiced yet.*8 h.*worth EGP 3,200.*This month.*9 h 45 min/)
  })

  it('has the weeks before it in the address', async () => {
    const api = new TimeApi()
    const view = await openPage(page, api)
    expect(view.has('week-after')).toBe(false)
    await view.press('week-before')
    expect(view.path()).toBe('/en/app/time?week=2026-12-12')
    expect(shownIds(view)).toEqual([ids.before])
    await view.press('week-after')
    expect(view.path()).toBe(page)
    expect(shownIds(view)).toContain(ids.layout)
  })

  it('reads in Arabic', async () => {
    const view = await openPage('/app/time', withInvoices())
    expect(day(view, '2026-12-22')).toMatch(/^اليوم ?4 س 15 د.*بدون أجر/)
    expect(view.text('invoice-hours')).toContain('فاتورة بـ 8 س')
  })

  it('has everything of one project, with the way back to it', async () => {
    const view = await openPage(`${page}?project=${website.id}`, new TimeApi())
    expect(shownIds(view)).toEqual([ids.layout, ids.call, ids.survey, ids.before])
    expect(view.wrapper.get('h1').text()).toContain('Website redesign')
    expect((view.get('project-picker').element as HTMLInputElement).value).toContain('Website redesign')
    expect(view.get('time-all-projects').attributes('href')).toBe(page)
  })

  it('can be tried again', async () => {
    const api = new TimeApi()
    const handler = fail(503, 'server_error')
    const good = new TimeApi()
    api.on('GET', '/time-entries', handler)
    const view = await openPage(page, api)
    api.on('GET', '/time-entries', (request) => good.handle('GET', `/api/v1/time-entries?${request.query}`, request.headers, null))
    await view.retry()
    expect(shownIds(view)).toContain(ids.layout)
  })

  it('has nothing to change for who may only look, and no word about invoices without them', async () => {
    const view = await openPage(page, timeViewer())
    expect(shownIds(view)).toHaveLength(4)
    for (const gone of ['time-form', 'time-open', 'invoice-hours', 'open-worth']) expect(view.has(gone)).toBe(false)
    expect(view.text('time-totals')).not.toContain('Not invoiced yet')
  })

  it('says no worth to who may not see projects', async () => {
    const view = await openPage(page, new TimeApi([...everyKey.filter((key) => !key.startsWith('projects.')), 'invoicing.view']))
    expect(view.text('time-totals')).toContain('Not invoiced yet')
    expect(view.has('open-worth')).toBe(false)
  })

  it('asks for nothing where the module is off', async () => {
    const api = new TimeApi(everyKey.filter((key) => !key.startsWith('time_tracking.')))
    const view = await openPage(page, api)
    expect(view.wrapper.text()).toContain('does not include this page')
    expect(api.calls('GET', '/time-entries')).toHaveLength(0)
  })

  it('shows nothing of one workspace in the next, also when an answer comes late', async () => {
    const api = new TimeApi()
    const view = await openPage(page, api)
    const held = holdAnswers('GET', '/time-entries')
    await view.press('week-before')
    held.stop()
    api.entries = []
    await toShop()
    await held.release()
    expect(shownIds(view)).toEqual([])
  })
})

describe('time that is on no invoice', () => {
  it('asks for which project, when there are several', async () => {
    const view = await openPage(page, withInvoices())
    expect(view.text('invoice-hours')).toContain('Invoice 8 h')
    await view.press('invoice-hours')
    expect(view.dialog().findAll('[data-invoice-project]').map((item) => bare(item.text()))).toEqual(['Website redesign5 h', 'Menu app3 h'])
    expect(view.dialog().get('a').attributes('href')).toContain(`/app/invoices/new?project=${website.id}&hours=all`)
  })
})

describe('adding', () => {
  it('needs a project and how long, and keeps the project for the next one', async () => {
    const api = new TimeApi()
    const view = await openPage(page, api)
    await view.submit('time-form')
    expect(view.text('time-form')).toContain('Choose the project.')
    expect(view.text('time-form')).toContain('How long did you work?')
    await choose(view, 'Menu')
    await view.fill({ hours: '1', minutes: '15', note: ' Checkout ' })
    await view.submit('time-form')
    expect(api.calls('POST', '/time-entries').map((call) => call.body)).toEqual([{ project_id: data.menuApp.id, worked_on: '2026-12-22', minutes: 75, note: 'Checkout', billable: true }])
    expect(day(view, '2026-12-22')).toContain('Checkout')
    expect(bare(view.text('time-totals'))).toContain('9 h 30 min')
    expect(view.field('hours')).toBe('')
    expect((view.get('project-picker').element as HTMLInputElement).value).toContain('Menu app')
    expect(document.activeElement).not.toBe(document.body)
  })

  it('takes no day to come', async () => {
    const view = await openPage(`${page}?project=${website.id}`, new TimeApi())
    await view.fill({ day: '2026-12-23', hours: '1' })
    await view.submit('time-form')
    expect(view.text('time-form')).toContain('Choose today or a day before.')
  })

  it('says that it may be there when no answer came, and shows it below', async () => {
    const view = await openPage(`${page}?project=${website.id}`, new TimeApi())
    await view.fill({ hours: '2', note: 'Twice?' })
    loseAnswers('POST', '/time-entries')
    await view.submit('time-form')
    expect(view.text('time-unsure')).toContain('could not tell')
    expect(view.field('note')).toBe('Twice?')
    expect(day(view, '2026-12-22')).toContain('Twice?')
  })

  it('puts what the API refuses next to its field', async () => {
    const api = new TimeApi()
    api.on('POST', '/time-entries', fail(422, 'validation_failed', { fields: { minutes: ['Too long.'] } }))
    const view = await openPage(`${page}?project=${website.id}`, api)
    await view.fill({ hours: '2' })
    await view.submit('time-form')
    expect(view.text('time-form')).toContain('Too long.')
    expect((document.activeElement as HTMLInputElement).name).toBe('minutes')
  })

  it('asks before what is typed goes away', async () => {
    const view = await openPage(page, new TimeApi())
    await view.fill({ note: 'Half a day' })
    await leave('/en/app/projects')
    expect(view.path()).toBe(page)
    expect(view.text('unsaved')).toContain('not saved')
  })
})

describe('changing', () => {
  it('sends only what is different', async () => {
    const api = new TimeApi()
    const view = await openPage(page, api)
    await openEntry(view, ids.layout)
    const form = view.dialog()
    expect((form.get('[name="hours"]').element as HTMLInputElement).value).toBe('3')
    await form.get('[name="hours"]').setValue('4')
    await form.get('form').trigger('submit')
    await settle()
    expect(api.calls('PATCH', `/time-entries/${ids.layout}`)[0]!.body).toEqual({ minutes: 270 })
    expect(bare(row(view, ids.layout).text())).toContain('4 h 30 min')
    expect(document.activeElement?.closest('[data-time-id]')?.getAttribute('data-time-id')).toBe(ids.layout)
  })

  it('says that it went on an invoice meanwhile, and shows it so', async () => {
    const api = new TimeApi()
    const view = await openPage(page, api)
    await openEntry(view, ids.layout)
    api.entries = api.entries.map((entry) => (entry.id === ids.layout ? { ...entry, is_invoiced: true, invoice: data.entries[3]!.invoice, can: { update: false, delete: false } } : entry))
    await view.dialog().get('[name="hours"]').setValue('4')
    await view.dialog().get('form').trigger('submit')
    await settle()
    expect(view.toasts()).toContain('This time is on an invoice.')
    expect(row(view, ids.layout).text()).toContain('INV-0012')
  })

  it('deletes after a question', async () => {
    const api = new TimeApi()
    const view = await openPage(page, api)
    await openEntry(view, ids.call)
    await view.inDialog('time-delete')
    expect(bare(view.dialog().text())).toContain('45 min on Website redesign will be gone')
    await view.inDialog('confirm')
    expect(shownIds(view)).not.toContain(ids.call)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('takes one that somebody else deleted as deleted', async () => {
    const api = new TimeApi()
    const view = await openPage(page, api)
    await openEntry(view, ids.call)
    await view.inDialog('time-delete')
    api.entries = api.entries.filter((entry) => entry.id !== ids.call)
    await view.inDialog('confirm')
    expect(view.toasts()).toContain('The time was deleted.')
  })
})

describe('the home page', () => {
  it('has the hours of the week and leads here to add more', async () => {
    const view = await openPage('/en/app', new TimeApi([...everyKey, 'invoicing.view']))
    expect(bare(view.text('time-widget'))).toMatch(/Hours this week.*8 h 15 min.*8 h not invoiced yet/)
    expect(view.wrapper.get('[data-testid="quick-actions"]').html()).toContain('href="/en/app/time"')
  })
})
