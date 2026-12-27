import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useAccounts, useCapabilities, useNuxtApp, widgetComponent } from '#imports'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { ids as categoryIds } from '../../categories/tests/fixtures/categories'
import * as data from './fixtures/reports'
import { everyKey, ReportsApi, viewer } from './support/reports-api'
import { arrive, go, holdAnswers, loseAnswers, onFixtureDay, openPage, toShop } from './support/view'

// The home page: the widgets `month_summary` and `top_categories`, and arranging all of them.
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
    api.arrange(shell.ids.personal, { dashboard_layout: { order: [], hidden: ['month_summary'] } })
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

describe('arranging the home page', () => {
  const keys = (view: Page) => view.wrapper.findAll('[data-widget]').map((widget) => widget.attributes('data-widget'))
  const rows = (view: Page) => view.wrapper.findAll('[data-arrange]').map((row) => row.attributes('data-arrange'))
  const button = (view: Page, key: string, what: string) => view.part(`[data-arrange="${key}"] ${what}`).element
  const [up, down, toggle] = ['[data-move="-1"]', '[data-move="1"]', '[data-toggle]']
  const standard = ['account_balances', 'recent_transactions', 'month_summary', 'top_categories']
  async function openDialog(api: ReportsApi, path = home): Promise<Page> {
    const view = await openHome(api, path)
    await view.press('arrange-home')
    return view
  }

  it('moves, hides and saves, keeps the other preferences, and shows the page that way', async () => {
    const api = new ReportsApi()
    api.prefs[shell.ids.personal]!.nav_order = ['transactions']
    const view = await openDialog(api)
    expect(view.text('arrange-dialog')).toContain("This is only your own view. Nobody else's home page changes.")
    expect(rows(view)).toEqual(standard)
    expect(view.textOf('[data-arrange="top_categories"]')).toContain('Where it went')
    expect(view.get('arrange-save').attributes('disabled')).toBeDefined()
    await view.click(button(view, 'top_categories', up))
    expect(view.text('arrange-spoken')).toBe('Where it went: place 3 of 4')
    await view.click(button(view, 'recent_transactions', toggle))
    expect(view.textOf('[data-arrange="recent_transactions"]')).toContain('Hidden')
    await view.press('arrange-save')
    expect(api.calls('PUT', '/me/ui-prefs').map((call) => call.body)).toEqual([
      { hidden_modules: ['zakat'], nav_order: ['transactions'], quick_actions: ['fx.expense'], dashboard_layout: { order: ['account_balances', 'recent_transactions', 'top_categories', 'month_summary'], hidden: ['recent_transactions'] } },
    ])
    expect(keys(view)).toEqual(['account_balances', 'top_categories', 'month_summary'])
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(view.text('toasts')).toContain('Your home page is arranged.')
    expect(document.activeElement).toBe(view.get('arrange-home').element)
  })

  it('keeps the focus on the button that moved, or on the other one at the end', async () => {
    const view = await openDialog(new ReportsApi())
    await view.click(button(view, 'month_summary', up))
    expect(document.activeElement).toBe(button(view, 'month_summary', up))
    await view.click(button(view, 'month_summary', up))
    expect(rows(view)[0]).toBe('month_summary')
    expect((button(view, 'month_summary', up) as HTMLButtonElement).disabled).toBe(true)
    expect(document.activeElement).toBe(button(view, 'month_summary', down))
  })

  it('lists the hidden ones, and leaves what this app cannot draw where it is', async () => {
    const api = new ReportsApi()
    api.addWidget('of_tomorrow')
    api.arrange(shell.ids.personal, { dashboard_layout: { order: ['of_tomorrow', 'month_summary', 'hidden_tomorrow', 'top_categories'], hidden: ['month_summary', 'hidden_tomorrow'] } })
    const view = await openDialog(api)
    expect(rows(view)).toEqual(['month_summary', 'top_categories', 'account_balances', 'recent_transactions'])
    await view.click(button(view, 'month_summary', toggle))
    await view.click(button(view, 'month_summary', down))
    await view.press('arrange-save')
    expect(api.prefs[shell.ids.personal]!.dashboard_layout).toEqual({ order: ['of_tomorrow', 'top_categories', 'hidden_tomorrow', 'month_summary', 'account_balances', 'recent_transactions'], hidden: ['hidden_tomorrow'] })
    expect(keys(view)).toEqual(['top_categories', 'month_summary', 'account_balances', 'recent_transactions'])
  })

  it('changes nothing and says so when saving fails', async () => {
    const api = new ReportsApi()
    api.on('PUT', '/me/ui-prefs', fail(422, 'validation_failed', { fields: {} }, 'Not like this.'))
    const view = await openDialog(api)
    await view.click(button(view, 'top_categories', up))
    await view.press('arrange-save')
    expect(view.text('arrange-failure')).toBe('Nothing was changed. Not like this.')
    expect(rows(view)[2]).toBe('top_categories')
    expect(keys(view)).toEqual(standard)
    expect(document.activeElement).toBe(view.get('arrange-save').element)
  })

  it('looks whether it was saved when the answer got lost', async () => {
    const api = new ReportsApi()
    const view = await openDialog(api)
    await view.click(button(view, 'top_categories', up))
    loseAnswers('PUT', '/me/ui-prefs')
    await view.press('arrange-save')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(keys(view)).toEqual(['account_balances', 'recent_transactions', 'top_categories', 'month_summary'])
  })

  it('says that it does not know when nothing answers any more', async () => {
    const api = new ReportsApi()
    const view = await openDialog(api)
    await view.click(button(view, 'top_categories', up))
    api.on('PUT', '/me/ui-prefs', fail(502, 'server_error'))
    await view.press('arrange-save')
    expect(view.text('arrange-failure')).toContain('We do not know whether this was saved.')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(true)
  })

  it('goes back to the standard order, and keeps what was chosen to be hidden for saving', async () => {
    const api = new ReportsApi()
    api.arrange(shell.ids.personal, { ...api.prefs[shell.ids.personal], dashboard_layout: { order: [...standard].reverse(), hidden: [] } })
    const view = await openDialog(api)
    expect(rows(view)).toEqual([...standard].reverse())
    await view.click(button(view, 'month_summary', toggle))
    await view.press('arrange-standard')
    expect(api.prefs[shell.ids.personal]!).toMatchObject({ hidden_modules: ['zakat'], dashboard_layout: { order: [], hidden: [] } })
    expect(rows(view)).toEqual(standard)
    expect(view.text('arrange-spoken')).toBe('The cards are in the standard order again.')
    expect(view.textOf('[data-arrange="month_summary"]')).toContain('Hidden')
    await view.press('arrange-save')
    expect(api.prefs[shell.ids.personal]!.dashboard_layout).toEqual({ order: [], hidden: ['month_summary'] })
    expect(keys(view)).toEqual(standard.filter((key) => key !== 'month_summary'))
  })

  it('still offers it when everything is hidden', async () => {
    const api = new ReportsApi()
    api.arrange(shell.ids.personal, { dashboard_layout: { order: [], hidden: standard } })
    const view = await openPage(home, api)
    expect(view.text('all-hidden')).toContain('You hid every card of this page.')
    expect(view.has('arrange-home')).toBe(true)
    await view.click(view.part('[data-testid="all-hidden"] button').element)
    await view.click(button(view, 'recent_transactions', toggle))
    await view.press('arrange-save')
    expect(keys(view)).toEqual(['recent_transactions'])
    expect(view.has('all-hidden')).toBe(false)
  })

  it('asks before an arrangement that is not saved goes away', async () => {
    const api = new ReportsApi()
    const view = await openDialog(api)
    await view.click(button(view, 'top_categories', up))
    await view.press('arrange-cancel')
    expect(view.textOf('[data-testid="unsaved"]')).toContain('The new arrangement is not saved yet.')
    await view.click(view.part('[data-testid="unsaved"] [data-testid="cancel"]').element)
    expect(rows(view)[2]).toBe('top_categories')
    await view.press('arrange-cancel')
    await view.click(view.part('[data-testid="unsaved"] [data-testid="confirm"]').element)
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(api.calls('PUT', '/me/ui-prefs')).toEqual([])
    // It starts with what is saved.
    await view.press('arrange-home')
    expect(rows(view)).toEqual(standard)
  })

  it('can be tried again when the preferences do not load', async () => {
    const api = new ReportsApi()
    const works = new ReportsApi()
    api.on('GET', '/me/ui-prefs', fail(503, 'server_error'))
    const view = await openDialog(api)
    expect(view.part('[data-testid="arrange-dialog"]').find('[data-testid="error-state"]').exists()).toBe(true)
    expect(view.has('arrange-save')).toBe(false)
    api.on('GET', '/me/ui-prefs', (request) => works.handle('GET', '/api/v1/me/ui-prefs', request.headers, null))
    await view.click(view.part('[data-testid="arrange-dialog"] [data-testid="error-state"] button').element)
    expect(rows(view)).toEqual(standard)
  })

  it('writes to the workspace it was opened in, and says nothing in the next', async () => {
    const api = new ReportsApi()
    const view = await openDialog(api)
    await view.click(button(view, 'top_categories', up))
    const held = holdAnswers('GET', '/me/ui-prefs')
    await view.press('arrange-save')
    void toShop()
    await arrive(home)
    held.stop()
    await held.release()
    expect(api.calls('PUT', '/me/ui-prefs').map((call) => call.headers['x-workspace-id'])).toEqual([shell.ids.personal])
    expect(api.prefs[shell.ids.shop]!.dashboard_layout).toEqual({ order: [], hidden: [] })
    expect(view.text('toasts')).not.toContain('Your home page is arranged.')
    expect(useNuxtApp().runWithContext(() => useCapabilities()).capabilities.value?.workspace.id).toBe(shell.ids.shop)
  })

  it('is there for a viewer, in Arabic too', async () => {
    const view = await openDialog(viewer(), '/app')
    expect(view.text('arrange-dialog')).toContain('رتّب صفحتك الرئيسية')
    expect(view.textOf('[data-arrange="top_categories"]')).toContain('أين ذهب المال')
    expect(button(view, 'top_categories', up).getAttribute('aria-label')).toBe('حرّك لأعلى: أين ذهب المال')
  })

  it('has a name for every widget the app can draw', () => {
    const { $i18n } = useNuxtApp()
    for (const { key } of new ReportsApi(everyKey).capabilities[shell.ids.personal]!.widgets) {
      expect(widgetComponent(key)).toBeDefined()
      expect($i18n.te(`dashboard.widgets.${key}`)).toBe(true)
    }
  })
})
