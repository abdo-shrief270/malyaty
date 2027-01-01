import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useRouter } from '#imports'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { wordsOf } from '../../budgets/tests/support/words'
import * as data from '../../forecast/tests/fixtures/planned'
import { onPlannedDay } from '../../forecast/tests/support/day'
import { everyKey, PlannedApi } from '../../forecast/tests/support/planned-api'
import { loseAnswers, openPage, pause } from '../../transactions/tests/support/view'

// "What if?" on the page Ahead: what was kept, one of them in the chart, and trying something new.
isolateTests()
beforeEach(onPlannedDay)
afterEach(() => vi.restoreAllMocks())

const page = '/en/app/ahead'
type View = Awaited<ReturnType<typeof openPage>>
const words = (view: View, testId: string) => wordsOf(view.get(testId))
const row = (view: View, id: string) => view.wrapper.get(`[data-scenario="${id}"]`)
const tap = (view: View, id: string, testId: string) => view.click(row(view, id).get(testId === 'switch' ? '[role="switch"]' : `[data-testid="${testId}"]`).element)
const query = () => useRouter().currentRoute.value.query
const without = (...keys: string[]) => new PlannedApi(everyKey.filter((key) => !keys.includes(key)))

describe('what was kept', () => {
  it('says what each would do, and puts the one that is chosen in the chart', async () => {
    const view = await openPage(page, new PlannedApi())
    expect(wordsOf(row(view, data.ids.phone))).toContain('Buy a phone for 15,000 in March your balance would fall to EGP 1,300')
    expect(wordsOf(row(view, data.ids.flat))).toContain('from February · your balance would fall to EGP 12,300')
    await tap(view, data.ids.phone, 'switch')
    expect(query()).toEqual({ scenario: data.ids.phone })
    expect(view.has('line-second')).toBe(true)
    expect(words(view, 'chart-legend')).toBe('As things are With "Buy a phone for 15,000 in March"')
    expect(view.wrapper.findAll('[data-testid="chart-mark"]').map(wordsOf)).toEqual(['16,300 on 26 Mar', '1,300'])
    await tap(view, data.ids.flat, 'switch')
    expect(view.wrapper.findAll('[role="switch"][aria-checked="true"]')).toHaveLength(1)
    await tap(view, data.ids.flat, 'switch')
    expect(query()).toEqual({})
    expect(view.has('line-second')).toBe(false)
  })

  it('has the other balance in the table, and says it in Arabic', async () => {
    const view = await openPage(`/app/ahead?scenario=${data.ids.phone}`, new PlannedApi())
    expect(wordsOf(row(view, data.ids.phone))).toContain('ينزل رصيدك إلى 1,300 ج.م')
    await view.press('as-table')
    expect(view.get('forecast-table').findAll('tbody tr').map(wordsOf)[2]).toBe('مارس 2027 22,000 36,350 38,300 23,300')
  })

  it('says what has no effect any more, and what would not be enough', async () => {
    const api = new PlannedApi()
    api.scenarios = [
      { ...data.scenarios[0]!, adjustments: [{ type: 'purchase', on: '2027-01-02', amount: data.egp(5) }] },
      { ...data.scenarios[1]!, adjustments: [{ type: 'purchase', on: '2027-01-13', amount: data.egp(40_000) }, { type: 'leave_out', item_id: 'gone' }] },
    ]
    const view = await openPage(page, api)
    expect(wordsOf(row(view, data.ids.phone))).toContain('in March its day has passed Show')
    expect(wordsOf(row(view, data.ids.flat))).toContain('your balance would not be enough: EGP 23,700 short on 26 March · what it changes is no longer there')
  })

  it('keeps the chart when the other line does not load, and can be tried again', async () => {
    const api = new PlannedApi()
    api.on('GET', '/scenarios/*/forecast', fail(503, 'server_error'))
    const view = await openPage(`${page}?scenario=${data.ids.phone}`, api)
    expect(view.has('line-first')).toBe(true)
    expect(words(view, 'scenario-failed')).toContain('We could not draw what you tried.')
    api.on('GET', '/scenarios/*/forecast', () => ({ body: { data: api.scenarioView(data.scenarios[0]!.adjustments, '2027-04-12') } }))
    await view.click(view.get('scenario-failed').get('button').element)
    expect(view.has('line-second')).toBe(true)
  })

  it('is not there without the right to see it', async () => {
    const api = without('planning.view')
    const view = await openPage(page, api)
    expect(view.has('what-if')).toBe(false)
    expect(view.has('worked-out')).toBe(true)
    expect(api.calls('GET', '/scenarios')).toHaveLength(0)
  })
})

describe('trying something', () => {
  const type = async (view: View, values: Record<string, string>) => {
    await view.fill(values)
    await pause()
  }

  it('shows what a purchase would do, names it, keeps it and chooses it', async () => {
    const api = new PlannedApi()
    const view = await openPage(page, api)
    await view.press('try-else')
    await type(view, { title: 'a bike', amount: '5000', day: '2027-02-10' })
    expect(words(view, 'scenario-preview')).toBe('your balance would fall to EGP 11,300')
    expect(view.field('name')).toBe('Buy a bike for 5,000 in February')
    await view.submit('scenario-form')
    const sent = api.calls('POST', '/scenarios')[0]!
    expect(sent.body).toEqual({ name: 'Buy a bike for 5,000 in February', adjustments: [{ type: 'purchase', title: 'a bike', on: '2027-02-10', amount: data.egp(5000) }] })
    expect(sent.headers['idempotency-key']).toBeTruthy()
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(query().scenario).toBe(api.scenarios[0]!.id)
    expect(view.wrapper.findAll('[data-scenario]')).toHaveLength(3)
  })

  it('tries a new monthly cost, and another amount for what repeats, and that it stops', async () => {
    const api = new PlannedApi()
    const view = await openPage(page, api)
    const sent = () => (api.calls('POST', '/scenarios/preview').at(-1)!.body!.adjustments as unknown[])[0]
    const preset = (key: string) => view.click(view.wrapper.get(`[data-preset="${key}"]`).element)
    await view.press('try-else')
    await preset('monthly')
    await type(view, { title: 'Gym', amount: '400', day: '2027-02-01' })
    expect(sent()).toEqual({ type: 'monthly', title: 'Gym', direction: 'out', on: '2027-02-01', amount: data.egp(400) })
    expect(view.field('name')).toBe('Gym for 400 a month')
    await preset('repeating')
    await type(view, { item: data.ids.rent })
    expect(view.field('amount')).toBe('9,000')
    await type(view, { amount: '11000', month: '2027-03' })
    expect(sent()).toEqual({ type: 'change_item', item_id: data.ids.rent, from: '2027-03', amount: data.egp(11_000) })
    expect(view.field('name')).toBe('Rent for 11,000')
    await view.press('item-stops')
    await pause()
    expect(sent()).toEqual({ type: 'leave_out', item_id: data.ids.rent })
    expect(words(view, 'scenario-preview')).toContain('your balance would not fall below')
  })

  it.each([['/en/app/ahead', 'it changes nothing here: its account, such as a credit card, does not count'], ['/app/ahead', 'لا تغيّر شيئًا هنا: هو في حساب لا يُحسب، مثل بطاقة الائتمان']])('says why an item on a card changes nothing on %s', async (path, text) => {
    const api = new PlannedApi()
    api.movements = api.movements.map((one) => (one.scheduled_item_id === data.ids.electricity ? { ...one, counts: false } : one))
    const view = await openPage(path, api)
    await view.press('try-else')
    await view.click(view.wrapper.get('[data-preset="repeating"]').element)
    await type(view, { item: data.ids.electricity })
    await view.press('item-stops')
    await pause()
    expect(words(view, 'scenario-preview')).toBe(text)
  })

  it('does not ask for an item whose list the member may not see', async () => {
    const view = await openPage(page, without('scheduled.view'))
    await view.press('try-else')
    expect(view.wrapper.findAll('[data-preset]').map((chip) => chip.attributes('data-preset'))).toEqual(['purchase', 'monthly'])
  })

  it('says what is missing and refuses a day that has passed', async () => {
    const api = new PlannedApi()
    const view = await openPage(page, api)
    await view.press('try-else')
    await view.fill({ day: '2027-01-01' })
    await view.submit('scenario-form')
    expect(words(view, 'scenario-form')).toContain('Choose today or a later day.')
    expect(api.calls('POST', '/scenarios')).toHaveLength(0)
    expect(api.calls('POST', '/scenarios/preview')).toHaveLength(0)
    expect(document.activeElement?.getAttribute('name')).toBe('amount')
  })

  it('keeps it once when the answer got lost', async () => {
    const api = new PlannedApi()
    const view = await openPage(page, api)
    await view.press('try-else')
    await type(view, { amount: '5000' })
    const lost = loseAnswers('POST', '/scenarios')
    await view.submit('scenario-form')
    expect(words(view, 'unsure')).toContain('it may have been saved')
    lost.stop()
    await view.submit('scenario-form')
    expect(api.scenarios).toHaveLength(3)
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
  })

  it('shows the words of the API when there are twenty already', async () => {
    const api = new PlannedApi()
    api.scenarios = Array.from({ length: 20 }, (_, index) => ({ ...data.scenarios[0]!, id: `s${index}` }))
    const view = await openPage(page, api)
    await view.press('try-else')
    await type(view, { amount: '5000' })
    await view.submit('scenario-form')
    expect(words(view, 'form-error')).toBe('API message for scenario_limit_reached')
  })

  it('lets somebody who may only look try, and keep nothing', async () => {
    const api = without('planning.create')
    api.scenarios = api.scenarios.map((scenario) => ({ ...scenario, can: { update: false, delete: false } }))
    const view = await openPage(page, api)
    expect(view.has('scenario-change')).toBe(false)
    await view.press('try-else')
    await type(view, { amount: '5000' })
    expect(words(view, 'scenario-preview')).toContain('11,300')
    expect(view.has('scenario-save')).toBe(false)
  })
})

describe('changing one', () => {
  it('sends only the name when nothing else changed', async () => {
    const api = new PlannedApi()
    const view = await openPage(page, api)
    await tap(view, data.ids.phone, 'scenario-change')
    expect(view.field('amount')).toBe('15,000')
    await view.fill({ name: 'The new phone' })
    await view.submit('scenario-form')
    expect(api.requests.findLast((request) => request.method === 'PATCH')!.body).toEqual({ name: 'The new phone' })
    expect(wordsOf(row(view, data.ids.phone))).toContain('The new phone')
  })

  it('moves the line in the chart with it', async () => {
    const api = new PlannedApi()
    const view = await openPage(`${page}?scenario=${data.ids.phone}`, api)
    await tap(view, data.ids.phone, 'scenario-change')
    await view.fill({ amount: '10000' })
    await view.submit('scenario-form')
    expect(view.wrapper.findAll('[data-testid="chart-mark"]').map(wordsOf)).toEqual(['16,300 on 26 Mar', '6,300'])
  })

  it('has several changes as a list, and leaves them alone', async () => {
    const api = new PlannedApi()
    api.scenarios = [{ ...data.scenarios[1]!, adjustments: [...data.scenarios[1]!.adjustments, { type: 'monthly', title: 'Gym', direction: 'out', on: '2027-02-01', amount: data.egp(400) }] }]
    const view = await openPage(page, api)
    await tap(view, data.ids.flat, 'scenario-change')
    expect(words(view, 'scenario-changes')).toBe('Rent: EGP 11,000 from February Gym: EGP 400 goes out each month from 1 Feb')
    await view.fill({ name: 'Flat and gym' })
    await view.submit('scenario-form')
    expect(api.scenarios[0]).toMatchObject({ name: 'Flat and gym', adjustments: [{ type: 'change_item' }, { type: 'monthly' }] })
  })

  it('asks before typed text is lost', async () => {
    const view = await openPage(page, new PlannedApi())
    await tap(view, data.ids.phone, 'scenario-change')
    await view.fill({ amount: '1' })
    await view.click(view.dialog().findAll('button').find((button) => button.text() === 'Cancel')!.element)
    expect(wordsOf(view.wrapper)).toContain('Leave without saving?')
  })

  it.each([['', false], [' also when the answer got lost', true]])('deletes it after asking%s, and takes its line away', async (_when, isLost) => {
    const api = new PlannedApi()
    const view = await openPage(`${page}?scenario=${data.ids.phone}`, api)
    await tap(view, data.ids.phone, 'scenario-change')
    await view.inDialog('scenario-delete')
    expect(wordsOf(view.dialog())).toContain('Only the try goes away.')
    if (isLost) loseAnswers('DELETE', `/scenarios/${data.ids.phone}`)
    await view.inDialog('confirm')
    await settle()
    expect(view.wrapper.findAll('[data-scenario]')).toHaveLength(1)
    expect(query()).toEqual({})
    expect(view.has('line-second')).toBe(false)
    expect(document.activeElement).not.toBe(document.body)
  })
})
