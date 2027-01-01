import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests } from '../../../tests/support/nuxt'
import { go, holdAnswers, loseAnswers, onFixtureDay, openPage, toShop, type Page } from '../../transactions/tests/support/view'
import * as data from './fixtures/budgets'
import { BudgetsApi, budgetViewer, everyKey } from './support/budgets-api'
import { wordsOf } from './support/words'

// The plan of a month: limits, envelopes, percentages, the limits of projects, and the widget of the home page.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids, egp } = data
const PATH = '/en/app/budgets'
const textOf = (view: Page, testId: string) => wordsOf(view.get(testId))
const at = (view: Page, selector: string) => wordsOf(view.wrapper.get(selector))
const limitText = (view: Page, own: string) => at(view, `[data-budget-id="${data.limitId(own)}"]`)
const linkIn = (view: Page, selector: string) => new URL(view.wrapper.get(`${selector} [data-testid="budget-link"]`).attributes('href')!, 'http://x')
const withMode = (mode: BudgetsApi['mode'], set?: (api: BudgetsApi) => void): BudgetsApi => {
  const api = new BudgetsApi().plan(mode)
  set?.(api)
  return api
}

describe('limits', () => {
  it('says what may still be spent, and how far each category is', async () => {
    const view = await openPage(PATH, new BudgetsApi())
    expect(textOf(view, 'budget-figure')).toBe('You can still spend EGP 4,880 about EGP 488 a day for the 10 days left')
    expect(textOf(view, 'limits-total')).toBe('EGP 12,320 of EGP 17,200')
    expect(limitText(view, ids.groceries)).toBe('Weekly groceries EGP 2,800 left Spent EGP 3,200 of EGP 6,000')
    expect(limitText(view, ids.eating)).toContain('EGP 150 left')
    expect(limitText(view, ids.school)).toContain('All used')
    expect(limitText(view, ids.clothes)).toContain('EGP 220 over')
    expect(view.wrapper.findAll('[data-standing]').map((row) => row.attributes('data-standing'))).toEqual(['fine', 'near', 'fine', 'used', 'over', 'fine'])
    expect(view.has('own-numbers')).toBe(false)
  })

  it('leads from a category to what was spent there in the month', async () => {
    const view = await openPage(PATH, new BudgetsApi())
    const link = linkIn(view, `[data-budget-id="${data.limitId(ids.groceries)}"]`)
    expect(link.pathname).toBe('/en/app/transactions')
    expect(Object.fromEntries(link.searchParams)).toEqual({ type: 'expense', status: 'posted', category: ids.groceries, from: '2026-12-01', to: '2026-12-31' })
  })

  it('says what came from last month, and which limit another is inside of', async () => {
    const api = new BudgetsApi()
    api.limits = [data.limit(ids.food, 500_000), data.limit(ids.groceries, 100_000, { category: { ...data.limits[0]!.category!, parent_id: ids.food } })]
    const status = api.status.bind(api)
    api.status = (month) => {
      const now = status(month)
      return { ...now, budgets: now.budgets.map((item, index) => (index ? { ...item, ...data.usage(100_000, 320_000, -30_000) } : { ...item, ...data.usage(500_000, 0, 20_000) })) }
    }
    const view = await openPage(PATH, api)
    expect(limitText(view, ids.food)).toContain('of EGP 5,200 with EGP 200 from last month')
    expect(limitText(view, ids.groceries)).toContain('EGP 2,500 over')
    expect(limitText(view, ids.groceries)).toContain('part of the limit for Food · after EGP 300 too much last month')
  })

  it('says it when more was spent than all limits together', async () => {
    const api = new BudgetsApi()
    api.spent = { ...data.spent, [ids.school]: 2_000_000 }
    const view = await openPage(PATH, api)
    expect(textOf(view, 'budget-figure')).toBe('More than your limits by EGP 11,620 You spent EGP 28,820 of EGP 17,200')
  })

  it('reads in Arabic', async () => {
    const view = await openPage('/app/budgets', new BudgetsApi())
    expect(textOf(view, 'budget-figure')).toMatch(/ما زال بإمكانك صرف .*4,880.*حوالي 488 ج\.م في اليوم للأيام الـ 10 الباقية/)
    expect(limitText(view, ids.clothes)).toMatch(/زيادة 220 ج\.م.*صرفت 1,720 ج\.م.*من 1,500 ج\.م/)
    expect(textOf(view, 'month')).toBe('ديسمبر 2026')
  })

  it('has amounts of any size', async () => {
    const api = new BudgetsApi()
    api.limits = [data.limit(ids.school, Number.MAX_SAFE_INTEGER)]
    const view = await openPage(PATH, api)
    expect(limitText(view, ids.school)).toContain('of EGP 90,071,992,547,409.91')
  })
})

describe('the months', () => {
  it('is in the address, and both arrows lead on', async () => {
    const api = new BudgetsApi()
    const view = await openPage(`${PATH}?month=2027-01`, api)
    expect(textOf(view, 'month')).toBe('January 2027')
    expect(view.get('month-before').attributes('href')).toBe(PATH)
    expect(view.get('month-after').attributes('href')).toBe(`${PATH}?month=2027-02`)
    expect(textOf(view, 'budget-figure')).toBe('To spend in January 2027 EGP 17,200')
    expect(view.has('change-plan')).toBe(false)
    expect(view.has('budget-link')).toBe(false)
    await go(PATH)
    expect(textOf(view, 'month')).toBe('December 2026')
    expect(api.calls('GET', '/budgets/status').map(({ query }) => query.get('month'))).toEqual(['2027-01', '2026-12'])
  })

  it('goes no further than the API does, and reads no nonsense', async () => {
    const view = await openPage(`${PATH}?month=2027-12`, new BudgetsApi())
    expect(view.has('month-after')).toBe(false)
    await go(`${PATH}?month=2030-01`)
    expect(textOf(view, 'month')).toBe('December 2026')
  })

  it('says that there was no plan before the way began', async () => {
    const view = await openPage(`${PATH}?month=2026-11`, new BudgetsApi())
    expect(textOf(view, 'no-plan')).toBe('There was no plan in November 2026. This month')
    expect(view.has('change-plan')).toBe(false)
  })

  it('shows another way that held then, and says so', async () => {
    const view = await openPage(`${PATH}?month=2026-11`, withMode('envelope', (api) => (api.modeBefore = 'category_limit')))
    expect(textOf(view, 'other-way')).toBe('The plan in November 2026 was: A limit for each category.')
    expect(textOf(view, 'budget-figure')).toMatch(/^Left from November 2026/)
  })

  it('does not show the answer of the month before when that comes late', async () => {
    const view = await openPage(PATH, new BudgetsApi())
    const held = holdAnswers('GET', '/budgets/status')
    await go(`${PATH}?month=2027-01`)
    await go(`${PATH}?month=2026-11`)
    held.stop()
    await held.release()
    await held.release()
    expect(view.has('no-plan')).toBe(true)
  })
})

describe('no plan yet', () => {
  it('leads to the setup', async () => {
    const view = await openPage(PATH, withMode('none'))
    expect(view.get('empty-state').get('a').attributes('href')).toBe('/en/app/budgets/setup')
    expect(view.has('change-plan')).toBe(false)
  })

  it('offers nothing to who may not choose', async () => {
    const api = budgetViewer()
    api.plan('none')
    api.projectLimits = []
    const view = await openPage(PATH, api)
    expect(textOf(view, 'empty-state')).toBe('This workspace has no spending plan yet.')
    expect(view.has('project-limits')).toBe(false)
  })
})

describe('envelopes', () => {
  it('has what is left to share out, and what is left in each', async () => {
    const view = await openPage(PATH, withMode('envelope'))
    expect(textOf(view, 'budget-figure')).toBe('Still to share out EGP 4,800 You received EGP 22,000 this month and put EGP 17,200 in envelopes')
    expect(at(view, `[data-envelope="${ids.groceries}"]`)).toBe('Weekly groceries EGP 2,800 left of EGP 6,000')
    expect(at(view, `[data-envelope="${ids.clothes}"]`)).toMatch(/220.*taken from this envelope next month/)
    expect(view.wrapper.get(`[data-envelope="${ids.clothes}"] [data-testid="budget-bar"]`).attributes('data-percent')).toBe('0')
    expect(linkIn(view, `[data-envelope="${ids.groceries}"]`).searchParams.get('category')).toBe(ids.groceries)
  })

  it('says so when more is shared out than there is, and what was spent beside them', async () => {
    const view = await openPage(PATH, withMode('envelope', (api) => {
      api.income = 1_000_000
      api.fromBefore = -50_000
      api.spent = { ...data.spent, [ids.gifts]: 30_000 }
    }))
    expect(textOf(view, 'budget-figure')).toMatch(/^You shared out more than you have by EGP 7,700 .*EGP 500 was taken off for the months before$/)
    expect(textOf(view, 'without-envelope')).toMatch(/You spent EGP 300 in categories without an envelope.*Gifts EGP 300/)
  })

  const add = (view: Page, own = ids.groceries) => view.click(view.wrapper.get(`[data-envelope="${own}"] [data-testid="envelope-add"]`).element)

  it('takes more money: what is sent is the whole amount', async () => {
    const api = withMode('envelope')
    const view = await openPage(PATH, api)
    await add(view)
    await view.fill({ amount: '١٠٠٠' })
    expect(textOf(view, 'envelope-after')).toBe('Then EGP 3,800 is still to share out')
    await view.submit('envelope-form')
    expect(api.calls('PUT', '/envelopes')[0]!.body).toEqual({ envelopes: [{ category_id: ids.groceries, amount: egp(700_000) }] })
    expect(textOf(view, 'budget-figure')).toContain('EGP 3,800')
    expect(view.toasts()).toContain('Money added')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
  })

  it('refuses nothing, and warns of more than there is', async () => {
    const api = withMode('envelope')
    const view = await openPage(PATH, api)
    await add(view)
    await view.submit('envelope-form')
    expect(at(view, 'dialog[open]')).toContain('Write the amount.')
    await view.fill({ amount: '5000' })
    expect(textOf(view, 'envelope-after')).toBe('This is EGP 200 more than there is to share out')
    await view.submit('envelope-form')
    expect(textOf(view, 'budget-figure')).toContain('by EGP 200')
  })

  it('counts once what was saved without an answer', async () => {
    const api = withMode('envelope')
    const view = await openPage(PATH, api)
    await add(view)
    await view.fill({ amount: '1000' })
    loseAnswers('PUT', '/envelopes')
    await view.submit('envelope-form')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(api.envelopes[ids.groceries]!.amount).toBe(700_000)
    expect(textOf(view, 'budget-figure')).toContain('EGP 3,800')
  })

  it('keeps what is typed when the way was changed by somebody else', async () => {
    const api = withMode('envelope')
    const view = await openPage(PATH, api)
    await add(view)
    await view.fill({ amount: '1000' })
    api.on('PUT', '/envelopes', () => fail(409, 'budget_mode', { mode: 'percentage' }))
    await view.submit('envelope-form')
    expect(at(view, 'dialog[open]')).toContain('plans in another way now')
    expect(view.field('amount')).toBe('1000')
  })

  it('leaves an earlier month as it was', async () => {
    const view = await openPage(`${PATH}?month=2026-11`, withMode('envelope', (api) => (api.modeBefore = 'envelope')))
    expect(textOf(view, 'budget-figure')).toContain('You received EGP 22,000 in November 2026')
    expect(view.has('envelope-add')).toBe(false)
  })

  it('cannot be filled by a viewer', async () => {
    const api = budgetViewer()
    api.plan('envelope')
    const view = await openPage(PATH, api)
    expect([view.has('envelopes'), view.has('envelope-add'), view.has('change-plan')]).toEqual([true, false, false])
  })
})

describe('needs, wants and savings', () => {
  it('shows what was received and where it goes', async () => {
    const view = await openPage(PATH, withMode('percentage'))
    expect(textOf(view, 'budget-figure')).toBe('You received EGP 22,000 here is where it goes this month')
    expect(at(view, '[data-group="needs"]')).toBe('Needs 50% of your income EGP 8,750 of EGP 11,000 EGP 2,250 left School , Weekly groceries , Home bills , Transport')
    expect(at(view, '[data-group="savings"]')).toBe('Savings 20% of your income EGP 2,000 of EGP 4,400 EGP 2,400 to go')
    expect(view.wrapper.findAll('[data-group="needs"] [data-testid="budget-link"]')).toHaveLength(4)
  })

  it('has no parts before there is income, and names what has no place', async () => {
    const view = await openPage(PATH, withMode('percentage', (api) => {
      api.income = 0
      api.spent = { ...data.spent, [ids.gifts]: 30_000 }
    }))
    expect(textOf(view, 'budget-figure')).toContain('Nothing was received in this month yet')
    expect(view.wrapper.find('[data-group="needs"] [data-testid="group-left"]').exists()).toBe(false)
    expect(textOf(view, 'without-group')).toMatch(/You spent EGP 300 in categories that are not marked.*Gifts EGP 300/)
    expect(view.get('to-categories').attributes('href')).toBe('/en/app/settings/categories')
  })

  it('calls more savings than planned no fault', async () => {
    const view = await openPage(PATH, withMode('percentage', (api) => {
      api.setAside = 500_000
      api.targets = { needs: 30, wants: 50, savings: 20 }
    }))
    expect(at(view, '[data-group="savings"]')).toContain('You did it')
    expect(at(view, '[data-group="needs"]')).toContain('EGP 2,150 over')
  })
})

describe('limits for projects', () => {
  const withLimits = () => {
    const api = new BudgetsApi()
    api.projectLimits = data.projectLimits
    return api
  }
  const openLimit = (view: Page, own: string) => view.click(view.wrapper.get(`[data-budget-id="${own}"] [data-testid="project-limit-open"]`).element)

  it('has their names, and each its own days', async () => {
    const view = await openPage(PATH, withLimits())
    expect(at(view, `[data-budget-id="${ids.websiteLimit}"]`)).toBe('Website redesign EGP 600 left Spent EGP 2,400 of EGP 3,000 Every month')
    expect(at(view, `[data-budget-id="${ids.menuLimit}"]`)).toMatch(/of EGP 10,000 .*15 Nov.*28 Feb 2027/)
    expect(Object.fromEntries(linkIn(view, `[data-budget-id="${ids.menuLimit}"]`).searchParams)).toMatchObject({ project: ids.menu, from: '2026-11-15', to: '2027-02-28' })
  })

  it('is not there without projects', async () => {
    const api = new BudgetsApi(['budgets.view', 'budgets.create', 'budgets.manage', 'transactions.view'])
    api.projectLimits = data.projectLimits
    const view = await openPage(PATH, api)
    expect(view.has('project-limits')).toBe(false)
    expect(api.calls('GET', '/projects')).toHaveLength(0)
  })

  it('is set, beside every way to plan', async () => {
    const api = withMode('none')
    const view = await openPage(PATH, api)
    await view.press('add-project-limit')
    await view.submit('project-limit-form')
    expect(at(view, 'dialog[open]')).toContain('Choose a project.')
    await view.pick(view.get('project-picker').element, 'Website', true)
    await view.fill({ amount: '3000' })
    await view.submit('project-limit-form')
    expect(api.calls('POST', '/budgets')[0]!.body).toEqual({ scope_type: 'project', scope_id: ids.website, period: 'monthly', amount: egp(300_000), rollover: false, alert_thresholds: [80, 100] })
    expect(textOf(view, 'project-limits')).toContain('Website redesign')
    expect(document.activeElement).not.toBe(document.body)
  })

  it('goes to the month in which a new one begins', async () => {
    const api = new BudgetsApi()
    const view = await openPage(PATH, api)
    await view.press('add-project-limit')
    await view.pick(view.get('project-picker').element, 'Website', true)
    await view.fill({ period: 'total', amount: '3000', from: '2027-02-10', to: '2027-02-01' })
    await view.submit('project-limit-form')
    expect(at(view, 'dialog[open]')).toContain('The last day cannot be before the first one.')
    await view.fill({ to: '2027-04-01' })
    await view.submit('project-limit-form')
    await vi.waitFor(() => expect(view.path()).toBe(`${PATH}?month=2027-02`))
  })

  it('is found again when its answer got lost', async () => {
    const api = new BudgetsApi()
    const view = await openPage(PATH, api)
    await view.press('add-project-limit')
    await view.pick(view.get('project-picker').element, 'Website', true)
    await view.fill({ amount: '3000' })
    loseAnswers('POST', '/budgets')
    await view.submit('project-limit-form')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(api.projectLimits).toHaveLength(1)
  })

  it('changes only what was changed, and goes with a question', async () => {
    const api = withLimits()
    const view = await openPage(PATH, api)
    await openLimit(view, ids.websiteLimit)
    await view.fill({ amount: '4000' })
    await view.click(view.get('alert-near').get('button').element)
    await view.submit('project-limit-form')
    expect(api.calls('PATCH', `/budgets/${ids.websiteLimit}`)[0]!.body).toEqual({ amount: egp(400_000), alert_thresholds: [100] })
    await openLimit(view, ids.websiteLimit)
    await view.press('project-limit-delete')
    expect(view.dialog().text()).toContain('The limit goes now, for this month too.')
    await view.inDialog('confirm')
    expect(api.projectLimits.map((budget) => budget.id)).toEqual([ids.menuLimit])
    expect(document.activeElement).toBe(view.get('add-project-limit').element)
  })

  it('is only there to look at in an earlier month', async () => {
    const past = await openPage(`${PATH}?month=2026-11`, withLimits())
    expect([past.has('project-limits'), past.has('add-project-limit'), past.has('project-limit-open')]).toEqual([true, false, false])
  })

  it('is only there to look at for a viewer', async () => {
    const view = await openPage(PATH, budgetViewer())
    expect([view.has('project-limits'), view.has('add-project-limit'), view.has('project-limit-open')]).toEqual([true, false, false])
  })
})

describe('the page', () => {
  it('says once that others can see other numbers, where there are others', async () => {
    const view = await openPage(PATH, new BudgetsApi().addMembers())
    expect(textOf(view, 'own-numbers')).toContain('another member can see other numbers')
  })

  it('is not for who may not see it', async () => {
    const api = new BudgetsApi(['transactions.view'])
    const view = await openPage(PATH, api)
    expect(view.has('no-access')).toBe(true)
    expect(api.calls('GET', '/budgets/status')).toHaveLength(0)
  })

  it('can be tried again', async () => {
    const api = new BudgetsApi()
    api.on('GET', '/budgets/status', () => fail(500, 'server_error'))
    const view = await openPage(PATH, api)
    expect(view.has('error-state')).toBe(true)
    api.on('GET', '/budgets/status', () => ({ status: 200, body: { data: api.status(data.month) } }))
    await view.retry()
    expect(view.has('limits')).toBe(true)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('shows nothing of one workspace in the next', async () => {
    const api = new BudgetsApi()
    const view = await openPage(PATH, api)
    api.limits = []
    await toShop()
    expect(view.wrapper.text()).not.toContain('Weekly groceries')
  })
})

describe('the widget', () => {
  const HOME = '/en/app'
  it('has what is left and the ones closest to their end', async () => {
    const api = new BudgetsApi()
    api.projectLimits = data.projectLimits
    const view = await openPage(HOME, api)
    expect(textOf(view, 'budgets-widget-left')).toBe('EGP 4,880')
    expect(textOf(view, 'budgets-widget')).toMatch(/about EGP 488 a day.*Clothes ?EGP 220 over.*School ?All used.*Eating out ?EGP 150 left.*Website redesign/)
    expect(view.get('see-budgets').attributes('href')).toBe(PATH)
  })

  it.each<[string, () => BudgetsApi]>([
    ['who may not see projects', () => new BudgetsApi(everyKey.filter((key) => !key.startsWith('projects.')))],
    ['while projects are off', () => {
      const api = new BudgetsApi()
      const own = api.capabilities[shell.ids.personal]!
      api.capabilities[shell.ids.personal] = { ...own, modules: { ...own.modules, projects: { state: 'available' } } }
      return api
    }],
  ])('leaves the limits of projects out: %s', async (_name, make) => {
    const api = make()
    api.projectLimits = data.projectLimits
    const view = await openPage(HOME, api)
    expect(textOf(view, 'budgets-widget')).toContain('Eating out')
    expect(textOf(view, 'budgets-widget')).not.toMatch(/project/i)
  })

  it('follows the way to plan', async () => {
    const view = await openPage(HOME, withMode('percentage'))
    expect(textOf(view, 'budgets-widget')).toMatch(/Left of your income.*Needs.*EGP 2,250 left.*Savings.*EGP 2,400 to go/)
  })

  it('leads to the setup without a plan', async () => {
    const view = await openPage(HOME, withMode('none'))
    expect(view.get('budgets-widget').get('a').attributes('href')).toBe('/en/app/budgets/setup')
  })
})
