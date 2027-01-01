import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAccounts, useRouter } from '#imports'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { wordsOf } from '../../budgets/tests/support/words'
import { loseAnswers, openPage, toShop } from '../../transactions/tests/support/view'
import * as data from './fixtures/planned'
import { onPlannedDay } from './support/day'
import { everyKey, PlannedApi } from './support/planned-api'

// The number on top of the home page with its tile, its chart and what is coming up, and the page Ahead.
isolateTests()
beforeEach(onPlannedDay)
afterEach(() => vi.restoreAllMocks())

type View = Awaited<ReturnType<typeof openPage>>
const words = (view: View, testId: string) => wordsOf(view.get(testId))
const has = async (view: View, testId: string) => vi.waitFor(() => expect(view.has(testId)).toBe(true), { timeout: 5000 })
const without = (...keys: RegExp[]) => new PlannedApi(everyKey.filter((key) => !keys.some((gone) => gone.test(key))))
const home = [{ key: 'account_balances', size: 'sm' }, { key: 'forecast_chart', size: 'lg' }, { key: 'safe_to_spend', size: 'lg' }, { key: 'upcoming', size: 'md' }]
const homeApi = () => new PlannedApi().showWidgets(home)

async function openHome(api: PlannedApi, path = '/en/app'): Promise<View> {
  const view = await openPage(path, api)
  await has(view, 'safe-to-spend')
  await settle()
  await settle()
  return view
}

describe('the home page', () => {
  it('opens with what can be spent, and asks for it once for all of its parts', async () => {
    const api = homeApi()
    const view = await openHome(api)
    expect(words(view, 'hero')).toBe('You can spend EGP 27,000 until payday on 28 January How is it worked out?')
    expect(view.get('safe-how').attributes('href')).toBe('/en/app/ahead#worked-out')
    expect(words(view, 'to-pay')).toBe('To pay before payday EGP 19,250')
    await has(view, 'forecast-widget')
    expect(words(view, 'forecast-widget')).toContain('Your balance until payday')
    expect(words(view, 'forecast-widget')).toContain('28 Jan, Salary')
    expect(api.calls('GET', '/safe-to-spend')).toHaveLength(1)
    expect(api.calls('GET', '/forecast').map((call) => call.query.get('months'))).toEqual(['1'])
  })

  it('says it in Arabic', async () => {
    const view = await openHome(homeApi(), '/app')
    expect(words(view, 'hero')).toBe('تقدر تصرف 27,000 ج.م حتى راتبك يوم 28 يناير كيف حُسب؟')
    expect(words(view, 'to-pay')).toContain('تدفعه قبل الراتب')
    expect(words(view, 'upcoming')).toContain('15 يناير · بعد 3 أيام')
  })

  it('has words of its own for too little, and no minus', async () => {
    const api = homeApi()
    api.inAccounts = 1_200_000
    const view = await openHome(api)
    expect(words(view, 'hero')).toContain('You will be short by EGP 7,250 until payday')
    expect(words(view, 'hero')).not.toContain('-')
  })

  it.each([
    ['another income', 'Rent of the shop', 'until Rent of the shop on 28 January', 'To pay until 28 Jan'],
    ['an income without a name', null, 'until your next income on 28 January', 'To pay until 28 Jan'],
  ])('does not call it payday for %s', async (_what, title, until, tile) => {
    const api = homeApi()
    api.movements = api.movements.map((one) => (one.group === 'income' ? { ...one, title } : one))
    const view = await openHome(api)
    expect(words(view, 'safe-until')).toBe(until)
    expect(words(view, 'to-pay')).toContain(tile)
  })

  it('goes to the end of the month without an income, and names a currency without a rate', async () => {
    const api = homeApi()
    api.movements = api.movements.filter((one) => one.group !== 'income')
    api.missing = ['USD']
    const view = await openHome(api)
    expect(words(view, 'safe-until')).toBe('until the end of the month')
    expect(words(view, 'safe-missing')).toContain('Without USD')
  })

  it('asks for the money there is where no account is yet, and lets the empty cards be quiet', async () => {
    const view = await openHome(homeApi().startEmpty())
    expect(words(view, 'hero')).toContain('Add the money you have')
    expect(view.has('safe-amount')).toBe(false)
    expect(view.has('safe-add-account')).toBe(true)
    await has(view, 'forecast-widget')
    expect(words(view, 'forecast-widget')).toContain('once something is planned')
  })

  it('shows what is coming up with a way to each, and the calendar', async () => {
    const view = await openHome(homeApi())
    await has(view, 'upcoming')
    expect(words(view, 'upcoming')).toContain(
      "Coming up Calendar Electricity and internet 15 Jan · in 3 days about EGP 1,350 Rent 20 Jan · in 8 days EGP 9,000 Nile Bank card 25 Jan · in 13 days EGP 6,900 Gam'eya 26 Jan · in 14 days EGP 2,000 Salary 28 Jan · in 16 days EGP +22,000",
    )
    expect(view.get('see-all').attributes('href')).toBe('/en/app/calendar')
    const links = view.get('upcoming').findAll('li a').map((link) => link.attributes('href'))
    expect(links).toEqual([data.ids.electricity, data.ids.rent, data.ids.gameya, data.ids.salary].map((id) => `/en/app/scheduled/${id}`))
  })

  it('leads to the page of the card, whatever month its statement is of', async () => {
    const api = new PlannedApi([...everyKey, 'credit_cards.view']).showWidgets(home)
    api.movements = api.movements.filter((one) => one.group === 'card')
    const view = await openHome(api)
    await has(view, 'upcoming')
    const links = view.get('upcoming').findAll('li a').map((link) => link.attributes('href'))
    expect(links).toEqual(Array(5).fill(`/en/app/cards/${data.ids.card}`))
    expect(words(view, 'upcoming')).toContain('25 Jan · in 13 days EGP 6,900 Nile Bank card 25 Feb · in 44 days about EGP 6,000')
  })

  it('says on payday that the salary waits, and that it is not in the number', async () => {
    const api = homeApi()
    api.movements = [data.salaryWaits, ...api.movements]
    const view = await openHome(api)
    expect(words(view, 'hero')).toContain('You can spend EGP 27,000')
    expect(words(view, 'waiting-income')).toBe('Salary (EGP 22,000) is due today and not counted yet. Confirm it once it has arrived. Open it')
    expect(view.get('waiting-income').get('a').attributes('href')).toBe(`/en/app/scheduled/${data.ids.salary}`)
  })

  it('says it in Arabic too, and since when', async () => {
    const api = homeApi()
    api.movements = [{ ...data.salaryWaits, planned_on: '2027-01-10' }, ...api.movements]
    expect(words(await openHome(api, '/app'), 'waiting-income')).toBe('كان موعد Salary (22,000 ج.م) يوم 10 يناير، ولم يُحسب بعد. أكّده عندما يصلك. افتحه')
  })

  it('asks for no number where the role shows no balances, and says so', async () => {
    const api = without(/^accounts\.view$/).showWidgets(home)
    const view = await openHome(api)
    await has(view, 'forecast-widget')
    for (const part of ['safe-closed', 'to-pay-closed', 'chart-closed']) expect(words(view, part)).toBe('Your role does not show balances, so this is not here.')
    expect(view.has('look-ahead')).toBe(false)
    expect([...api.calls('GET', '/safe-to-spend'), ...api.calls('GET', '/forecast')]).toHaveLength(0)
  })

  it('links nothing the member may not open, and says what is late or does not count', async () => {
    const api = without(/^scheduled\./, /^dues\./).showWidgets(home)
    api.movements = [{ ...api.movements[1]!, on: data.today, planned_on: '2027-01-08' }, { ...data.noorPays, on: data.today, planned_on: data.today, counts: false, worth: null, record: { type: 'something_new', id: 'x' }, kind: 'new_kind' }]
    const view = await openHome(api)
    await has(view, 'upcoming')
    expect(view.get('upcoming').findAll('li a')).toHaveLength(0)
    expect(words(view, 'upcoming')).toContain('was due 8 Jan Late')
    expect(words(view, 'upcoming')).toContain('Al Noor 12 Jan · today Not in the sums: there is no exchange rate for it.')
  })

  it('can be tried again, and asks again when a balance changes', async () => {
    const api = homeApi()
    let isDown = true
    api.on('GET', '/safe-to-spend', () => (isDown ? fail(503, 'server_error') : { body: { data: api.safe() } }))
    const view = await openHome(api)
    isDown = false
    await view.click(view.get('hero').get('button').element)
    expect(words(view, 'hero')).toContain('27,000')
    api.inAccounts -= 100_000
    api.accounts = api.accounts.map((account, index) => (index ? account : { ...account, current_balance: { ...account.current_balance, amount: 1 } }))
    await useAccounts().refresh()
    await settle()
    expect(words(view, 'hero')).toContain('26,000')
  })

  it('shows nobody the number of the workspace before', async () => {
    const api = homeApi()
    const view = await openHome(api)
    api.on('GET', '/safe-to-spend', fail(503, 'server_error'))
    await toShop()
    expect(wordsOf(view.wrapper)).not.toContain('27,000')
  })
})

describe('the page Ahead', () => {
  it('says the lowest day, draws it and has it as a table', async () => {
    const view = await openPage('/en/app/ahead', new PlannedApi())
    expect(words(view, 'lowest')).toBe('The lowest your balance gets EGP 16,300 on 26 March, 2 days before your salary')
    expect(view.wrapper.findAll('[data-testid="chart-mark"]').map(wordsOf)).toEqual(['16,300 on 26 Mar'])
    expect(view.has('line-second')).toBe(false)
    expect(view.has('chart-legend')).toBe(false)
    await view.press('as-table')
    const rows = view.get('forecast-table').findAll('tbody tr').map(wordsOf)
    expect(rows[0]).toBe('January 2027 22,000 19,250 49,000')
    expect(rows).toHaveLength(4)
  })

  it('looks further, and keeps that in the address', async () => {
    const api = new PlannedApi()
    const view = await openPage('/en/app/ahead', api)
    await view.click(view.wrapper.get('[data-span="12"]').element)
    expect(useRouter().currentRoute.value.query).toEqual({ months: '12' })
    expect(api.calls('GET', '/forecast').at(-1)!.query.get('months')).toBe('12')
    expect(view.wrapper.get('[data-span="12"]').attributes('aria-pressed')).toBe('true')
    expect(words(view, 'day-by-day')).toContain('12 Jan 2028')
  })

  it('goes through the days with the keyboard', async () => {
    const view = await openPage('/en/app/ahead', new PlannedApi())
    const days = view.get('chart-days')
    await days.trigger('focus')
    expect(days.attributes('aria-valuetext')).toBe('today: EGP 46,250')
    for (const key of ['ArrowRight', 'ArrowRight', 'ArrowRight']) await days.trigger('keydown', { key })
    expect(words(view, 'chart-tip')).toBe('15 January EGP 44,900')
    await days.trigger('keydown', { key: 'End' })
    expect(days.attributes('aria-valuetext')).toBe('12 April: EGP 38,300')
    await days.trigger('keydown', { key: 'Escape' })
    expect(view.has('chart-tip')).toBe(false)
  })

  it('says that the money runs out without a lonely minus', async () => {
    const api = new PlannedApi()
    api.inAccounts = 1_200_000
    const view = await openPage('/app/ahead', api)
    expect(words(view, 'lowest')).toBe('رصيدك لن يكفي. أكثر ما سينقصك 17,950 ج.م يوم 26 مارس، قبل راتبك بيومين')
    expect(words(view, 'worked-out-sum')).toBe('سينقصك حتى 28 يناير 7,250 ج.م')
  })

  it.each([['2027-01-27', 'قبل راتبك بيوم'], ['2027-01-25', 'قبل راتبك بـ3 أيام'], ['2027-01-14', 'قبل راتبك بـ14 يومًا']])('counts the days from %s to the next income in Arabic', async (on, text) => {
    const api = new PlannedApi()
    api.movements = [{ ...data.movements.find((one) => one.group === 'bills')!, on, planned_on: on }, data.movements.find((one) => one.group === 'income')!]
    expect(words(await openPage('/app/ahead', api), 'lowest')).toContain(text)
  })

  it('works out the number line by line, with a name for a group it does not know', async () => {
    const api = new PlannedApi()
    api.on('GET', '/safe-to-spend', () => {
      const now = api.safe()
      return { body: { data: { ...now, groups: [...now.groups, { group: 'zakat', amount: data.egp(5), count: 1 }] } } }
    })
    const view = await openPage('/en/app/ahead', api)
    expect(words(view, 'worked-out')).toContain("In your accounts now EGP 46,250 Bills and rent EGP -10,350 Card EGP -6,900 Gam'eya EGP -2,000 Something else EGP -5 You can spend until 28 Jan EGP 27,000")
  })

  it.each([['/en/app/ahead', "Gam'eya EGP -2,000 Loans and instalments EGP -500 You can spend until"], ['/app/ahead', 'القروض والأقساط -500 ج.م']])('has a line of its own for loans and instalments on %s', async (path, line) => {
    const api = new PlannedApi()
    api.movements = [data.sofa, ...api.movements]
    expect(words(await openPage(path, api), 'worked-out')).toContain(line)
  })

  it('changes what counts, and asks for the numbers again', async () => {
    const api = new PlannedApi([...everyKey, 'credit_cards.view'])
    const view = await openPage('/en/app/ahead', api)
    expect(words(view, 'worked-out-notes')).toBe('What may come in before then is not counted. Cards count in full. Your goals are not counted.')
    const before = api.calls('GET', '/safe-to-spend').length
    await view.press('change-settings')
    await view.fill({ card_payment: 'minimum' })
    await view.inDialog('settings-goals')
    await view.click(view.dialog().get('[role="switch"]').element)
    await view.submit('forecast-settings')
    expect(api.calls('PUT', '/forecast/settings')[0]!.body).toEqual({ card_payment: 'minimum', with_goals: true })
    expect(words(view, 'worked-out-notes')).toContain('Cards count with the least you have to pay. What your goals need is counted, with what you put aside for them.')
    expect(api.calls('GET', '/safe-to-spend')).toHaveLength(before + 1)
  })

  it('offers only what the workspace has', async () => {
    const view = await openPage('/en/app/ahead', new PlannedApi())
    await view.press('change-settings')
    expect(view.wrapper.find('[name="card_payment"]').exists()).toBe(false)
  })

  it('offers no change to somebody who may not make it', async () => {
    const api = new PlannedApi()
    api.settings = { ...api.settings, can: { update: false } }
    const view = await openPage('/en/app/ahead', api)
    expect(view.has('change-settings')).toBe(false)
  })

  it('keeps what was chosen when the answer got lost', async () => {
    const api = new PlannedApi()
    const view = await openPage('/en/app/ahead', api)
    await view.press('change-settings')
    await view.click(view.dialog().get('[role="switch"]').element)
    loseAnswers('PUT', '/forecast/settings')
    await view.submit('forecast-settings')
    expect(view.has('form-error')).toBe(true)
    expect(view.dialog().get('[role="switch"]').attributes('aria-checked')).toBe('true')
  })

  it('can be tried again', async () => {
    const api = new PlannedApi()
    api.on('GET', '/forecast', fail(503, 'server_error'))
    const view = await openPage('/en/app/ahead', api)
    api.on('GET', '/forecast', ({ query }) => ({ body: { data: api.forecast(query.get('months') === '3' ? '2027-04-12' : '') } }))
    await view.retry()
    expect(words(view, 'lowest')).toContain('16,300')
  })

  it('is closed to who may not see it, and asks for nothing', async () => {
    const other = without(/^forecast\./, /^planning\./)
    const closed = await openPage('/en/app/ahead', other)
    expect(closed.has('lowest')).toBe(false)
    expect(other.calls('GET', '/forecast')).toHaveLength(0)
    expect(other.calls('GET', '/safe-to-spend')).toHaveLength(0)
  })

  it('is closed without the balances too', async () => {
    const api = without(/^accounts\.view$/)
    const view = await openPage('/en/app/ahead', api)
    expect(view.has('lowest')).toBe(false)
    expect(['/forecast', '/safe-to-spend', '/scenarios', '/forecast/settings'].flatMap((path) => api.calls('GET', path))).toHaveLength(0)
  })
})
