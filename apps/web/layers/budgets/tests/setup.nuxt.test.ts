import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { arrive, leave, loseAnswers, onFixtureDay, openPage, type Page } from '../../transactions/tests/support/view'
import * as data from './fixtures/budgets'
import { BudgetsApi, budgetViewer } from './support/budgets-api'
import { wordsOf } from './support/words'

// How a workspace plans: the way, and what is in it. Two calls, and nothing typed is lost between them.
isolateTests()
beforeEach(onFixtureDay)
afterEach(() => vi.restoreAllMocks())

const { ids, egp } = data
const PATH = '/en/app/budgets/setup'
const LIMITS = '/budgets/category-limits'
const MODE = '/workspace/budget-mode'
const row = (view: Page, id: string) => view.wrapper.get(`[data-plan-row="${id}"]`)
const type = async (view: Page, id: string, amount: string) => {
  await row(view, id).get('input').setValue(amount)
  await settle()
}
/** Without the commas, which the field leaves out while somebody is in it. */
const amountIn = (view: Page, id: string) => (row(view, id).get('input').element as HTMLInputElement).value.replaceAll(',', '')
const choose = async (view: Page, way: string) => {
  await view.get(`way-${way}`).setValue(true)
  await settle()
}
const flip = (view: Page, testId: string) => view.click(view.get(testId).get('button').element)
const save = (view: Page) => view.submit('setup')
const textOf = (view: Page, testId: string) => wordsOf(view.get(testId))
const sentLimits = (api: BudgetsApi) => (api.calls('PUT', LIMITS).at(-1)!.body!.limits as { category_id: string; amount: { amount: number } }[]).map((limit) => [limit.category_id, limit.amount.amount])
const fresh = (): BudgetsApi => {
  const api = new BudgetsApi().plan('none')
  api.limits = []
  api.envelopes = {}
  return api
}

describe('the first plan', () => {
  it('starts with what was spent last month, and saves only what was filled in', async () => {
    const api = fresh()
    const view = await openPage(PATH, api)
    expect(Object.fromEntries(api.calls('GET', '/reports/by-category')[0]!.query)).toEqual({ from: '2026-11-01', to: '2026-11-30', type: 'expense' })
    expect(wordsOf(row(view, ids.groceries))).toContain('Last month you spent EGP 5,650')
    await save(view)
    expect(textOf(view, 'form-error')).toBe('Type an amount for at least one category.')
    await type(view, ids.groceries, '6000')
    await type(view, ids.school, '٣٥٠٠')
    await save(view)
    await arrive('/en/app/budgets')
    expect(api.calls('PUT', MODE)[0]!.body).toEqual({ mode: 'category_limit' })
    expect(api.calls('PUT', LIMITS)[0]!.body).toEqual({
      limits: [
        { category_id: ids.groceries, amount: egp(600_000), rollover: false, alert_thresholds: [80, 100] },
        { category_id: ids.school, amount: egp(350_000), rollover: false, alert_thresholds: [80, 100] },
      ],
    })
    expect(api.calls('GET', '/me/capabilities').length).toBeGreaterThan(1)
    expect(view.has('limits')).toBe(true)
  })

  it('does without the report', async () => {
    const api = fresh()
    api.on('GET', '/reports/by-category', () => fail(500, 'server_error'))
    const view = await openPage(PATH, api)
    expect(view.wrapper.findAll('[data-plan-row]').length).toBeGreaterThan(0)
    expect(view.has('last-month')).toBe(false)
  })

  it('takes a category that is not there yet, and gives it the focus', async () => {
    const view = await openPage(PATH, fresh())
    await view.press('add-category')
    await view.pick(view.wrapper.get('[data-adding] input').element, 'Gifts')
    expect(document.activeElement).toBe(row(view, ids.gifts).get('input').element)
    expect(wordsOf(row(view, ids.gifts))).toContain('Nothing spent last month')
  })

  it('reads in Arabic', async () => {
    const view = await openPage('/app/budgets/setup', fresh())
    expect(textOf(view, 'page-title')).toBe('كيف تريد أن تخطط؟')
    expect(wordsOf(row(view, ids.groceries))).toContain('صرفت الشهر الماضي 5,650 ج.م')
    await save(view)
    expect(textOf(view, 'form-error')).toBe('اكتب مبلغًا لتصنيف واحد على الأقل.')
  })
})

describe('limits that are there', () => {
  it('sends all of them, with what was changed', async () => {
    const api = new BudgetsApi()
    const view = await openPage(PATH, api)
    expect(amountIn(view, ids.groceries)).toBe('6000')
    await type(view, ids.groceries, '6500')
    await flip(view, 'alert-near')
    await flip(view, 'carry-over')
    await save(view)
    await arrive('/en/app/budgets')
    expect(api.calls('PUT', MODE)).toHaveLength(0)
    expect(sentLimits(api)).toEqual([[ids.groceries, 650_000], ...data.limits.slice(1).map((limit) => [limit.scope_id, limit.amount.amount])])
    expect(api.limits.every((limit) => limit.rollover && limit.alert_thresholds.join() === '100')).toBe(true)
  })

  it('says that one that is taken out ends, and brings it back', async () => {
    const api = new BudgetsApi()
    const view = await openPage(PATH, api)
    await view.click(row(view, ids.clothes).get('[data-testid="take-out"]').element)
    await view.click(row(view, ids.school).get('[data-testid="take-out"]').element)
    expect(textOf(view, 'plan-out')).toMatch(/end from this month on.*Clothes.*School/)
    await view.click(view.wrapper.get(`[data-plan-out="${ids.school}"] button`).element)
    expect(amountIn(view, ids.school)).toBe('3500')
    await save(view)
    await arrive('/en/app/budgets')
    expect(sentLimits(api).map(([id]) => id)).toEqual([ids.groceries, ids.eating, ids.transport, ids.bills, ids.school])
  })

  it('wants an amount for each, and none of nothing', async () => {
    const api = new BudgetsApi()
    const view = await openPage(PATH, api)
    await type(view, ids.groceries, '')
    await type(view, ids.eating, '0')
    await type(view, ids.transport, 'abc')
    await save(view)
    expect(wordsOf(row(view, ids.groceries))).toContain('take this category out')
    expect(wordsOf(row(view, ids.eating))).toContain('more than zero')
    expect(document.activeElement).toBe(row(view, ids.groceries).get('input').element)
    expect(api.calls('PUT', LIMITS)).toHaveLength(0)
  })

  it('leaves the alerts alone where they are not all the same', async () => {
    const api = new BudgetsApi()
    api.limits = data.limits.map((limit, index) => (index ? limit : { ...limit, alert_thresholds: [50], rollover: true }))
    const view = await openPage(PATH, api)
    expect(view.has('alerts-mixed')).toBe(true)
    await type(view, ids.eating, '2100')
    await save(view)
    await arrive('/en/app/budgets')
    expect(api.limits[0]).toMatchObject({ alert_thresholds: [50], rollover: true })
    expect(api.limits[1]).toMatchObject({ alert_thresholds: [80, 100], rollover: false })
  })

  it('shows a refusal at the category it is about', async () => {
    const api = new BudgetsApi()
    const view = await openPage(PATH, api)
    api.on('PUT', LIMITS, () => fail(422, 'validation_failed', { fields: { 'limits.1.category_id': ['Choose another category.'] } }))
    await type(view, ids.groceries, '1')
    await save(view)
    expect(wordsOf(row(view, ids.eating))).toContain('Choose another category.')
    expect(document.activeElement).toBe(row(view, ids.eating).get('input').element)
  })

  it('takes a lost answer for saved when it was', async () => {
    const api = new BudgetsApi()
    const view = await openPage(PATH, api)
    await type(view, ids.groceries, '7000')
    loseAnswers('PUT', LIMITS)
    await save(view)
    await arrive('/en/app/budgets')
    expect(api.limits[0]!.amount).toEqual(egp(700_000))
  })

  it('does not go away without a word', async () => {
    const view = await openPage(PATH, new BudgetsApi())
    await type(view, ids.groceries, '7000')
    await leave('/en/app/budgets')
    expect(view.path()).toBe(PATH)
    expect(view.wrapper.find('dialog[open]').exists()).toBe(true)
  })
})

describe('another way', () => {
  it('asks first and says when it starts', async () => {
    const api = new BudgetsApi()
    const view = await openPage(PATH, api)
    await choose(view, 'percentage')
    await save(view)
    expect(wordsOf(view.dialog())).toMatch(/Change how you plan\?.*starts this month for everybody.*Needs, wants, savings/)
    expect(api.calls('PUT', MODE)).toHaveLength(0)
    await view.inDialog('confirm')
    await arrive('/en/app/budgets')
    expect(api.calls('PUT', MODE)[0]!.body).toEqual({ mode: 'percentage', targets: { needs: 50, wants: 30, savings: 20 } })
    expect(view.has('percentages')).toBe(true)
  })

  it('keeps what is typed when the second call fails, and goes on from there', async () => {
    const api = new BudgetsApi().plan('percentage')
    api.limits = []
    const view = await openPage(PATH, api)
    await choose(view, 'category_limit')
    await type(view, ids.groceries, '6000')
    let answers = 0
    const saved = api.handle.bind(api)
    vi.spyOn(api, 'handle').mockImplementation((method, url, ...rest) => (method === 'PUT' && url.includes(LIMITS) && !answers++ ? { status: 503, body: { error: { code: 'maintenance', message: 'x', details: {} } } } : saved(method, url, ...rest)))
    await save(view)
    await view.inDialog('confirm')
    expect(textOf(view, 'setup-half')).toContain('the amounts are not saved yet')
    expect(amountIn(view, ids.groceries)).toBe('6000')
    await save(view)
    await arrive('/en/app/budgets')
    expect(api.calls('PUT', MODE)).toHaveLength(1)
    expect(api.limits.map((limit) => limit.amount.amount)).toEqual([600_000])
  })

  it('keeps limits of before that are back with the way, and says which', async () => {
    const api = new BudgetsApi().plan('percentage')
    api.limits = data.limits.slice(0, 2)
    const view = await openPage(PATH, api)
    await choose(view, 'category_limit')
    await type(view, ids.groceries, '5000')
    await save(view)
    await view.inDialog('confirm')
    await arrive('/en/app/budgets')
    expect(sentLimits(api)).toEqual([[ids.groceries, 500_000], [ids.eating, 200_000]])
    expect(view.toasts()).toMatch(/back with it: .*Eating out/)
  })

  it('learns that somebody else changed it', async () => {
    const api = new BudgetsApi()
    const view = await openPage(PATH, api)
    await type(view, ids.groceries, '6500')
    api.plan('envelope')
    await save(view)
    expect(textOf(view, 'form-error')).toContain('plans in another way now')
    expect(amountIn(view, ids.groceries)).toBe('6500')
    await save(view)
    expect(wordsOf(view.dialog())).toContain('Change how you plan?')
  })
})

describe('envelopes', () => {
  it('counts what is still to share out while somebody types', async () => {
    const api = fresh()
    api.income = 1_000_000
    const view = await openPage(PATH, api)
    await choose(view, 'envelope')
    expect(textOf(view, 'to-share')).toBe('EGP 10,000 You received EGP 10,000 this month')
    await type(view, ids.groceries, '6000')
    await type(view, ids.school, '4500')
    expect(textOf(view, 'to-share')).toMatch(/^EGP 500/)
    expect(view.wrapper.text()).toContain('You shared out more than you have by')
    await save(view)
    await arrive('/en/app/budgets')
    expect(api.calls('PUT', '/envelopes')[0]!.body).toEqual({ envelopes: [{ category_id: ids.groceries, amount: egp(600_000), rollover: true }, { category_id: ids.school, amount: egp(450_000), rollover: true }] })
  })

  it('sends only what changed', async () => {
    const api = new BudgetsApi().plan('envelope')
    api.fromBefore = 20_000
    const view = await openPage(PATH, api)
    expect(textOf(view, 'to-share')).toMatch(/EGP 5,000 .*EGP 200 came along/)
    await type(view, ids.groceries, '0')
    await view.click(row(view, ids.clothes).get('[data-testid="take-out"]').element)
    expect(textOf(view, 'to-share')).toMatch(/^EGP 12,500/)
    await save(view)
    await arrive('/en/app/budgets')
    expect(api.calls('PUT', '/envelopes')[0]!.body).toEqual({ envelopes: [{ category_id: ids.groceries, amount: egp(0), rollover: true }, { category_id: ids.clothes, amount: null }] })
  })

  it('is all there is for who may fill envelopes, but not choose the way', async () => {
    const api = budgetViewer('budgets.update').plan('envelope')
    const view = await openPage(PATH, api)
    expect([view.has('way-envelope'), view.wrapper.findAll('[data-plan-row]').length]).toEqual([false, 6])
  })
})

describe('percentages', () => {
  it('has to come to 100', async () => {
    const api = fresh()
    const view = await openPage(PATH, api)
    await choose(view, 'percentage')
    expect(textOf(view, 'percent-sum')).toBe('That adds up to 100%')
    expect(wordsOf(view.get('target-needs'))).toContain('EGP 11,000 of what you received this month')
    await view.fill({ needs: '60' })
    expect(textOf(view, 'percent-sum')).toBe('That is 110%. 10% too much.')
    await view.fill({ needs: '33.3' })
    await save(view)
    expect(textOf(view, 'percent-sum')).toBe('Type a whole number from 0 to 100.')
    expect(api.calls('PUT', MODE)).toHaveLength(0)
    await view.fill({ needs: '٤٠', wants: '30', savings: '30' })
    await save(view)
    await arrive('/en/app/budgets')
    expect(api.targets).toEqual({ needs: 40, wants: 30, savings: 30 })
  })

  it('sees that the way was saved though no answer came', async () => {
    const api = fresh()
    const view = await openPage(PATH, api)
    await choose(view, 'percentage')
    loseAnswers('PUT', MODE)
    await save(view)
    await arrive('/en/app/budgets')
    expect(api.mode).toBe('percentage')
  })
})

describe('who may', () => {
  it('is not for a viewer', async () => {
    const view = await openPage(PATH, budgetViewer())
    expect([view.has('no-access'), view.has('setup')]).toEqual([true, false])
  })

  it('can be tried again', async () => {
    const api = new BudgetsApi()
    api.on('GET', '/budgets/status', () => fail(500, 'server_error'))
    const view = await openPage(PATH, api)
    api.on('GET', '/budgets/status', () => ({ status: 200, body: { data: api.status(data.month) } }))
    await view.retry()
    expect(view.has('setup')).toBe(true)
  })
})
