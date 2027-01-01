import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests } from '../../../tests/support/nuxt'
import { wordsOf } from '../../budgets/tests/support/words'
import { arrive, go, leave, loseAnswers, onFixtureDay, openPage, toShop, type Page } from '../../transactions/tests/support/view'
import * as data from './fixtures/cost-centers'
import { costCenterViewer, CostCentersApi, everyKey } from './support/cost-centers-api'

// The page of a car, the list of several things, adding and changing one, and the widget of the home page.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids, egp } = data
const LIST = '/en/app/assets'
const CAR = `${LIST}/${ids.car}`
const textOf = (view: Page, testId: string) => wordsOf(view.get(testId))
const isOpen = (view: Page) => view.wrapper.find('dialog[open]').exists()
const shownIds = (view: Page) => view.wrapper.findAll('[data-asset-id]').map((row) => row.attributes('data-asset-id'))
const hasFocus = () => expect(document.activeElement).not.toBe(document.body)

describe('the only car', () => {
  it('opens in the place of the list, with everything from one answer', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    expect(textOf(view, 'asset-hero')).toBe('It cost you this year EGP 31,400 lately about EGP 2,617 a month, fuel and repairs included')
    expect(textOf(view, 'asset-tiles')).toBe('Fuel for 100 km 8.4 litres Fuel for one km EGP 1.26 Odometer 90,750 km')
    expect(view.wrapper.findAll('[data-testid="asset-reminders"] li').map((row) => wordsOf(row))).toEqual(['Oil change at 92,000 km in 1,250 km', 'Licence renewal 10 Feb 2027 in 50 days', 'Insurance 17 Feb 2027 EGP 18,000'])
    expect(view.wrapper.findAll('[data-testid="asset-fuel"] li').map((row) => wordsOf(row))).toEqual(['42 litres 20 Dec 2026 · 90,750 km EGP 630', '40 litres 7 Dec 2026 · 90,250 km EGP 600'])
    expect(textOf(view, 'asset-categories')).toMatch(/Fuel EGP 15,100 Repairs EGP 9,800 Licence EGP 3,500 Washing and parking EGP 3,000$/)
    expect(api.calls('GET', `/cost-centers/${ids.car}/summary`)).toHaveLength(1)
    expect([api.calls('GET', `/cost-centers/${ids.car}`), api.calls('GET', `/cost-centers/${ids.car}/logs`)]).toEqual([[], []])
  })

  it('reads in Arabic', async () => {
    const view = await openPage('/app/assets', new CostCentersApi())
    expect(textOf(view, 'asset-hero')).toMatch(/31,400 ج\.م .*2,617 ج\.م/)
    expect(textOf(view, 'asset-reminders')).toMatch(/92,000 كم.*1,250 كم.*50 يومًا/)
    expect(textOf(view, 'asset-fuel')).toMatch(/42 لترًا/)
  })

  it('leads to all its expenses, and to a new one', async () => {
    const view = await openPage(LIST, new CostCentersApi())
    const spent = new URL(view.get('see-costs').attributes('href')!, 'http://x')
    expect([spent.pathname, Object.fromEntries(spent.searchParams)]).toEqual(['/en/app/transactions', { type: 'expense', status: 'posted', cost_center: ids.car, from: '2026-01-01', to: '2026-12-31' }])
    expect(view.get('add-cost').attributes('href')).toBe(`/en/app/transactions/new?type=expense&cost_center=${ids.car}`)
  })

  it('speaks of this month when no whole one is behind it', async () => {
    const api = new CostCentersApi()
    api.costs = { [ids.car]: { ...data.costs, months: 0, average_per_month: null } }
    const view = await openPage(LIST, api)
    expect(textOf(view, 'asset-hero')).toContain('all of it this month')
    expect(textOf(view, 'asset-hero')).not.toContain('about')
  })

  it('says why a number is missing, and what to do when there is nothing yet', async () => {
    const api = new CostCentersApi()
    Object.assign(api, { costCenters: [{ ...data.car, odometer: null }], logs: {}, reminders: {}, costs: {} })
    const view = await openPage(LIST, api)
    expect(textOf(view, 'asset-tiles')).toMatch(/two full tanks.*Not written down yet/)
    expect([textOf(view, 'asset-hero'), textOf(view, 'no-reminders'), textOf(view, 'no-fuel')]).toEqual([expect.stringContaining('No cost is recorded for it this year.'), expect.stringContaining('Nothing to remember yet'), 'No fuel is written down yet.'])
    expect(view.has('see-costs')).toBe(false)
  })

  it('has nothing to press for a viewer', async () => {
    const view = await openPage(LIST, costCenterViewer())
    for (const button of ['add-log', 'add-cost', 'add-reminder', 'asset-edit', 'add-asset', 'log-open']) expect(view.has(button), button).toBe(false)
  })

  it('goes without the money for who may not see expenses', async () => {
    const api = new CostCentersApi(everyKey.filter((key) => !key.startsWith('transactions.')))
    const view = await openPage(LIST, api)
    expect(api.calls('GET', `/cost-centers/${ids.car}/summary`)).toHaveLength(0)
    expect([view.has('asset-hero'), view.has('asset-categories'), view.has('add-cost')]).toEqual([false, false, false])
    expect(textOf(view, 'asset-reminders')).toContain('Oil change')
    expect(textOf(view, 'asset-reminders')).not.toContain('Timing belt')
  })

  it('is not for who may not see it, and is not asked for', async () => {
    const api = new CostCentersApi(['transactions.view'])
    expect((await openPage(LIST, api)).has('no-access')).toBe(true)
    expect(api.calls('GET', '/cost-centers')).toHaveLength(0)
  })
})

describe('one of several', () => {
  it('stands in a list, without the archived ones', async () => {
    const view = await openPage(LIST, new CostCentersApi().withMore())
    expect(shownIds(view)).toEqual([ids.generator, ids.home, ids.car])
    expect(wordsOf(view.wrapper.get(`[data-asset-id="${ids.car}"]`))).toMatch(/^Car Car · Hyundai Elantra 2020 · .*90,750 km$/)
  })

  it('shows nothing of fuel and distance when it is no car', async () => {
    const view = await openPage(`${LIST}/${ids.home}`, new CostCentersApi().withMore())
    expect([view.has('asset-tiles'), view.has('asset-fuel'), view.has('add-log')]).toEqual([false, false, false])
    expect(textOf(view, 'add-cost')).toBe('Add a cost')
    await view.press('add-reminder')
    expect(view.wrapper.find('dialog[open] [name="odometer"]').exists()).toBe(false)
  })

  it('can be looked for again when it did not load, and says when it is gone', async () => {
    const api = new CostCentersApi()
    api.on('GET', '/cost-centers/*/summary', () => fail(500, 'server_error'))
    const view = await openPage(CAR, api)
    api.on('GET', '/cost-centers/*/summary', () => fail(404, 'not_found'))
    await view.retry()
    expect(view.wrapper.text()).toContain('This is not here any more.')
  })

  it('is among the archived ones when it is put away', async () => {
    const view = await openPage(`${LIST}?show=archived`, new CostCentersApi().withMore())
    expect(shownIds(view)).toEqual([ids.oldCar])
  })

  it('takes nothing new while it is archived, and comes back', async () => {
    const api = new CostCentersApi().withMore()
    const old = await openPage(`${LIST}/${ids.oldCar}`, api)
    expect([old.has('add-log'), old.has('add-cost'), old.has('add-reminder')]).toEqual([false, false, false])
    await old.press('asset-restore')
    expect(api.calls('PATCH', `/cost-centers/${ids.oldCar}`)[0]!.body).toEqual({ is_archived: false })
    expect(old.has('add-log')).toBe(true)
    hasFocus()
  })

  it('shows nothing of one workspace in the next', async () => {
    const api = new CostCentersApi().withMore()
    const view = await openPage(LIST, api)
    api.costCenters = [data.home, data.generator]
    await toShop()
    await go(LIST)
    expect(shownIds(view)).toEqual([ids.home, ids.generator])
  })
})

describe('adding and changing', () => {
  it.each([['leads to the form from an empty page', new CostCentersApi(), [`${LIST}/new`]], ['leads a viewer nowhere', costCenterViewer(), []]] as const)('%s', async (_what, api, links) => {
    api.costCenters = []
    const view = await openPage(LIST, api)
    expect(view.get('empty-state').findAll('a').map((link) => link.attributes('href'))).toEqual(links)
  })

  it('has no form for a viewer', async () => {
    expect((await openPage(`${LIST}/new`, costCenterViewer())).has('no-access')).toBe(true)
  })

  it('adds a car with its model and plate, and opens it', async () => {
    const api = new CostCentersApi()
    const view = await openPage(`${LIST}/new`, api)
    await view.submit('asset-form')
    expect(view.wrapper.text()).toContain('Write a name.')
    await view.fill({ name: ' Car ', model: 'Elantra', plate: '1234' })
    await view.submit('asset-form')
    expect(api.calls('POST', '/cost-centers')[0]!.body).toEqual({ type: 'vehicle', name: 'Car', plate: '1234', model: 'Elantra' })
    await arrive(new RegExp(`${LIST}/01jnew`))
  })

  it('has no plate for a home, and does not send one typed before', async () => {
    const api = new CostCentersApi()
    const view = await openPage(`${LIST}/new`, api)
    await view.fill({ name: 'Flat', plate: '1234' })
    await view.get('type-property').setValue(true)
    expect([view.wrapper.find('[name="plate"]').exists(), view.wrapper.find('[name="model"]').exists()]).toEqual([false, false])
    await view.submit('asset-form')
    expect(api.calls('POST', '/cost-centers')[0]!.body).toEqual({ type: 'property', name: 'Flat', plate: null, model: null })
  })

  it('says it may be there when no answer came', async () => {
    const view = await openPage(`${LIST}/new`, new CostCentersApi())
    await view.fill({ name: 'Car' })
    loseAnswers('POST', '/cost-centers')
    await view.submit('asset-form')
    expect(view.get('look-in-list').attributes('href')).toBe(`${LIST}?show=all`)
    expect(view.field('name')).toBe('Car')
  })

  it('asks before typed text is lost', async () => {
    const view = await openPage(`${LIST}/new`, new CostCentersApi())
    await view.fill({ name: 'Car' })
    await leave(LIST)
    expect(isOpen(view)).toBe(true)
    expect(view.path()).toBe(`${LIST}/new`)
  })

  it('sends only what changed, and finds a change whose answer got lost', async () => {
    const api = new CostCentersApi()
    const view = await openPage(`${CAR}/edit`, api)
    await view.fill({ name: 'The car' })
    loseAnswers('PATCH', `/cost-centers/${ids.car}`)
    await view.submit('asset-form')
    expect(api.calls('PATCH', `/cost-centers/${ids.car}`).map((call) => call.body)).toEqual([{ name: 'The car' }])
    await arrive(CAR)
  })

  it('cannot be deleted while it is in use, and is archived instead', async () => {
    const api = new CostCentersApi()
    const view = await openPage(`${CAR}/edit`, api)
    await view.press('asset-delete')
    await view.inDialog('confirm')
    expect(wordsOf(view.dialog())).toContain('Archive it instead.')
    await view.click(view.dialog().findAll('button').find((button) => wordsOf(button) === 'Cancel')!.element)
    await view.press('asset-archive')
    await view.inDialog('confirm')
    expect(api.calls('PATCH', `/cost-centers/${ids.car}`)[0]!.body).toEqual({ is_archived: true })
    await arrive(LIST)
  })

  it('tells who may not change it', async () => {
    const view = await openPage(`${CAR}/edit`, costCenterViewer())
    expect([view.has('no-change'), view.has('asset-form'), view.has('asset-delete')]).toEqual([true, false, false])
  })
})

describe('the widget', () => {
  const HOME = '/en/app'
  it('has what comes first, each leading to its car', async () => {
    const view = await openPage(HOME, new CostCentersApi())
    expect(textOf(view, 'asset-reminders-widget')).toMatch(/^Remember.*Oil change Car · at 92,000 km in 1,250 km/)
    expect(view.get('asset-reminders-widget').get('[data-reminder-id] a').attributes('href')).toBe(CAR)
    expect(view.has('more-reminders')).toBe(false)
  })

  it('says how many more there are', async () => {
    const api = new CostCentersApi()
    api.reminders = { [ids.car]: Array.from({ length: 8 }, (_, at) => ({ ...data.reminders[1]!, id: `01jcar${at}` })) }
    expect(textOf(await openPage(HOME, api), 'more-reminders')).toBe('and 3 more')
  })

  it('says when there is nothing', async () => {
    const api = new CostCentersApi()
    api.reminders = {}
    expect(textOf(await openPage(HOME, api), 'asset-reminders-widget')).toContain('Nothing to remember right now.')
  })

  it('is tried again by itself', async () => {
    const api = new CostCentersApi()
    const answer = { ...data.reminders[0]!, amount: egp(1) }
    api.on('GET', '/dashboard', () => fail(500, 'server_error'))
    const view = await openPage(HOME, api)
    api.on('GET', '/dashboard', () => ok({ widgets: [{ key: 'asset_reminders', data: { reminders: [answer], count: 1 } }] }))
    await view.click(view.get('asset-reminders-widget').get('[data-testid="error-state"] button').element)
    expect(textOf(view, 'asset-reminders-widget')).toContain('Oil change')
  })
})
