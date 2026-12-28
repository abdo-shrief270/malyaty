import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useAccounts, useNuxtApp } from '#imports'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { ids as categoryIds } from '../../categories/tests/fixtures/categories'
import * as data from './fixtures/reports'
import { ReportsApi, viewer } from './support/reports-api'
import { go, holdAnswers, onFixtureDay, openPage, toShop } from './support/view'

// The widgets `month_summary` and `top_categories` on the home page. Arranging it is the shell's (tests/arrange-home.nuxt.test.ts).
isolateTests()
beforeEach(onFixtureDay)

const home = '/en/app'
const { egp } = data
type Page = Awaited<ReturnType<typeof openPage>>

/** The code of the widgets is loaded when they are first shown. */
async function openHome(api: ReportsApi, path = home): Promise<Page> {
  const view = await openPage(path, api)
  await vi.waitFor(() => expect(view.wrapper.findAll('[data-widget]').every((widget) => widget.element.children.length > 0)).toBe(true))
  await settle()
  return view
}
const asked = (api: ReportsApi) => api.calls('GET', '/dashboard').map((call) => call.query.get('keys'))

describe('the widgets', () => {
  it('show this month beside the one before, and where it went, from one request', async () => {
    const api = new ReportsApi()
    const view = await openHome(api)
    expect(asked(api)).toEqual(['month_summary,top_categories'])
    expect(view.textsOf('[data-testid="month-summary"] [data-line]')).toEqual(['In EGP +18,450', 'Out EGP 12,430', 'Difference EGP 6,020'])
    expect(view.text('month-comparison')).toBe('You spent EGP 800 less than by this day last month.')
    expect(view.linkOf('[data-line="expense"]')).toEqual({ path: '/en/app/transactions', query: { type: 'expense', status: 'posted', from: '2026-12-01', to: '2026-12-22' } })
    expect(view.text('top-total')).toBe('EGP 12,430 spent so far')
    const entries = view.textsOf('[data-testid="top-categories"] [data-entry]')
    expect(entries).toHaveLength(6)
    expect(entries[0]).toBe('Home EGP 7,000 56.3%')
    expect(entries[2]).toContain('No category')
    expect(entries[5]).toBe('All others (3) EGP 103 0.8%')
    expect(view.linkOf(`[data-testid="top-categories"] [data-entry="${categoryIds.home}"]`).query.category).toBe(categoryIds.home)
    expect(view.part('[data-widget="month_summary"]').classes()).toContain('lg:col-span-4')
  })

  it('ask only for the ones that are there', async () => {
    const api = new ReportsApi()
    api.layouts.arrange(shell.ids.personal, { dashboard_layout: { order: [], hidden: ['month_summary'] } })
    const view = await openHome(api)
    expect(asked(api)).toEqual(['top_categories'])
    expect(view.has('month-summary')).toBe(false)
    expect(view.has('top-categories')).toBe(true)
  })

  it('go on when one has no data, which can be tried again alone', async () => {
    const api = new ReportsApi()
    api.widgets = { ...api.widgets, month_summary: null }
    const view = await openHome(api)
    expect(view.textOf('[data-testid="month-summary"] [data-testid="error-state"]')).toContain('We could not load this.')
    expect(view.text('top-total')).toContain('12,430')
    api.widgets.month_summary = data.monthSummary
    await view.click(view.part('[data-testid="month-summary"] [data-testid="error-state"] button').element)
    expect(asked(api).at(-1)).toBe('month_summary')
    expect(document.activeElement).toBe(view.get('month-summary').element)
    expect(view.text('month-comparison')).toContain('EGP 800 less')
  })

  it('both say so when nothing answers', async () => {
    const api = new ReportsApi()
    api.on('GET', '/dashboard', fail(503, 'server_error'))
    const view = await openHome(api)
    expect(view.part('[data-testid="month-summary"]').find('[data-testid="error-state"]').exists()).toBe(true)
    expect(view.part('[data-testid="top-categories"]').find('[data-testid="error-state"]').exists()).toBe(true)
  })

  it('lead to the first entry in an empty month', async () => {
    const api = new ReportsApi()
    api.widgets = { month_summary: data.emptyMonth, top_categories: data.noCategories }
    const view = await openHome(api)
    expect(view.textOf('[data-testid="month-summary"] [data-testid="empty-state"]')).toBe('Nothing recorded this month yet. Add a transaction')
    expect(view.part('[data-testid="month-summary"] [data-testid="empty-state"] a').attributes('href')).toBe('/en/app/transactions/new')
    expect(view.textOf('[data-testid="top-categories"] [data-testid="empty-state"]')).toContain('Nothing spent this month yet.')
  })

  it('offer no entry to a viewer', async () => {
    const api = viewer()
    api.widgets = { month_summary: data.emptyMonth, top_categories: data.noCategories }
    const view = await openHome(api)
    expect(view.part('[data-testid="month-summary"] [data-testid="empty-state"]').find('a').exists()).toBe(false)
  })

  it('compare with nothing where there was nothing', async () => {
    const api = new ReportsApi()
    api.widgets.month_summary = { ...data.monthSummary, previous: { ...data.monthSummary.previous, expense: egp(0) } }
    expect((await openHome(api)).text('month-comparison')).toBe('Nothing was spent by this day last month.')
  })

  it('follow a balance that changed, once, with what is on screen left there meanwhile', async () => {
    const api = new ReportsApi()
    const view = await openHome(api)
    const accounts = useNuxtApp().runWithContext(() => useAccounts())
    await accounts.balancesChanged()
    await settle()
    // Nothing moved.
    expect(asked(api)).toHaveLength(1)
    api.accounts = api.accounts.map((account, index) => (index ? account : { ...account, current_balance: { ...account.current_balance, amount: account.current_balance.amount - 100_000 } }))
    api.widgets.month_summary = { ...data.monthSummary, expense: egp(1_343_000), net: egp(502_000) }
    const held = holdAnswers('GET', '/dashboard')
    await accounts.balancesChanged()
    await settle()
    expect(asked(api)).toEqual(['month_summary,top_categories', 'month_summary,top_categories'])
    expect(view.text('month-comparison')).toContain('800 less')
    await held.release()
    expect(view.text('month-comparison')).toContain('200 more')
  })

  it('do not keep numbers from before a change when the new ones do not come', async () => {
    const api = new ReportsApi()
    const view = await openHome(api)
    api.accounts = api.accounts.map((account) => ({ ...account, current_balance: { ...account.current_balance, amount: 1 } }))
    api.on('GET', '/dashboard', fail(503, 'server_error'))
    await useNuxtApp().runWithContext(() => useAccounts()).balancesChanged()
    await settle()
    expect(view.wrapper.findAll('[data-widget="month_summary"] [data-testid="error-state"]')).toHaveLength(1)
    expect(view.has('month-comparison')).toBe(false)
  })

  it('are loaded again when somebody comes back, and belong to one workspace', async () => {
    const api = new ReportsApi()
    const view = await openHome(api)
    await go('/en/app/reports')
    api.widgets.month_summary = { ...data.monthSummary, expense: egp(1) }
    await go(home)
    await settle()
    expect(view.textOf('[data-line="expense"]')).toContain('0.01')
    const held = holdAnswers('GET', '/dashboard')
    api.widgets.month_summary = data.emptyMonth
    await go('/en/app/reports')
    await go(home)
    expect(held.waiting()).toBe(1)
    await toShop()
    held.stop()
    expect(held.waiting()).toBe(2)
    // The answer for the workspace before comes when the next one is open.
    await held.release()
    expect(view.part('[data-testid="month-summary"]').find('[data-testid="loading"]').exists()).toBe(true)
    await held.release()
    expect(view.text('month-summary')).toContain('Nothing recorded')
  })
})
