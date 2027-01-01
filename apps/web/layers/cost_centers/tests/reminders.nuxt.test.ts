import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests } from '../../../tests/support/nuxt'
import { wordsOf } from '../../budgets/tests/support/words'
import { loseAnswers, onFixtureDay, openPage, type Page } from '../../transactions/tests/support/view'
import * as data from './fixtures/cost-centers'
import { costCenterViewer, CostCentersApi } from './support/cost-centers-api'

// What is to be remembered about a car: adding it, doing it, putting it off, changing and deleting it.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids, egp } = data
const LIST = '/en/app/assets'
const REMINDERS = `/cost-centers/${ids.car}/reminders`
const isOpen = (view: Page) => view.wrapper.find('dialog[open]').exists()
const inDialog = (view: Page) => wordsOf(view.dialog())
const row = (view: Page, id: string) => view.wrapper.find(`[data-reminder-id="${id}"]`)
const openOne = (view: Page, id: string) => view.click(row(view, id).get('button').element)
const hasFocus = () => expect(document.activeElement).not.toBe(document.body)

describe('adding one', () => {
  it('needs a title, and a day or an odometer', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    await view.press('add-reminder')
    await view.submit('reminder-form')
    expect(inDialog(view)).toMatch(/Write what to remember.*Choose a day, write an odometer, or both/)
    expect(api.calls('POST', REMINDERS)).toHaveLength(0)
  })

  it('takes both, each again and again, and what it may cost', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    await view.press('add-reminder')
    expect(view.wrapper.find('[name="months"]').exists()).toBe(false)
    await view.fill({ title: 'Tyres', day: '2027-06-01', odometer: '100,000', amount: '9000' })
    await view.fill({ months: '24', distance: '٤٠٠٠٠' })
    await view.submit('reminder-form')
    expect(api.calls('POST', REMINDERS)[0]!.body).toEqual({ title: 'Tyres', due_on: '2027-06-01', due_odometer: 100_000, repeat_months: 24, repeat_distance: 40_000, amount: egp(900_000) })
    expect(wordsOf(view.get('asset-reminders'))).toContain('Tyres 1 Jun 2027 or at 100,000 km EGP 9,000')
    hasFocus()
  })

  it('does not repeat what has no first time', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    await view.press('add-reminder')
    await view.fill({ title: 'Tyres', day: '2027-06-01', odometer: '100000' })
    await view.fill({ months: '12', distance: '500' })
    await view.fill({ odometer: '' })
    await view.submit('reminder-form')
    expect(api.calls('POST', REMINDERS)[0]!.body).toMatchObject({ due_odometer: null, repeat_months: 12, repeat_distance: null })
  })

  it('may be there when no answer came, and stays typed', async () => {
    const view = await openPage(LIST, new CostCentersApi())
    await view.press('add-reminder')
    await view.fill({ title: 'Tyres', day: '2027-06-01' })
    loseAnswers('POST', REMINDERS)
    await view.submit('reminder-form')
    expect(wordsOf(view.get('reminder-unsure'))).toContain('may have been added')
    expect(view.field('title')).toBe('Tyres')
  })
})

describe('one of them', () => {
  it('says everything about itself, and comes back after it was done', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    await openOne(view, ids.oil)
    expect(inDialog(view)).toMatch(/Oil change Car When at 92,000 km Time left in 1,250 km Repeats every 10,000 km Last done 2 Apr 2026 · 82,000 km/)
    await view.press('reminder-done')
    expect(document.activeElement?.getAttribute('name')).toBe('day')
    await view.fill({ odometer: '90,800' })
    await view.submit('reminder-act-form')
    expect(api.calls('POST', `${REMINDERS}/${ids.oil}/done`)[0]!.body).toEqual({ done_on: data.today, odometer: 90_800 })
    expect(view.toasts()).toContain('The next time: at 100,800 km')
    expect(isOpen(view)).toBe(false)
    hasFocus()
  })

  it('goes to what is done when it does not repeat', async () => {
    const api = new CostCentersApi()
    api.reminders = { [ids.car]: [data.reminderOf({ id: ids.belt, title: 'Sell it', due_on: '2026-12-21' }), data.doneReminder] }
    const view = await openPage(LIST, api)
    expect(wordsOf(row(view, ids.belt))).toContain('1 day late')
    await openOne(view, ids.belt)
    await view.press('reminder-done')
    expect(view.wrapper.find('dialog[open] [name="odometer"]').exists()).toBe(false)
    await view.submit('reminder-act-form')
    expect(view.has('no-reminders')).toBe(true)
    await view.press('show-done')
    expect(wordsOf(view.get('done-reminders'))).toContain('Sell it')
    hasFocus()
  })

  it('names the day an odometer does not fit to', async () => {
    const view = await openPage(LIST, new CostCentersApi())
    await openOne(view, ids.oil)
    await view.press('reminder-done')
    await view.fill({ odometer: '80000' })
    await view.submit('reminder-act-form')
    expect(inDialog(view)).toContain('It was at 90,750 km on 20 Dec 2026 already.')
  })

  it('never goes back behind the last time', async () => {
    const api = new CostCentersApi()
    api.reminders = { [ids.car]: [data.reminderOf({ id: ids.oil, title: 'Oil change', due_odometer: 101_000, repeat_distance: 10_000, last_done_on: '2026-12-21', last_done_odometer: 91_000 })] }
    const view = await openPage(LIST, api)
    await openOne(view, ids.oil)
    await view.press('reminder-done')
    expect(inDialog(view)).toContain('still at 91,000 km')
    await view.fill({ odometer: '90900' })
    await view.submit('reminder-act-form')
    expect(inDialog(view)).toContain('The odometer was at 91000 the last time this was done.')
    await view.fill({ odometer: '' })
    await view.submit('reminder-act-form')
    expect(view.toasts()).toContain('The next time: at 101,000 km')
  })

  it('is put off to a day to come', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    await openOne(view, ids.licence)
    await view.press('reminder-later')
    expect(view.field('day')).toBe('2026-12-29')
    await view.fill({ day: data.today })
    await view.submit('reminder-act-form')
    expect(inDialog(view)).toContain('Choose a day after today.')
    await view.fill({ day: '2027-01-05' })
    await view.submit('reminder-act-form')
    expect(api.calls('POST', `${REMINDERS}/${ids.licence}/snooze`)[0]!.body).toEqual({ until: '2027-01-05' })
    expect(wordsOf(row(view, ids.licence))).toContain('put off until 5 Jan 2027')
  })

  it('can be sent again after a lost answer', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    await openOne(view, ids.licence)
    await view.press('reminder-later')
    const lost = loseAnswers('POST', `${REMINDERS}/${ids.licence}/snooze`)
    await view.submit('reminder-act-form')
    expect(view.has('reminder-unsure')).toBe(true)
    lost.stop()
    await view.submit('reminder-act-form')
    expect(isOpen(view)).toBe(false)
  })

  it('sends only what changed', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    await openOne(view, ids.insurance)
    await view.press('reminder-change')
    await view.fill({ day: '2027-02-20', months: '' })
    await view.submit('reminder-form')
    expect(api.calls('PATCH', `${REMINDERS}/${ids.insurance}`)[0]!.body).toEqual({ due_on: '2027-02-20', repeat_months: null })
    hasFocus()
  })

  it('goes after a question, and when somebody took it already', async () => {
    const api = new CostCentersApi()
    const view = await openPage(LIST, api)
    for (const id of [ids.oil, ids.licence]) {
      await openOne(view, id)
      await view.press('reminder-change')
      await view.press('reminder-delete')
      if (id === ids.licence) {
        api.on('DELETE', '/cost-centers/*/reminders/*', () => fail(404, 'not_found'))
        api.reminders = { [ids.car]: [data.reminders[2]!] }
      }
      await view.inDialog('confirm')
      expect(row(view, id).exists()).toBe(false)
    }
    hasFocus()
  })

  it('can be looked at by a viewer, and no more', async () => {
    const view = await openPage(LIST, costCenterViewer())
    await openOne(view, ids.oil)
    expect(view.dialog().findAll('footer button, [data-testid^="reminder-"]').map((button) => button.attributes('data-testid')).filter((name) => /done|later|change|delete/.test(name ?? ''))).toEqual([])
    await view.press('reminder-close')
    expect(isOpen(view)).toBe(false)
  })

  it('shows the repeating payment that pays for it', async () => {
    const api = new CostCentersApi()
    api.reminders = { [ids.car]: [{ ...data.reminders[2]!, scheduled_item: { id: '01jsch00000000000000000001', title: 'Car insurance', amount: egp(1_800_000), next_on: '2027-02-17' } }] }
    const view = await openPage(LIST, api)
    await openOne(view, ids.insurance)
    expect(inDialog(view)).toContain('Paid by Car insurance')
    expect(view.dialog().find('a').exists()).toBe(false)
  })
})
