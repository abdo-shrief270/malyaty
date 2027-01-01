import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useRouter } from '#imports'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { wordsOf } from '../../budgets/tests/support/words'
import * as data from '../../forecast/tests/fixtures/planned'
import { onPlannedDay } from '../../forecast/tests/support/day'
import { everyKey, PlannedApi } from '../../forecast/tests/support/planned-api'
import { loseAnswers, openPage } from '../../transactions/tests/support/view'

// The month with its days, and the addresses a phone calendar reads.
isolateTests()
beforeEach(onPlannedDay)
afterEach(() => vi.restoreAllMocks())

type View = Awaited<ReturnType<typeof openPage>>
const words = (view: View, testId: string) => wordsOf(view.get(testId))
const calendarApi = (keys = everyKey) => {
  const api = new PlannedApi(keys)
  api.movements = [data.noorPays, ...api.movements].sort((a, b) => a.on.localeCompare(b.on))
  return api
}
const day = (view: View, on: string) => view.wrapper.get(`[data-day="${on}"]`)
const isWide = (is: boolean) => vi.stubGlobal('matchMedia', () => ({ matches: is, addEventListener: () => {}, removeEventListener: () => {} }))
const without = (...keys: string[]) => calendarApi(everyKey.filter((key) => !keys.includes(key)))

describe('the month', () => {
  it('asks for its days, and says what is still to come in and to go out', async () => {
    const api = calendarApi()
    const view = await openPage('/en/app/calendar', api)
    expect(Object.fromEntries(api.calls('GET', '/calendar')[0]!.query)).toEqual({ from: '2027-01-01', to: '2027-01-31' })
    expect(words(view, 'still')).toBe('Still to come in EGP +42,000 Still to go out EGP 19,250')
    expect(words(view, 'month')).toBe('January 2027')
  })

  it('has weeks from Saturday, with a button for each day that has something', async () => {
    const view = await openPage('/en/app/calendar', calendarApi())
    expect(view.get('month-grid').findAll('th').map((name) => name.attributes('abbr'))).toEqual(['Saturday', 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'])
    const buttons = view.get('month-grid').findAll('button').map((button) => button.attributes('data-day')!.slice(8))
    expect(buttons).toEqual(['05', '10', '14', '15', '20', '25', '26', '28'])
    expect(day(view, '2027-01-14').attributes('aria-label')).toBe('Thursday 14 January: 1 entry')
    expect(wordsOf(day(view, '2027-01-14'))).toBe('14 Al Noor +20,000')
    expect(day(view, '2027-01-05').find('[data-done]').exists()).toBe(true)
    expect(view.get('month-grid').get('[aria-current="date"]').text()).toBe('12')
  })

  it('opens a day in a dialog on a wide screen, with the way to each', async () => {
    isWide(true)
    const view = await openPage('/en/app/calendar', calendarApi())
    await view.click(day(view, '2027-01-20').element)
    expect(wordsOf(view.dialog())).toBe('Wednesday 20 January Rent EGP 9,000 Close')
    expect(view.dialog().get('a').attributes('href')).toBe(`/en/app/scheduled/${data.ids.rent}`)
    await view.inDialog('day-close')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
  })

  it('has what is next under it on a phone, a day instead of it, and the whole month', async () => {
    isWide(false)
    const view = await openPage('/en/app/calendar', calendarApi())
    expect(words(view, 'day-list')).toMatch(/^Next The whole month Al Noor Thursday 14 January EGP \+20,000 Electricity and internet Friday 15 January about/)
    await view.click(day(view, '2027-01-05').element)
    expect(words(view, 'day-list')).toBe('Tuesday 5 January The whole month Certificate Received EGP +4,500')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    await view.press('whole-month')
    expect(words(view, 'day-list')).toContain('Days of January 2027 Certificate Tuesday 5 January Received')
  })

  it('says that a day has more than it shows, with the way to them once they are recorded', async () => {
    isWide(true)
    const api = calendarApi()
    const fuel = data.recordedEntries[1]!
    api.recorded = Array.from({ length: 7 }, (_, index) => ({ ...fuel, record: { type: 'transaction', id: `t${index}` } }))
    const view = await openPage('/en/app/calendar', api)
    expect(wordsOf(day(view, fuel.on))).toContain('5 more')
    await view.click(day(view, fuel.on).element)
    expect(words(view, 'day-more')).toBe('2 more on this day. See them all')
    expect(view.get('day-more').get('a').attributes('href')).toBe(`/en/app/transactions?from=${fuel.on}&to=${fuel.on}`)
  })

  it('goes to other months in the address, up to a year ahead', async () => {
    const view = await openPage('/en/app/calendar', calendarApi())
    expect(view.get('month-after').attributes('href')).toBe('/en/app/calendar?month=2027-02')
    expect(view.get('month-before').attributes('href')).toBe('/en/app/calendar?month=2026-12')
    await useRouter().push('/en/app/calendar?month=2028-01')
    await settle()
    expect(words(view, 'month')).toBe('January 2028')
    expect(view.has('month-after')).toBe(false)
    expect(view.get('month-now').attributes('href')).toBe('/en/app/calendar')
    expect(words(view, 'day-list')).toContain('Days of January 2028')
  })

  it('has no "still" for a month that is over, and takes a wrong address for this month', async () => {
    const view = await openPage('/en/app/calendar?month=2026-12', calendarApi())
    expect(view.has('still')).toBe(false)
    expect(words(view, 'calendar-empty')).toContain('Nothing in December 2026.')
    await useRouter().push('/en/app/calendar?month=2027-13')
    await settle()
    expect(words(view, 'month')).toBe('January 2027')
  })

  it.each([['offers to add the first thing', [], true], ['offers a viewer nothing', ['scheduled.create', 'calendar.create'], false]])('%s where nothing is planned', async (_what, gone, offers) => {
    const view = await openPage('/app/calendar', without(...gone).startEmpty())
    expect(words(view, 'calendar-empty')).toContain('لا شيء في يناير 2027.')
    expect(view.get('calendar-empty').find('a').exists()).toBe(offers)
    expect(view.has('to-phone')).toBe(offers)
  })

  it('can be tried again', async () => {
    const api = calendarApi()
    api.on('GET', '/calendar', fail(503, 'server_error'))
    const view = await openPage('/en/app/calendar', api)
    api.on('GET', '/calendar', ({ query }) => ({ body: { data: api.calendar(query.get('from')!, query.get('to')!) } }))
    await view.retry()
    expect(view.has('month-grid')).toBe(true)
  })

  it.each(['/en/app/calendar', '/en/app/calendar/phone'])('is closed to who may not see it, and asks for nothing: %s', async (path) => {
    const api = without('calendar.view', 'calendar.create')
    await openPage(path, api)
    expect(api.requests.filter((request) => request.path.startsWith('/calendar'))).toEqual([])
  })
})

describe('the phone calendar', () => {
  const path = '/en/app/calendar/phone'

  it('makes an address without amounts, shows it once, and lists it', async () => {
    const api = calendarApi()
    const view = await openPage(path, api)
    expect(words(view, 'feeds')).toContain('You made none yet.')
    expect(view.wrapper.text()).toContain('Off at first: the company that runs your calendar app')
    await view.click(view.wrapper.get('[name="include-dues"]').element)
    await view.submit('feed-form')
    expect(api.calls('POST', '/calendar-feeds')[0]!.body).toEqual({ name: 'Malyaty', include: ['in', 'out'], shows_amounts: false })
    const url = (view.get('feed-url').element as HTMLInputElement).value
    expect(url).toMatch(/^http:.*-secret\.ics$/)
    expect(view.get('feed-open').attributes('href')).toBe(url.replace('http:', 'webcal:'))
    expect(document.activeElement).toBe(view.get('feed-ready').element)
    const write = vi.spyOn(navigator.clipboard, 'writeText').mockResolvedValue()
    await view.press('feed-copy')
    expect(write).toHaveBeenCalledWith(url)
    await view.press('feed-done')
    expect(wordsOf(view.wrapper)).not.toContain('secret')
    expect(words(view, 'feeds')).toContain('Malyaty money in and money out · without amounts · made 12 Jan 2027')
    expect(words(view, 'feeds-password')).toBe('When you change your password, all of them stop working and you make new ones.')
  })

  it('asks for a name and for something to show', async () => {
    const api = calendarApi()
    const view = await openPage(path, api)
    await view.fill({ name: ' ' })
    for (const what of ['in', 'out', 'dues']) await view.click(view.wrapper.get(`[name="include-${what}"]`).element)
    await view.submit('feed-form')
    expect(words(view, 'feed-form')).toContain('Give it a name.')
    expect(words(view, 'include-problem')).toBe('Choose at least one.')
    expect(api.calls('POST', '/calendar-feeds')).toHaveLength(0)
  })

  it('says what to do when the answer got lost', async () => {
    const view = await openPage(path, calendarApi())
    loseAnswers('POST', '/calendar-feeds')
    await view.submit('feed-form')
    expect(words(view, 'feed-lost')).toContain('If "Malyaty" is in the list below, its address was made')
    expect(view.wrapper.findAll('[data-feed]')).toHaveLength(1)
    expect(view.has('form-error')).toBe(false)
  })

  it('shows the words of the API when there are ten already', async () => {
    const api = calendarApi()
    api.feeds = Array.from({ length: 10 }, (_, index) => data.feed({ id: `f${index}` }))
    const view = await openPage(path, api)
    await view.submit('feed-form')
    expect(words(view, 'form-error')).toBe('API message for feed_limit_reached')
  })

  it.each([['', false], [' also when the answer got lost', true]])('switches one off after asking%s', async (_when, isLost) => {
    const api = calendarApi()
    api.feeds = [data.feed()]
    const view = await openPage(path, api)
    await view.press('feed-revoke')
    expect(wordsOf(view.dialog())).toContain('Its address stops working')
    if (isLost) loseAnswers('DELETE', `/calendar-feeds/${data.ids.feed}`)
    await view.inDialog('confirm')
    expect(view.wrapper.findAll('[data-feed]')).toHaveLength(0)
    expect(api.feeds).toEqual([])
    expect(document.activeElement).toBe(view.get('feeds').element)
  })

  it('makes none for somebody who may only look', async () => {
    const api = without('calendar.create')
    api.feeds = [data.feed({ can: { update: false, delete: true } })]
    const view = await openPage(path, api)
    expect(view.has('feed-form')).toBe(false)
    expect(view.has('feed-revoke')).toBe(true)
  })
})
