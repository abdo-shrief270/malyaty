import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { ForecastMovement, SafeToSpend } from '#layers/forecast/app/types/forecast'
import type { ScheduledOccurrence } from '#layers/scheduled/app/types/scheduled'
import * as shell from '../../../tests/fixtures/data'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { everyKey } from '../../transactions/tests/support/transactions-api'
import { arrive, go, loseAnswers, onFixtureDay, openPage, pause } from '../../transactions/tests/support/view'
import * as data from './fixtures/scheduled'
import { ScheduledApi } from './support/scheduled-api'

// What repeats: the list and what waits, one of them with its days, the form, and the widget of the home page.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids, egp } = data
type View = Awaited<ReturnType<typeof openPage>>
const bare = (text: string) => text.replace(/[\u2066-\u2069]/g, '').replace(/\u00a0/g, ' ').replace(/\s+/g, ' ')
const day = (view: View, id: string) => view.wrapper.get(`[data-occurrence-id="${id}"]`)
const pressIn = async (view: View, id: string, testId: string) => {
  await day(view, id).get(`[data-testid="${testId}"]`).trigger('click')
  await settle()
}
const dialog = (view: View) => view.wrapper.get('dialog[open]')
const daysIn = (view: View, testId: string) => view.get(testId).findAll('[data-occurrence-id]').map((row) => row.attributes('data-occurrence-id'))
const fill = async (view: View, values: Record<string, string>) => {
  for (const [name, value] of Object.entries(values)) await view.wrapper.get(`form [name="${name}"]`).setValue(value)
  await settle()
}
const submit = async (view: View, testId: string) => {
  await view.get(testId).trigger('submit')
  await settle()
}
const withoutKeys = (...keys: string[]) => new ScheduledApi([...everyKey, ...data.scheduledKeys].filter((key) => !keys.includes(key)))

describe('the list', () => {
  it('has what waits first, and money out and in apart', async () => {
    const view = await openPage('/en/app/scheduled', new ScheduledApi())
    expect(daysIn(view, 'waiting')).toEqual([ids.rentLate, ids.powerToday])
    expect(bare(day(view, ids.rentLate).text())).toContain('Late')
    expect(bare(day(view, ids.powerToday).text())).toContain('about')
    const outflow = bare(view.text('items-outflow'))
    expect(outflow).toContain('Every month · next on 1 Dec 2026 · Salary')
    expect(outflow).toContain('Every 30 days')
    expect(outflow).toContain('Paused')
    expect(bare(view.text('items-inflow'))).toMatch(/Salary.*\+/)
  })

  it('says it in Arabic with the words for its numbers', async () => {
    const api = new ScheduledApi()
    api.items = [1, 2, 3, 11, 100].map((interval) => data.item(`${interval}`, 'x', { schedule: { ...data.items[0]!.schedule, interval } }))
    const view = await openPage('/app/scheduled', api)
    const text = bare(view.text('items-outflow'))
    for (const words of ['كل شهر ·', 'كل شهرين ·', 'كل 3 أشهر ·', 'كل 11 شهرًا ·', 'كل 100 شهر ·']) expect(text).toContain(words)
  })

  it('offers to add the first one', async () => {
    const api = new ScheduledApi()
    api.items = []
    api.occurrences = []
    const view = await openPage('/en/app/scheduled', api)
    expect(view.wrapper.text()).toContain('Add something that repeats')
  })

  it('offers a viewer nothing to add', async () => {
    const viewer = withoutKeys('scheduled.create')
    viewer.items = []
    viewer.occurrences = []
    const other = await openPage('/en/app/scheduled', viewer)
    expect(other.wrapper.text()).toContain('Nothing repeats yet.')
    expect(other.wrapper.text()).not.toContain('Add something that repeats')
  })

  it('shows nothing where the module is off, and asks for nothing', async () => {
    const api = withoutKeys(...data.scheduledKeys)
    const view = await openPage('/en/app/scheduled', api)
    expect(view.has('waiting')).toBe(false)
    expect(api.calls('GET', '/scheduled-items')).toHaveLength(0)
    expect(view.wrapper.find('nav a[href$="/scheduled"]').exists()).toBe(false)
  })

  it('can be tried again', async () => {
    const api = new ScheduledApi()
    const { items } = api
    let isDown = true
    const list = (request: { query: URLSearchParams }) => (isDown ? fail(503, 'server_error') : { status: 200, body: { data: items.filter((item) => item.direction === request.query.get('filter[direction]')), meta: { next_cursor: null } } })
    api.on('GET', '/scheduled-items', list)
    const view = await openPage('/en/app/scheduled', api)
    expect(view.has('items-outflow')).toBe(false)
    isDown = false
    await view.get('error-state').get('button').trigger('click')
    await settle()
    expect(view.has('items-outflow')).toBe(true)
  })
})

describe('saying that it happened', () => {
  it('records the plan with the day it shows, and the row goes', async () => {
    const api = new ScheduledApi()
    const view = await openPage('/en/app/scheduled', api)
    await pressIn(view, ids.rentLate, 'occurrence-confirm')
    expect(bare(dialog(view).text())).toContain('Rent: paid')
    await submit(view, 'confirm-form')
    expect(api.calls('POST', `/scheduled-occurrences/${ids.rentLate}/confirm`).map(({ body }) => body)).toEqual([{ occurred_on: '2026-12-01' }])
    expect(daysIn(view, 'waiting')).toEqual([ids.powerToday])
    expect(view.text('toasts')).toContain('Recorded as paid.')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
  })

  it('takes what was different', async () => {
    const api = new ScheduledApi()
    const view = await openPage('/en/app/scheduled', api)
    await pressIn(view, ids.powerToday, 'occurrence-confirm')
    expect(bare(dialog(view).text())).toContain('Enter what it really was')
    await fill(view, { amount: '712.50', occurred_on: '2026-12-20' })
    await submit(view, 'confirm-form')
    expect(api.calls('POST', `/scheduled-occurrences/${ids.powerToday}/confirm`)[0]!.body).toEqual({ amount: egp(71_250), occurred_on: '2026-12-20' })
  })

  it('refuses a day that has not come and an empty amount', async () => {
    const api = new ScheduledApi()
    const view = await openPage('/en/app/scheduled', api)
    await pressIn(view, ids.rentLate, 'occurrence-confirm')
    await fill(view, { amount: '', occurred_on: '2026-12-23' })
    await submit(view, 'confirm-form')
    expect(bare(dialog(view).text())).toContain('Choose today or an earlier day.')
    expect(dialog(view).findAll('[aria-invalid="true"]')).toHaveLength(2)
    expect(api.calls('POST', `/scheduled-occurrences/${ids.rentLate}/confirm`)).toHaveLength(0)
  })

  it('says so when it waits for approval', async () => {
    const api = new ScheduledApi()
    api.needsApproval = true
    const view = await openPage('/en/app/scheduled', api)
    await pressIn(view, ids.rentLate, 'occurrence-confirm')
    await submit(view, 'confirm-form')
    expect(view.text('toasts')).toContain('It waits for approval')
  })

  it('shows the list as it is now when somebody else was first', async () => {
    const api = new ScheduledApi()
    const view = await openPage('/en/app/scheduled', api)
    api.on('POST', `/scheduled-occurrences/${ids.rentLate}/confirm`, fail(409, 'occurrence_not_open'))
    await pressIn(view, ids.rentLate, 'occurrence-confirm')
    api.occurrences = api.occurrences.filter((item) => item.id !== ids.rentLate)
    await submit(view, 'confirm-form')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(view.text('toasts')).toContain('API message for occurrence_not_open')
    expect(daysIn(view, 'waiting')).toEqual([ids.powerToday])
  })

  it('asks before typed amounts go away, and keeps them when the feature is paused', async () => {
    const api = new ScheduledApi()
    const view = await openPage('/en/app/scheduled', api)
    await pressIn(view, ids.powerToday, 'occurrence-confirm')
    const cancel = async () => {
      await dialog(view).get('[data-testid="cancel"]').trigger('click')
      await settle()
    }
    // Nothing typed, nothing to ask.
    await cancel()
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    await pressIn(view, ids.powerToday, 'occurrence-confirm')
    await fill(view, { amount: '712.50' })
    await cancel()
    expect(view.get('unsaved').attributes('open')).toBeDefined()
    await view.get('unsaved').get('[data-testid="cancel"]').trigger('click')
    await settle()
    const workspace = api.workspaces[0]!.id
    const before = api.capabilities[workspace]!
    api.capabilities[workspace] = { ...before, modules: { ...before.modules, scheduled: { state: 'unavailable', reason: 'paused' } } }
    api.on('POST', `/scheduled-occurrences/${ids.powerToday}/confirm`, fail(503, 'module_paused', { module: 'scheduled' }))
    await submit(view, 'confirm-form')
    expect(view.find('paused-notice').exists()).toBe(true)
    expect((view.get('confirm-form').get('[name="amount"]').element as HTMLInputElement).value).toBe('712.50')
  })

  it('stays open after a lost answer', async () => {
    const view = await openPage('/en/app/scheduled', new ScheduledApi())
    await pressIn(view, ids.rentLate, 'occurrence-confirm')
    const lost = loseAnswers('POST', `/scheduled-occurrences/${ids.rentLate}/confirm`)
    await submit(view, 'confirm-form')
    lost.stop()
    expect(view.text('confirm-unsure')).toContain('not recorded twice')
  })
})

describe('one of them', () => {
  const page = `/en/app/scheduled/${ids.rent}`

  it('shows what it is, the days to come and what was', async () => {
    const view = await openPage(page, new ScheduledApi())
    expect(bare(view.text('item-facts'))).toMatch(/How often ?Every month/)
    expect(daysIn(view, 'coming')).toEqual([ids.rentLate, ids.rentNext, ids.rentLater])
    // The first one that has not come can be paid ahead; later ones can only be left out.
    expect(day(view, ids.rentNext).find('[data-testid="occurrence-confirm"]').exists()).toBe(true)
    expect(day(view, ids.rentLater).find('[data-testid="occurrence-confirm"]').exists()).toBe(false)
    expect(day(view, ids.rentLater).find('[data-testid="occurrence-skip"]').exists()).toBe(true)
    expect(daysIn(view, 'past')).toEqual([ids.rentPaid, ids.rentSkipped])
    // What really moved, not the plan.
    expect(bare(day(view, ids.rentPaid).text())).toContain('8,100')
  })

  it('skips a day and brings it back', async () => {
    const view = await openPage(page, new ScheduledApi())
    await pressIn(view, ids.rentNext, 'occurrence-skip')
    expect(bare(dialog(view).text())).toContain('Skip Rent on 1 Jan 2027?')
    await dialog(view).get('[data-testid="confirm"]').trigger('click')
    await settle()
    expect(daysIn(view, 'past')).toContain(ids.rentNext)
    await pressIn(view, ids.rentNext, 'occurrence-reopen')
    expect(daysIn(view, 'coming')).toContain(ids.rentNext)
  })

  it('is paused, started again and deleted', async () => {
    const api = new ScheduledApi()
    const view = await openPage(page, api)
    await view.press('item-pause')
    expect(view.text('item-status')).toContain('This is paused')
    expect(view.wrapper.find('[data-testid="occurrence-confirm"]').exists()).toBe(false)
    await view.press('item-resume')
    expect(view.has('item-status')).toBe(false)
    await view.press('item-delete')
    await dialog(view).get('[data-testid="confirm"]').trigger('click')
    await arrive('/en/app/scheduled')
    expect(api.calls('DELETE', `/scheduled-items/${ids.rent}`)).toHaveLength(1)
  })

  it('has only the buttons the API allows', async () => {
    const api = new ScheduledApi()
    api.items = api.items.map((item) => ({ ...item, can: { update: false, pause: false, resume: false, delete: false } }))
    api.occurrences = api.occurrences.map((item) => ({ ...item, can: { confirm: false, skip: false, reopen: false } }))
    const view = await openPage(page, api)
    for (const testId of ['item-edit', 'item-pause', 'item-delete', 'occurrence-confirm', 'occurrence-skip', 'occurrence-reopen']) expect(view.has(testId), testId).toBe(false)
    await go(`${page}/edit`)
    expect(view.has('no-change')).toBe(true)
  })

  it('says why the app could not record it', async () => {
    const api = new ScheduledApi()
    api.occurrences = api.occurrences.map((item) => (item.id === ids.rentLate ? { ...item, problem: 'account_archived' } : item))
    const view = await openPage(page, api)
    expect(view.text('occurrence-problem')).toContain('its account is archived')
  })

  it('is gone when it was deleted', async () => {
    const view = await openPage('/en/app/scheduled/none', new ScheduledApi())
    expect(view.wrapper.text()).toContain('This is not here any more')
  })
})

describe('the form', () => {
  it('adds a salary with its name filled in', async () => {
    const api = new ScheduledApi()
    const view = await openPage('/en/app/scheduled/new', api)
    await view.wrapper.get('input[value="salary"]').setValue()
    await fill(view, { amount: '25000', day: '2026-12-27' })
    await submit(view, 'scheduled-form')
    const [sent] = api.calls('POST', '/scheduled-items')
    expect(sent!.body).toMatchObject({ kind: 'salary', title: 'Salary', amount: egp(2_500_000), posting_mode: 'confirm', schedule: { frequency: 'monthly', interval: 1, starts_on: '2026-12-27', ends_on: null, total_occurrences: null } })
    expect(sent!.headers['idempotency-key']).toBeTruthy()
    await arrive(/^\/en\/app\/scheduled\/01jnew/)
  })

  it('always asks about a bill that changes, and takes any rhythm and an end', async () => {
    const api = new ScheduledApi()
    const view = await openPage('/en/app/scheduled/new', api)
    await view.wrapper.get('input[value="auto"]').setValue()
    await view.wrapper.get('input[value="variable_bill"]').setValue()
    await settle()
    expect(view.wrapper.find('input[name="mode"]').exists()).toBe(false)
    await fill(view, { title: 'Water', amount: '90', often: 'other' })
    await fill(view, { interval: '٤٥', unit: 'custom', ends: 'after' })
    await fill(view, { times: '6' })
    await pause()
    expect(bare(view.text('preview'))).toContain('Next days: 22 Dec 2026 · 1 Feb 2027')
    expect(bare(view.text('preview'))).toContain('Days still to come: 6.')
    await submit(view, 'scheduled-form')
    expect(api.calls('POST', '/scheduled-items')[0]!.body).toMatchObject({ posting_mode: 'confirm', schedule: { frequency: 'custom', interval: 45, total_occurrences: 6 } })
  })

  it('says what is missing', async () => {
    const api = new ScheduledApi()
    const view = await openPage('/en/app/scheduled/new', api)
    await fill(view, { day: '2026-12-21', ends: 'on' })
    await submit(view, 'scheduled-form')
    const text = view.text('scheduled-form')
    for (const words of ['Write a name.', 'Choose today or a later day.']) expect(text).toContain(words)
    expect(api.calls('POST', '/scheduled-items')).toHaveLength(0)
    expect(document.activeElement?.getAttribute('name')).toBe('title')
  })

  it('sends only what is different, and keeps the days when only something else changes', async () => {
    const api = new ScheduledApi()
    const view = await openPage(`/en/app/scheduled/${ids.rent}/edit`, api)
    expect(view.wrapper.findAll('input[name="kind"]').map((input) => (input.element as HTMLInputElement).value)).toEqual(['recurring_expense', 'subscription', 'variable_bill'])
    await fill(view, { amount: '8500' })
    await submit(view, 'scheduled-form')
    expect(api.calls('PATCH', `/scheduled-items/${ids.rent}`)[0]!.body).toEqual({ amount: egp(850_000) })
    await arrive(`/en/app/scheduled/${ids.rent}`)

    await go(`/en/app/scheduled/${ids.rent}/edit`)
    await fill(view, { ends: 'on' })
    await fill(view, { ends_on: '2027-10-01' })
    await submit(view, 'scheduled-form')
    // Still counted from the very first day.
    expect(api.calls('PATCH', `/scheduled-items/${ids.rent}`)[1]!.body).toEqual({ schedule: { frequency: 'monthly', interval: 1, starts_on: '2026-10-01', ends_on: '2027-10-01', total_occurrences: null } })
  })

  it('counts only what is still to come of the days it keeps', async () => {
    const api = new ScheduledApi()
    const [rent] = api.items
    // The one in January is paid already.
    api.items = [{ ...rent!, schedule: { ...rent!.schedule, total_occurrences: 12, last_on: '2027-09-01', continues_on: '2027-02-01' } }]
    api.on('POST', '/scheduled-items/preview', () => ok({ data: { days: ['2027-01-01', '2027-02-01', '2027-03-01'], count: 12, last_on: '2027-09-01' } }))
    const view = await openPage(`/en/app/scheduled/${ids.rent}/edit`, api)
    await pause()
    expect(bare(view.text('preview'))).toContain('Next days: 1 Feb 2027 · 1 Mar 2027')
    expect(bare(view.text('preview'))).toContain('Days still to come: 8.')
  })

  it('begins anew on another day', async () => {
    const api = new ScheduledApi()
    const view = await openPage(`/en/app/scheduled/${ids.rent}/edit`, api)
    await fill(view, { day: '2027-01-05' })
    await submit(view, 'scheduled-form')
    expect(api.calls('PATCH', `/scheduled-items/${ids.rent}`)[0]!.body).toEqual({ schedule: { frequency: 'monthly', interval: 1, starts_on: '2027-01-05', ends_on: null, total_occurrences: null } })
  })

  it('warns before what was private is seen by others', async () => {
    const view = await openPage(`/en/app/scheduled/${ids.gym}/edit`, new ScheduledApi())
    expect(view.has('becomes-shared')).toBe(false)
    await view.account('account', 'Pocket')
    expect(view.has('becomes-shared')).toBe(true)
  })

  it('is not sent twice after a lost answer', async () => {
    const api = new ScheduledApi()
    const view = await openPage('/en/app/scheduled/new', api)
    await fill(view, { title: 'Rent', amount: '10' })
    const lost = loseAnswers('POST', '/scheduled-items')
    await submit(view, 'scheduled-form')
    lost.stop()
    expect(view.text('unsure')).toContain('not added twice')
    await submit(view, 'scheduled-form')
    const keys = api.calls('POST', '/scheduled-items').map(({ headers }) => headers['idempotency-key'])
    expect(keys).toHaveLength(2)
    expect(new Set(keys).size).toBe(1)
  })
})

describe('the home page', () => {
  it('has what is coming up, and records what is due from there', async () => {
    const api = new ScheduledApi()
    const own = api.capabilities[shell.ids.personal]!
    api.capabilities[shell.ids.personal] = { ...own, widgets: [{ key: 'upcoming', size: 'md' }] }
    const view = await openPage('/en/app', api)
    await vi.waitFor(() => expect(view.has('upcoming')).toBe(true))
    await settle()
    expect(daysIn(view, 'upcoming')).toEqual([ids.rentLate, ids.powerToday, ids.salaryNext])
    expect(view.text('upcoming-more')).toContain('1')
    expect(day(view, ids.salaryNext).find('button').exists()).toBe(false)
    await pressIn(view, ids.rentLate, 'occurrence-confirm')
    await submit(view, 'confirm-form')
    expect(daysIn(view, 'upcoming')).toEqual([ids.powerToday, ids.salaryNext, ids.rentNext])
  })

  it('has the movements of the forecast where the member sees it, and what waits keeps its buttons', async () => {
    const api = new ScheduledApi([...everyKey, ...data.scheduledKeys, 'forecast.view'])
    const own = api.capabilities[shell.ids.personal]!
    api.capabilities[shell.ids.personal] = { ...own, widgets: [{ key: 'upcoming', size: 'md' }] }
    const movement = (occurrence: ScheduledOccurrence): ForecastMovement => ({
      on: occurrence.due_on < data.today ? data.today : occurrence.due_on, planned_on: occurrence.due_on, direction: occurrence.item.direction === 'inflow' ? 'in' : 'out', amount: occurrence.amount, worth: occurrence.amount, group: 'bills', kind: occurrence.item.kind,
      title: occurrence.item.title, contact: null, account_id: null, record: occurrence.transaction ? { type: 'transaction', id: occurrence.transaction.id } : { type: 'scheduled_occurrence', id: occurrence.id }, scheduled_item_id: occurrence.item.id, is_estimate: false, counts: true,
    })
    const open = () => api.occurrences.filter((occurrence) => ['overdue', 'due', 'upcoming'].includes(occurrence.status)).map(movement)
    api.on('GET', '/safe-to-spend', () => ({
      body: { data: { amount: egp(1), in_accounts: egp(1), goes_out: egp(0), groups: [], until: { on: '2026-12-31', reason: 'month_end', title: null }, days: 10, per_day: egp(0), waiting_income: [], coming_up: open().slice(0, 5), missing_currencies: [] } satisfies SafeToSpend },
    }))
    // The scheduler made a transaction of one that is due, and the forecast has that from then on.
    api.occurrences = api.occurrences.map((occurrence) => (occurrence.id === ids.powerToday ? { ...occurrence, transaction: { id: ids.moved, status: 'pending', account_id: occurrence.item.account!.id, amount: occurrence.amount, occurred_on: occurrence.due_on } } : occurrence))
    const view = await openPage('/en/app', api)
    const row = (id: string) => view.wrapper.get(`[data-movement="${id}"]`)
    await vi.waitFor(() => expect(view.wrapper.findAll('[data-movement]')).toHaveLength(5))
    await settle()
    expect(bare(row(ids.rentLate).text())).toContain('Late')
    expect(row(ids.moved).find('[data-testid="occurrence-confirm"]').exists()).toBe(true)
    expect(row(ids.salaryNext).find('button').exists()).toBe(false)
    // The calendar is off here, so the way to all of them stays as it was.
    expect(view.get('see-all').attributes('href')).toBe('/en/app/scheduled')
    await row(ids.rentLate).get('[data-testid="occurrence-confirm"]').trigger('click')
    await settle()
    await submit(view, 'confirm-form')
    expect(view.wrapper.find(`[data-movement="${ids.rentLate}"]`).exists()).toBe(false)
  })
})
