import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { isolateTests } from '../../../tests/support/nuxt'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import { ids as categoryIds } from '../../categories/tests/fixtures/categories'
import { wordsOf } from '../../budgets/tests/support/words'
import { arrive, holdAnswers, loseAnswers, onFixtureDay, openPage, type Page } from '../../transactions/tests/support/view'
import * as data from './fixtures/cost-centers'
import { costCenterViewer, CostCentersApi, everyKey } from './support/cost-centers-api'

// Fuel and odometer: writing it down with its expense, correcting it, deleting it, and the page with all of it.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids, egp } = data
const LIST = '/en/app/assets'
const LOGS = `/cost-centers/${ids.car}/logs`
const ALL = `${LIST}/${ids.car}/logs`
const isOpen = (view: Page) => view.wrapper.find('dialog[open]').exists()
const inDialog = (view: Page) => wordsOf(view.dialog())
const openLog = (view: Page, id: string) => view.click(view.wrapper.get(`[data-log-id="${id}"] button`).element)
const pickAccount = (view: Page, name: string) => view.pick(view.dialog().get('[data-testid="account-picker"]').element, name)
const save = (view: Page) => view.submit('log-form')
const hasFocus = () => expect(document.activeElement).not.toBe(document.body)

describe('fuel', () => {
  it('is written down with what was paid, and says how far it went', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    await view.press('add-log')
    await view.fill({ litres: '٤٢', amount: '630', odometer: '91,250' })
    expect(inDialog(view)).toContain('500 km since the last time')
    await pickAccount(view, 'Pocket')
    expect(wordsOf(view.dialog().get('[data-testid="log-save"]'))).toBe('Record EGP 630')
    await save(view)
    expect(api.calls('POST', LOGS)[0]!.body).toEqual({ logged_on: data.today, odometer: 91_250, fuel_liters: '42', is_full_tank: true, note: null, amount: egp(63_000), account_id: accountIds.cash })
    expect(api.calls('POST', LOGS)[0]!.headers['idempotency-key']).toBeTruthy()
    expect([isOpen(view), wordsOf(view.get('asset-tiles'))]).toEqual([false, expect.stringContaining('91,250 km')])
    hasFocus()
  })

  it('can be without money, with another day, a category and a note', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    await view.press('add-log')
    await view.press('log-more')
    await view.fill({ litres: '10', day: '2026-12-21', note: 'Half' })
    await view.click(view.get('full-tank').get('button').element)
    expect(wordsOf(view.dialog().get('[data-testid="log-save"]'))).toBe('Save')
    await save(view)
    expect(api.calls('POST', LOGS)[0]!.body).toEqual({ logged_on: '2026-12-21', odometer: null, fuel_liters: '10', is_full_tank: false, note: 'Half' })
  })

  it('sends the category that is chosen', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    await view.press('add-log')
    await view.press('log-more')
    await view.fill({ odometer: '90800', amount: '50' })
    await pickAccount(view, 'Pocket')
    await view.pick(view.dialog().get('[data-testid="category-picker"]').element, 'Other expenses')
    await save(view)
    expect(api.calls('POST', LOGS)[0]!.body).toMatchObject({ odometer: 90_800, fuel_liters: null, is_full_tank: false, category_id: categoryIds.other })
  })

  it('needs litres or the odometer, and says what is wrong', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    await view.press('add-log')
    await save(view)
    expect(inDialog(view)).toContain('Write the litres, the odometer or both.')
    await view.fill({ litres: 'full', odometer: '90.5', day: '2026-12-23' })
    await save(view)
    expect(inDialog(view)).toMatch(/Write the litres as a number.*Write whole kilometres.*Choose today or an earlier day\./)
    expect(api.calls('POST', LOGS)).toHaveLength(0)
    expect(document.activeElement?.getAttribute('name')).toBe('litres')
  })

  it('names the day an odometer does not fit to, until it is changed', async () => {
    const view = await openPage(LIST, new CostCentersApi())
    await view.press('add-log')
    await view.fill({ odometer: '90000' })
    expect(inDialog(view)).toContain('It was at 90,750 km the last time')
    await save(view)
    expect(inDialog(view)).toContain('It was at 90,750 km on 20 Dec 2026 already.')
    await view.fill({ odometer: '90900' })
    expect(inDialog(view)).not.toContain('already')
  })

  it('is not recorded twice when its answer got lost', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    await view.press('add-log')
    await view.fill({ litres: '42', amount: '630' })
    await pickAccount(view, 'Pocket')
    const before = api.transactions.length
    const lost = loseAnswers('POST', LOGS)
    await save(view)
    expect(inDialog(view)).toContain('No answer came back')
    lost.stop()
    await save(view)
    expect([isOpen(view), api.logsOf(ids.car).length, api.transactions.length]).toEqual([false, data.logs.length + 1, before + 1])
  })

  it('tells when its expense waits for approval', async () => {
    const api = new CostCentersApi()
    api.needsApproval = true
    const view = await openPage(LIST, api)
    await view.press('add-log')
    await view.fill({ litres: '42', amount: '630' })
    await pickAccount(view, 'Pocket')
    await save(view)
    expect(view.toasts()).toContain('approval')
    expect(wordsOf(view.get('asset-fuel'))).toContain('Waits for approval')
  })

  it('has no money for who may not record any', async () => {
    const view = await openPage(LIST, new CostCentersApi(everyKey.filter((key) => key !== 'transactions.create')))
    await view.press('add-log')
    expect([view.wrapper.find('dialog[open] [name="amount"]').exists(), view.wrapper.find('dialog[open] [data-testid="account-picker"]').exists()]).toEqual([false, false])
  })

  it('opens from the home page, and asks before typed text is lost', async () => {
    const view = await openPage(`${LIST}?log=1`, new CostCentersApi())
    await vi.waitFor(() => expect(view.path()).toBe(LIST))
    expect(isOpen(view)).toBe(true)
    await view.fill({ litres: '42' })
    await view.click(view.dialog().findAll('button').find((button) => wordsOf(button) === 'Not now')!.element)
    expect(isOpen(view)).toBe(true)
    expect(view.field('litres')).toBe('42')
  })

  it('asks which car, when there are several', async () => {
    const api = new CostCentersApi().withMore()
    api.costCenters = [data.costCenter('01jcar00000000000000000009', 'Van'), ...api.costCenters]
    const view = await openPage(`${LIST}?log=1`, api)
    await view.fill({ odometer: '5' })
    await save(view)
    expect(inDialog(view)).toContain('Choose what it is for.')
    expect(view.dialog().findAll('[name="cost_center"] option').map((option) => option.text())).toEqual(expect.arrayContaining(['Van', 'Car']))
    await view.fill({ cost_center: '01jcar00000000000000000009' })
    await save(view)
    await arrive(`${LIST}/01jcar00000000000000000009`)
  })
})

describe('an entry', () => {
  it('is corrected without its money, which is changed elsewhere', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    await openLog(view, ids.full)
    expect(view.wrapper.find('dialog[open] [name="amount"]').exists()).toBe(false)
    expect(view.get('log-expense').get('a').attributes('href')).toBe(`/en/app/transactions/${ids.fuelMoney}`)
    await view.fill({ litres: '41.5' })
    await save(view)
    expect(api.calls('PATCH', `${LOGS}/${ids.full}`)[0]!.body).toEqual({ fuel_liters: '41.5' })
    expect(wordsOf(view.get('asset-fuel'))).toContain('41.5 litres')
    hasFocus()
  })

  it('leaves its expense unless that is asked for', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    await openLog(view, ids.full)
    await view.press('log-delete')
    expect(inDialog(view)).toContain('Cancel the expense of EGP 630 too')
    await view.inDialog('confirm')
    expect(Object.fromEntries(api.calls('DELETE', `${LOGS}/${ids.full}`)[0]!.query)).toEqual({})
    await openLog(view, ids.before)
    await view.press('log-delete')
    await view.dialog().get('input[type="checkbox"]').setValue(true)
    await view.inDialog('confirm')
    expect(Object.fromEntries(api.calls('DELETE', `${LOGS}/${ids.before}`)[0]!.query)).toEqual({ cancel_transaction: 'true' })
    expect(view.toasts()).toContain('its expense is cancelled')
    expect(view.has('no-fuel')).toBe(true)
    hasFocus()
  })

  it('says when its money is a part of more, and that all of it is cancelled', async () => {
    const api = new CostCentersApi()
    api.logs = { [ids.car]: [{ ...data.logs[0]!, ...data.paid(ids.fuelMoney, 63_000, 70_000) }, data.logs[2]!] }
    const view = await openPage(LIST, api)
    expect(view.wrapper.findAll('[data-log-id]').map((row) => wordsOf(row))).toEqual(['42 litres 20 Dec 2026 · 90,750 km part of EGP 700 EGP 630', '40 litres 7 Dec 2026 · 90,250 km EGP 600'])
    await openLog(view, ids.full)
    expect(wordsOf(view.get('log-expense'))).toContain('EGP 630 of an expense of EGP 700 is for this.')
    await view.press('log-delete')
    expect(inDialog(view)).toContain('Cancel the expense of EGP 700 too')
    expect(inDialog(view)).toContain('not only the EGP 630')
  })

  it('asks about the expense only who may cancel it', async () => {
    const api = new CostCentersApi()
    api.logs = { [ids.car]: data.logs.map((log) => ({ ...log, can: { ...log.can, cancel_transaction: false } })) }
    const view = await openPage(LIST, api)
    await openLog(view, ids.full)
    await view.press('log-delete')
    expect(view.dialog().find('input[type="checkbox"]').exists()).toBe(false)
    expect(inDialog(view)).toContain('Its expense stays recorded.')
  })
})

describe('the page with all of it', () => {
  it('comes in parts', async () => {
    const api = new CostCentersApi()
    api.logs = { [ids.car]: Array.from({ length: 30 }, (_, at) => data.log(`01jcarlog${String(at).padStart(17, '0')}`, '2026-12-01', { odometer: 90_000 })) }
    const view = await openPage(ALL, api)
    expect(view.wrapper.findAll('[data-log-id]')).toHaveLength(25)
    await view.press('load-more')
    expect(view.wrapper.findAll('[data-log-id]')).toHaveLength(30)
  })

  it('has the odometer too, and the notes', async () => {
    const view = await openPage(ALL, new CostCentersApi())
    expect(wordsOf(view.wrapper.get(`[data-log-id="${ids.reading}"]`))).toBe('Odometer 11 Dec 2026 · 90,400 km Before the trip')
  })

  it('keeps an answer that comes late from the next page', async () => {
    const api = new CostCentersApi()
    const view = await openPage(ALL, api)
    await openLog(view, ids.reading)
    await view.fill({ note: 'After the trip' })
    const answers = holdAnswers('PATCH', `${LOGS}/${ids.reading}`)
    await save(view)
    expect(isOpen(view)).toBe(true)
    await answers.release()
    expect(isOpen(view)).toBe(false)
    expect(wordsOf(view.wrapper.get(`[data-log-id="${ids.reading}"]`))).toContain('After the trip')
  })

  it('is for reading only for a viewer', async () => {
    const view = await openPage(ALL, costCenterViewer())
    expect([view.has('add-log'), view.has('log-open')]).toEqual([false, false])
  })

  it('is not for who may not see it', async () => {
    expect((await openPage(ALL, new CostCentersApi(['transactions.view']))).has('no-access')).toBe(true)
  })
})
