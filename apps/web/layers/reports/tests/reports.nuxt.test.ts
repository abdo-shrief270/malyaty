import { beforeEach, describe, expect, it } from 'vitest'
import { useCapabilities } from '#imports'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { ids as accountIds } from '../../accounts/tests/fixtures/accounts'
import { ids as categoryIds } from '../../categories/tests/fixtures/categories'
import { ids as contactIds } from '../../contacts/tests/fixtures/contacts'
import * as data from './fixtures/reports'
import { everyKey, ReportsApi, viewer } from './support/reports-api'
import { go, holdAnswers, onFixtureDay, openPage, pause, toShop } from './support/view'

// The page /app/reports: its three views, the period and the filters.
isolateTests()
beforeEach(onFixtureDay)

const { egp } = data
const path = '/en/app/reports'
const home = `[data-entry="${categoryIds.home}"]`

describe('by category', () => {
  it('says first what was spent, and how that compares', async () => {
    const view = await openPage(path, new ReportsApi())
    expect(view.text('report-sentence')).toBe('You spent EGP 12,430 this month, EGP 800 less than by this day last month.')
    expect(view.text('report-previous')).toMatch(/^Compared with 1 ?– ?22 Nov 2026: EGP 13,230 spent\.$/)
    // The current month is the API's to know.
    expect(view.asked('by-category')).toEqual({})
  })

  it('says it in Arabic', async () => {
    const view = await openPage('/app/reports', new ReportsApi())
    expect(view.text('report-sentence')).toBe('صرفت 12,430 ج.م هذا الشهر، أقل بـ 800 ج.م من الشهر الماضي حتى مثل هذا اليوم.')
    expect(view.text('page-title')).toBe('التقارير')
  })

  it.each([
    [egp(1_243_000), 'exactly as much as by this day last month.'],
    [egp(1_000_000), 'EGP 2,430 more than by this day last month.'],
  ])('compares with %o', async (total, words) => {
    const api = new ReportsApi()
    api.byCategory = () => ({ ...data.byCategory, previous: { ...data.byCategory.previous, total } })
    expect((await openPage(path, api)).text('report-sentence')).toContain(words)
  })

  it('compares with nothing when there was nothing', async () => {
    const view = await openPage(`${path}?type=income`, new ReportsApi())
    expect(view.text('report-sentence')).toBe('You received EGP 18,450 this month.')
    expect(view.text('report-previous')).toContain('Nothing was received in the time to compare with: 1')
    expect(view.wrapper.text()).not.toMatch(/NaN|Infinity/)
  })

  it('has each category with its amount and share, and what is inside on demand', async () => {
    const view = await openPage(path, new ReportsApi())
    expect(view.wrapper.findAll('[data-entry]').map((entry) => entry.attributes('data-entry'))).toEqual([categoryIds.home, categoryIds.food, 'none', categoryIds.oldHobby])
    expect(view.textOf(home)).toMatch(/^Home EGP 7,000 56\.3% Inside \(1\)/)
    expect(view.textOf(`[data-entry="${categoryIds.oldHobby}"]`)).toMatch(/Hobbies Archived EGP 3 Less than 0\.1%/)
    const button = view.part(`${home} [data-testid="inside"]`)
    expect(button.attributes('aria-expanded')).toBe('false')
    await view.click(button.element)
    expect(button.attributes('aria-expanded')).toBe('true')
    expect(view.textsOf(`${home} [data-entry]`)).toEqual(['Home, without what is inside it EGP 1,000', 'Rent EGP 6,000 48.3%'])
    // Words of the app keep its direction, whatever name they begin with; a name has its own.
    expect(view.wrapper.findAll(`${home} [data-entry]`).map((part) => part.find('bdi').exists())).toEqual([false, true])
    // Nothing was recorded in Food itself.
    await view.click(view.part(`[data-entry="${categoryIds.food}"] [data-testid="inside"]`).element)
    expect(view.textsOf(`[data-entry="${categoryIds.food}"] [data-entry]`)[0]).toContain('Groceries')
  })

  it('leads to the transactions behind a number, with the same days and filters', async () => {
    const view = await openPage(`${path}?period=last-month&account=${accountIds.cash}&contact=${contactIds.delta}`, new ReportsApi())
    const same = { account: accountIds.cash, contact: contactIds.delta, type: 'expense', status: 'posted', from: '2026-11-01', to: '2026-11-30' }
    expect(view.linkOf(home)).toEqual({ path: '/en/app/transactions', query: { ...same, category: categoryIds.home } })
    expect(view.linkOf('[data-entry="none"]').query).toEqual({ ...same, uncategorised: 'true' })
    await view.click(view.part(`${home} [data-testid="inside"]`).element)
    // The transactions list cannot leave out what is inside.
    expect(view.part(`${home} [data-entry="own"]`).find('a').exists()).toBe(false)
    expect(view.linkOf(`${home} [data-entry="${categoryIds.rent}"]`).query.category).toBe(categoryIds.rent)
  })

  it('leads to no more than the category of the filter, also from the row around it', async () => {
    const api = new ReportsApi()
    // As the API answers: Rent alone, inside Home.
    const entry = data.byCategory.categories[0]!
    api.byCategory = () => ({ ...data.byCategory, total: egp(600_000), categories: [{ ...entry, amount: egp(600_000), share: 10_000, own_amount: egp(0) }] })
    const view = await openPage(`${path}?category=${categoryIds.rent}`, api)
    expect(view.linkOf(home).query.category).toBe(categoryIds.rent)
    await view.click(view.part(`${home} [data-testid="inside"]`).element)
    expect(view.linkOf(`${home} [data-entry="${categoryIds.rent}"]`).query.category).toBe(categoryIds.rent)
  })

  it('says that nothing was spent', async () => {
    const api = new ReportsApi()
    api.byCategory = () => data.nothingSpent
    const view = await openPage(path, api)
    expect(view.text('report-sentence')).toBe('You spent nothing this month.')
    expect(view.text('report-empty')).toBe('Nothing was spent in these days.')
    expect(view.text('report-previous')).toContain('Nothing was spent in the time to compare with')
  })

  it('goes over to what was received, and drops a category of the other kind', async () => {
    const view = await openPage(`${path}?category=${categoryIds.home}`, new ReportsApi())
    expect(view.asked('by-category')).toEqual({ 'filter[category_id]': categoryIds.home })
    await view.click(view.part('[data-type="income"]').element)
    expect(view.path()).toBe(`${path}?type=income`)
    expect(view.text('report-sentence')).toContain('You received EGP 18,450')
    expect(view.part('[data-type="income"]').attributes('aria-pressed')).toBe('true')
  })

  it('takes the kind of the category that is chosen', async () => {
    const view = await openPage(`${path}?category=${categoryIds.salary}`, new ReportsApi())
    expect(view.part('[data-type="income"]').attributes('aria-pressed')).toBe('true')
    expect(view.asked('by-category')).toEqual({ 'filter[category_id]': categoryIds.salary })
  })
})

describe('the period', () => {
  it.each([
    ['last-month', { from: '2026-11-01', to: '2026-11-30' }, 'last month, EGP 800 less than the month before.'],
    ['this-year', { from: '2026-01-01', to: '2026-12-31' }, 'this year, EGP 800 less than by this day last year.'],
    ['last-12-months', { from: '2026-01-01', to: '2026-12-31' }, 'in the last 12 months, EGP 800 less than by this day a year earlier.'],
  ])('%s', async (period, days, words) => {
    const view = await openPage(path, new ReportsApi())
    await view.choose('period', period)
    expect(view.path()).toBe(`${path}?period=${period}`)
    expect(view.asked('by-category')).toEqual(days)
    expect(view.text('report-sentence')).toContain(words)
  })

  it('starts own days with the ones on screen, and waits until a day is typed', async () => {
    const api = new ReportsApi()
    // The first days of a month are compared with the same days of the one before, not with the days right before them.
    api.byCategory = () => ({ ...data.byCategory, previous: { ...data.byCategory.previous, from: '2026-10-01', to: '2026-10-09' } })
    const view = await openPage(`${path}?period=last-month`, api)
    await view.choose('period', 'days')
    expect(view.path()).toBe(`${path}?period=days&from=2026-11-01&to=2026-11-30`)
    const asked = api.calls('GET', '/reports/by-category').length
    await view.part('input[name="to"]').setValue('0002-11-09')
    await pause()
    expect(api.calls('GET', '/reports/by-category')).toHaveLength(asked)
    await view.part('input[name="to"]').setValue('2026-11-09')
    await pause()
    expect(view.asked('by-category')).toEqual({ from: '2026-11-01', to: '2026-11-09' })
    expect(view.text('report-sentence')).toBe('You spent EGP 12,430 from 1 Nov 2026 to 9 Nov 2026, EGP 800 less than from 1 Oct 2026 to 9 Oct 2026.')
    await view.choose('period', 'this-month')
    expect(view.path()).toBe(`${path}?period=this-month`)
  })

  it.each([
    ['en', 'EGP 800 less than on 8 Nov 2026.'],
    ['ar', 'أقل بـ 800 ج.م من يوم 8 نوفمبر 2026.'],
  ])('names the one day that a day is compared with, in %s', async (locale, words) => {
    const api = new ReportsApi()
    api.byCategory = () => ({ ...data.byCategory, previous: { ...data.byCategory.previous, from: '2026-11-08', to: '2026-11-08' } })
    const view = await openPage(`${locale === 'en' ? path : '/app/reports'}?period=days&from=2026-11-09&to=2026-11-09`, api)
    expect(view.text('report-sentence')).toContain(words)
  })

  it.each([
    ['from=2026-02-30&to=2026-03-01', 'Choose the first and the last day.'],
    ['from=2026-03-02&to=2026-03-01', 'This day is before the first one.'],
    ['from=2020-01-01&to=2026-03-01', 'Choose 5 years or less.'],
  ])('asks for nothing with %s', async (days, words) => {
    const api = new ReportsApi()
    const view = await openPage(`${path}?period=days&${days}`, api)
    expect(view.text('choose-days')).toBe(words)
    expect(api.requests.filter((request) => request.path.startsWith('/reports'))).toEqual([])
  })

  it('forgets a value in the address that is none', async () => {
    const view = await openPage(`${path}?view=profit&period=ever&interval=day&type=transfer&account=x`, new ReportsApi())
    expect(view.text('report-sentence')).toContain('You spent')
    expect(view.asked('by-category')).toEqual({})
  })
})

describe('month by month', () => {
  const trend = `${path}?view=trend`

  it('shows the last 12 months as one sentence, a chart and a list with every number', async () => {
    const api = new ReportsApi()
    api.trend = (period) => data.trend(period, 'month', (index) => (index === 11 ? [1_845_000, 1_900_000] : [1_000_000, 900_000]))
    const view = await openPage(trend, api)
    expect(view.asked('trend')).toEqual({ from: '2026-01-01', to: '2026-12-31', interval: 'month' })
    expect(view.text('report-sentence')).toBe('EGP 128,450 came in and EGP 118,000 went out in the last 12 months: EGP 10,450 more came in than went out.')
    expect(view.wrapper.findAll('rect[data-tone="in"]')).toHaveLength(12)
    expect(view.wrapper.findAll('rect[data-tone="out"]')).toHaveLength(12)
    expect(view.part('svg[role="img"]').attributes('aria-label')).toMatch(/each month.*2026\. The numbers are in the list below\./)
    // Time runs from left to right, also in Arabic; the list has the newest first.
    expect(view.part('svg[role="img"]').element.closest('[dir]')?.getAttribute('dir')).toBe('ltr')
    const rows = view.textsOf('tbody tr')
    expect(rows).toHaveLength(12)
    expect(rows[0]).toMatch(/Dec 2026 So far.*\+18,450.*19,000.*-550/)
    expect(view.linkOf('tbody tr:nth-child(2) td:nth-child(2)').query).toEqual({ type: 'income', status: 'posted', from: '2026-11-01', to: '2026-11-30' })
    expect(view.part('tbody tr:nth-child(2) a').attributes('aria-label')).toBe('In, Nov 2026: EGP\u00A010,000')
  })

  it.each([
    [[100_000, 150_000], 'EGP 1,000 came in and EGP 1,500 went out this month: EGP 500 more went out than came in.'],
    [[100_000, 100_000], 'EGP 1,000 came in and as much went out this month.'],
    [[0, 0], 'Nothing was recorded this month.'],
  ] as const)('says which of %o is more', async ([income, expense], words) => {
    const api = new ReportsApi()
    api.trend = (period) => data.trend(period, 'month', () => [income, expense])
    const view = await openPage(`${trend}&period=this-month`, api)
    expect(view.text('report-sentence')).toBe(words)
    expect(view.has('chart')).toBe(income > 0)
  })

  it('goes by weeks, and says which are cut off', async () => {
    const view = await openPage(`${trend}&period=last-month`, new ReportsApi())
    await view.choose('interval', 'week')
    expect(view.asked('trend')).toMatchObject({ interval: 'week' })
    expect(view.text('tab-trend')).toBe('Week by week')
    const rows = view.textsOf('tbody tr')
    expect(rows).toHaveLength(5)
    expect(rows.at(0)).toMatch(/28 ?– ?30 Nov 2026 Part of the week/)
    expect(rows.at(1)).not.toContain('Part of')
    expect(rows.at(-1)).toMatch(/1 ?– ?6 Nov 2026 Part of the week/)
  })

  it('leaves out the months of this year that have not begun', async () => {
    const api = new ReportsApi()
    api.trend = (period) => data.trend({ ...period, to: '2027-03-31' }, 'month', (index) => (index < 12 ? [100, 100] : [0, 0]))
    const view = await openPage(`${trend}&period=this-year`, api)
    expect(view.wrapper.findAll('tbody tr')).toHaveLength(12)
  })

  it('has only one side with a category, and speaks of no difference', async () => {
    const api = new ReportsApi()
    api.trend = (period) => data.trend(period, 'month', () => [0, 5_000])
    const view = await openPage(`${trend}&category=${categoryIds.food}`, api)
    expect(view.text('report-sentence')).toBe('You spent EGP 600 in the last 12 months.')
    expect(view.textsOf('thead th')).toEqual(['Period', 'Out'])
    expect(view.wrapper.find('rect[data-tone="in"]').exists()).toBe(false)
    expect(view.linkOf('tbody tr').query.category).toBe(categoryIds.food)
  })

  it('lists 12 of 60 months until somebody asks for all, and holds amounts of 15 digits', async () => {
    const api = new ReportsApi()
    api.trend = (period) => data.trend(period, 'month', () => [150_000_000_000_000, 149_999_999_999_999])
    const view = await openPage(`${trend}&period=days&from=2022-01-01&to=2026-12-31`, api)
    expect(view.wrapper.findAll('tbody tr')).toHaveLength(12)
    expect(view.text('all-buckets')).toBe('Show all 60')
    await view.press('all-buckets')
    expect(view.wrapper.findAll('tbody tr')).toHaveLength(60)
    expect(document.activeElement).toBe(view.get('all-buckets').element)
    expect(view.textsOf('tbody tr')[59]).toContain('1,499,999,999,999.99')
  })
})

describe('money in and out', () => {
  const cash = `${path}?view=cash-flow`
  const steps = (view: Awaited<ReturnType<typeof openPage>>) => view.wrapper.findAll('[data-testid="steps"] [data-step]').map((step) => step.attributes('data-step'))

  it('goes from the start to the end, without the lines that are nothing', async () => {
    const view = await openPage(cash, new ReportsApi())
    expect(view.text('report-sentence')).toBe('You have EGP 46,020 now, EGP 6,020 more than at the start.')
    expect(steps(view)).toEqual(['start_balance', 'income', 'expense', 'end_balance'])
    expect(view.textsOf('[data-testid="steps"] > div')).toEqual(['You had EGP 40,000', 'In EGP +18,450', 'Out EGP -12,430', 'You have EGP 46,020'])
    expect(view.linkOf('[data-step="expense"]').query).toEqual({ type: 'expense', status: 'posted', from: '2026-12-01', to: '2026-12-31' })
    expect(view.has('missing')).toBe(false)
    expect(view.has('hidden-moves')).toBe(false)
    // One month: a column for the start and one for the end, and no list of one.
    expect(view.wrapper.findAll('rect[data-tone="balance"]')).toHaveLength(2)
    expect(view.wrapper.find('[data-bucket]').exists()).toBe(false)
  })

  it('has every line that is something, and why a hidden account is there', async () => {
    const api = new ReportsApi()
    api.cashFlow = (period) => data.cashFlow(period, 100_000, () => ({ opening_balances: 5_000, income: 0, expense: 0, moved_in: 2_000, moved_out: 3_000, rate_difference: -700 }), { is_converted: true })
    const view = await openPage(cash, api)
    expect(view.textsOf('[data-testid="steps"] > div')).toEqual(['You had EGP 1,000', 'Already there when the account was added EGP +50', 'In EGP 0', 'Out EGP 0', 'Moved in from other accounts EGP +20', 'Moved out to other accounts EGP -30', 'Change in exchange rates EGP -7', 'You have EGP 1,033'])
    expect(view.text('hidden-moves')).toContain('an account you cannot see')
    expect(view.text('converted')).toContain('Egyptian Pound')
    expect(view.part('[data-step="moved_out"]').find('a').exists()).toBe(false)
  })

  it('has what was lent and borrowed apart from what came in and went out', async () => {
    const api = new ReportsApi()
    api.cashFlow = (period) => data.cashFlow(period, 100_000, () => ({ income: 9_000, expense: 4_000, loans_in: 2_000, loans_out: 5_000 }))
    const view = await openPage(cash, api)
    expect(view.textsOf('[data-testid="steps"] > div')).toEqual([
      'You had EGP 1,000',
      'In EGP +90',
      'Out EGP -40',
      'Lent and borrowed: in You borrowed it, or it was paid back to you. Not counted as income. EGP +20',
      'Lent and borrowed: out You lent it, paid it back or paid it for others. Not counted as spending. EGP -50',
      'You have EGP 1,020',
    ])
    expect(view.part('[data-step="loans_out"]').find('a').exists()).toBe(false)
  })

  it('says nothing about hidden accounts when it is about one account', async () => {
    const api = new ReportsApi()
    api.cashFlow = (period) => data.cashFlow(period, 100_000, () => ({ moved_out: 3_000 }))
    const view = await openPage(`${cash}&account=${accountIds.cash}`, api)
    expect(view.asked('cash-flow')).toEqual({ interval: 'month', 'filter[account_id]': accountIds.cash })
    expect(view.textOf('[data-step="moved_out"]')).toContain('-30')
    expect(view.has('hidden-moves')).toBe(false)
  })

  it('names what is not in the balances, and does not call that the work of the rates', async () => {
    const api = new ReportsApi()
    api.cashFlow = (period) => data.cashFlow(period, 100_000, () => ({ income: 5_000, rate_difference: -5_000 }), { is_converted: true, missing_currencies: ['USD', 'KWD'] })
    const view = await openPage(cash, api)
    expect(view.text('missing')).toMatch(/US Dollar and Kuwaiti Dinar/)
    expect(view.text('report-sentence')).toBe('You have EGP 1,000 now.')
    expect(view.wrapper.text()).not.toContain('Change in exchange rates')
    expect(view.textOf('[data-step="rate_difference"]')).toContain('Difference because an exchange rate is missing')
  })

  it.each([
    ['this-month', -50_000, 'You are EGP 500 below zero now, as much as at the start.'],
    ['last-month', -50_000, 'You were EGP 500 below zero on 30 Nov 2026, as much as at the start.'],
    ['last-month', 50_000, 'You had EGP 500 on 30 Nov 2026, as much as at the start.'],
  ])('%s with %i', async (period, start, words) => {
    const api = new ReportsApi()
    api.cashFlow = (days) => data.cashFlow(days, start, () => ({ income: 100, expense: 100 }))
    const view = await openPage(`${cash}&period=${period}`, api)
    expect(view.text('report-sentence')).toBe(words)
    expect(view.textOf('[data-step="end_balance"]')).toContain(period === 'this-month' ? 'You have' : 'You had at the end')
  })

  it('compares nothing that a number cannot hold', async () => {
    const api = new ReportsApi()
    api.cashFlow = (period) => {
      const report = data.cashFlow(period, -9_007_199_254_740_991, () => ({}))
      return { ...report, totals: { ...report.totals, income: egp(9_007_199_254_740_991), end_balance: egp(9_007_199_254_740_991) } }
    }
    expect((await openPage(cash, api)).text('report-sentence')).toBe('You have EGP 90,071,992,547,409.91 now.')
  })

  it('has each month of a longer period, with what is in it', async () => {
    const view = await openPage(`${cash}&period=this-year`, new ReportsApi())
    expect(view.wrapper.findAll('[data-bucket]')).toHaveLength(12)
    expect(view.textOf('[data-bucket="2026-11-01"]')).toMatch(/^Nov 2026 At the end EGP 106,220 In EGP \+18,450 Out EGP -12,430$/)
    expect(view.linkOf('[data-bucket="2026-11-01"] [data-step="income"]').query).toMatchObject({ type: 'income', from: '2026-11-01', to: '2026-11-30' })
  })

  it('says that somebody has nothing, with the statement, when the accounts come to zero', async () => {
    const api = new ReportsApi()
    api.cashFlow = (period) => data.cashFlow(period, 0, () => ({}))
    const view = await openPage(cash, api)
    expect(view.text('report-sentence')).toBe('You have EGP 0 now, as much as at the start.')
    expect(view.textsOf('[data-testid="steps"] > div')).toEqual(['You had EGP 0', 'In EGP 0', 'Out EGP 0', 'You have EGP 0'])
    // There is nothing to draw.
    expect(view.has('chart')).toBe(false)
  })

  it('says that there are no accounts', async () => {
    const api = new ReportsApi()
    api.accounts = []
    api.cashFlow = (period) => data.cashFlow(period, 0, () => ({}))
    const view = await openPage(cash, api)
    expect(view.text('report-sentence')).toBe('There are no accounts yet, so there is nothing to show here.')
    expect(view.has('steps')).toBe(false)
  })

  it('leaves the filters it has not for the other views, and says so', async () => {
    const view = await openPage(`${path}?contact=${contactIds.delta}&account=${accountIds.cash}`, new ReportsApi())
    expect(view.text('more-filters')).toBe('Filters (2)')
    const link = view.get('tab-cash-flow').attributes('href')!
    await go(link.replaceAll('%2F', '/'))
    expect(view.asked('cash-flow')).toEqual({ interval: 'month', 'filter[account_id]': accountIds.cash })
    expect(view.text('unused-filters')).toContain('Not used here: Contact.')
    expect(view.has('contact-picker')).toBe(false)
    expect(view.get('tab-by-category').attributes('href')).toContain(`contact=${contactIds.delta}`)
  })
})

describe('the filters', () => {
  it('narrow the report down, and are cleared together without losing the focus', async () => {
    const view = await openPage(path, new ReportsApi())
    expect(view.get('more-filters').attributes('aria-expanded')).toBe('false')
    await view.press('more-filters')
    await view.pick('account-picker', 'Pocket')
    await view.pick('category-picker', 'Food')
    expect(view.asked('by-category')).toEqual({ 'filter[account_id]': accountIds.cash, 'filter[category_id]': categoryIds.food })
    expect(view.text('used-filters')).toBe('Only what fits your filters is counted.')
    await view.press('clear-filters')
    expect(view.path()).toBe(path)
    expect(view.asked('by-category')).toEqual({})
    expect(document.activeElement).toBe(view.get('more-filters').element)
  })

  it('offers to take away one that the API refuses', async () => {
    const api = new ReportsApi()
    const answer = api.byCategory
    api.on('GET', '/reports/by-category', (request) => (request.query.has('filter[tag_id]') ? fail(422, 'validation_failed', { fields: { 'filter.tag_id': ['This tag does not exist in this workspace.'] } }) : { body: { data: answer(request) } }))
    const view = await openPage(`${path}?tag=${categoryIds.eid}&period=this-month`, api)
    expect(view.text('filter-gone')).toContain('One of the filters does not fit any more.')
    await view.press('filter-gone-clear')
    expect(view.path()).toBe(`${path}?period=this-month`)
    expect(view.text('report-sentence')).toContain('You spent')
    expect(document.activeElement).toBe(view.get('more-filters').element)
  })

  it('shows the newest answer when an older one comes late', async () => {
    const api = new ReportsApi()
    const view = await openPage(path, api)
    const held = holdAnswers('GET', '/reports/by-category')
    await view.click(view.part('[data-type="income"]').element)
    await view.click(view.part('[data-type="expense"]').element)
    expect(held.waiting()).toBe(2)
    expect(view.has('loading')).toBe(true)
    held.stop()
    await held.release()
    await held.release()
    expect(view.text('report-sentence')).toContain('You spent')
  })
})

describe('who may see it', () => {
  it('says so to who may not, and asks for nothing', async () => {
    const api = new ReportsApi(everyKey.filter((key) => key !== 'reports.view'))
    const view = await openPage(path, api)
    expect(view.wrapper.text()).toContain('Your role in this workspace does not include this page.')
    expect(view.wrapper.find('[data-nav-key="reports"]').exists()).toBe(false)
    expect(api.requests.filter((request) => request.path.startsWith('/reports'))).toEqual([])
  })

  it('is there for a viewer, with the filters and the links', async () => {
    const view = await openPage(path, viewer())
    expect(view.wrapper.get('[data-nav-key="reports"]').text()).toBe('Reports')
    expect(view.linkOf(home).path).toBe('/en/app/transactions')
    expect(view.has('more-filters')).toBe(true)
  })

  it('has no link and no filter that the member has no right to', async () => {
    const api = new ReportsApi(['reports.view'])
    const view = await openPage(path, api)
    expect(view.textOf(home)).toContain('EGP 7,000')
    expect(view.part(home).find('a').exists()).toBe(false)
    expect(view.has('more-filters')).toBe(false)
    for (const list of ['/accounts', '/categories', '/contacts', '/transactions']) expect(api.calls('GET', list)).toEqual([])
    await view.choose('period', 'last-month')
    expect(view.text('report-sentence')).toContain('last month')
  })

  it.each(['by-category', 'trend', 'cash-flow'])('tries %s again after an error', async (name) => {
    const api = new ReportsApi()
    api.on('GET', `/reports/${name}`, fail(503, 'server_error'))
    const view = await openPage(`${path}?view=${name}`, api)
    expect(view.has('error-state')).toBe(true)
    const works = new ReportsApi()
    api.on('GET', `/reports/${name}`, (request) => works.handle('GET', `/api/v1/reports/${name}?${request.query}`, request.headers, null))
    await view.click(view.get('error-state').get('button').element)
    expect(view.has('report-sentence')).toBe(true)
    expect(document.activeElement?.id).toBe('report')
  })

  it('shows nothing of one workspace in the next', async () => {
    const view = await openPage(path, new ReportsApi())
    const held = holdAnswers('GET', '/reports/by-category')
    await view.choose('period', 'last-month')
    await toShop()
    expect(view.path()).toBe('/en/app')
    await held.release()
    expect(view.has('report-sentence')).toBe(false)
    expect(useCapabilities().capabilities.value?.workspace.type).toBe('business')
  })
})

it('asks again whenever somebody comes back to it', async () => {
  const api = new ReportsApi()
  const view = await openPage(path, api)
  api.byCategory = () => ({ ...data.byCategory, total: egp(2_000_000) })
  await go('/en/app/transactions')
  await go(path)
  await settle()
  expect(view.text('report-sentence')).toContain('EGP 20,000')
})
