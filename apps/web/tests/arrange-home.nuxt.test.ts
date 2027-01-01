import { beforeEach, describe, expect, it } from 'vitest'
import { defineComponent, h } from 'vue'
import { useCapabilities, useWorkspaces } from '#imports'
import { registerQuickActions, registerWidgets } from '~/utils/registries'
import * as data from './fixtures/data'
import { holdAnswers, loseAnswers } from './support/answers'
import { FakeApi, fail } from './support/fake-api'
import { HomeLayouts } from './support/home-layouts'
import { addMessages, isolateTests, open, settle } from './support/nuxt'

// Arranging the home page, with widgets of a made-up layer.
isolateTests()

const home = '/en/app'
const standard = ['fx_accounts', 'fx_latest', 'fx_month', 'fx_top']
beforeEach(() => {
  registerWidgets(Object.fromEntries(standard.map((key) => [key, defineComponent({ setup: () => () => h('p', key) })])))
  addMessages({
    ar: { dashboard: { widgets: { fx_accounts: 'الحسابات', fx_latest: 'الأحدث', fx_month: 'الشهر', fx_top: 'إلى أين' } } },
    en: { dashboard: { widgets: { fx_accounts: 'Accounts', fx_latest: 'Latest', fx_month: 'Month', fx_top: 'Where to' } } },
  })
})

/** Both workspaces have these widgets, and keep how somebody arranges them. */
class HomeApi extends FakeApi {
  readonly layouts: HomeLayouts
  constructor(widgets = standard, permissions = data.emptyCapabilities.permissions) {
    super()
    for (const [id, capabilities] of Object.entries(this.capabilities)) this.capabilities[id] = { ...capabilities, permissions, widgets: widgets.map((key) => ({ key, size: 'md' })) }
    this.layouts = new HomeLayouts(this)
  }
}

async function openHome(api: HomeApi, path = home) {
  const view = await open(path, api)
  const click = async (element: Element) => {
    // As with the keyboard: the button has the focus when it is used.
    ;(element as HTMLElement).focus()
    ;(element as HTMLElement).click()
    await settle()
  }
  const part = (selector: string) => view.wrapper.get(selector)
  const textOf = (selector: string) => part(selector).text().replace(/[\u2066-\u2069]/g, '')
  return {
    ...view,
    click,
    part,
    textOf,
    press: (testId: string) => click(view.get(testId).element),
    has: (testId: string) => view.find(testId).exists(),
    text: (testId: string) => textOf(`[data-testid="${testId}"]`),
  }
}
type Page = Awaited<ReturnType<typeof openHome>>

describe('arranging the home page', () => {
  const keys = (view: Page) => view.wrapper.findAll('[data-widget]').map((widget) => widget.attributes('data-widget'))
  const rows = (view: Page) => view.wrapper.findAll('[data-arrange]').map((row) => row.attributes('data-arrange'))
  const button = (view: Page, key: string, what: string) => view.part(`[data-arrange="${key}"] ${what}`).element
  const [up, down, toggle] = ['[data-move="-1"]', '[data-move="1"]', '[data-toggle]']
  async function openDialog(api: HomeApi, path = home): Promise<Page> {
    const view = await openHome(api, path)
    await view.press('arrange-home')
    return view
  }

  it('moves, hides and saves, keeps the other preferences, and shows the page that way', async () => {
    const api = new HomeApi()
    api.layouts.prefs[data.ids.personal]!.nav_order = ['transactions']
    const view = await openDialog(api)
    expect(view.text('arrange-dialog')).toContain("This is only your own view. Nobody else's home page changes.")
    expect(rows(view)).toEqual(standard)
    expect(view.textOf('[data-arrange="fx_top"]')).toContain('Where to')
    expect(view.get('arrange-save').attributes('disabled')).toBeDefined()
    await view.click(button(view, 'fx_top', up))
    expect(view.text('arrange-spoken')).toBe('Where to: place 3 of 4')
    await view.click(button(view, 'fx_latest', toggle))
    expect(view.textOf('[data-arrange="fx_latest"]')).toContain('Hidden')
    await view.press('arrange-save')
    expect(api.calls('PUT', '/me/ui-prefs').map((call) => call.body)).toEqual([
      { hidden_modules: ['zakat'], nav_order: ['transactions'], quick_actions: ['fx.expense'], dashboard_layout: { order: ['fx_accounts', 'fx_latest', 'fx_top', 'fx_month'], hidden: ['fx_latest'] } },
    ])
    expect(keys(view)).toEqual(['fx_accounts', 'fx_top', 'fx_month'])
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(view.text('toasts')).toContain('Your home page is arranged.')
    expect(document.activeElement).toBe(view.get('arrange-home').element)
  })

  it('puts a quick action on the page and takes one off, and keeps what this app does not know', async () => {
    registerQuickActions(Object.fromEntries(['one', 'two', 'three'].map((name) => [`fx.${name}`, { label: `fx.${name}`, icon: 'plus', to: '/app' }])))
    addMessages({ ar: { fx: { one: 'أول', two: 'ثان', three: 'ثالث' } }, en: { fx: { one: 'One', two: 'Two', three: 'Three' } } })
    const api = new FakeApi()
    for (const id of Object.keys(api.capabilities)) api.capabilities[id] = { ...api.capabilities[id]!, widgets: [], quick_actions: ['fx.one', 'of.tomorrow'], quick_actions_more: ['fx.two', 'fx.three'] }
    const layouts = new HomeLayouts(api)
    layouts.prefs[data.ids.personal]!.quick_actions = []
    const view = await openHome(api)
    const tiles = () => view.wrapper.findAll('[data-quick-action]').map((tile) => tile.attributes('data-quick-action'))
    const flip = (key: string) => view.part(`[data-arrange-action="${key}"] [data-toggle]`).element as HTMLButtonElement
    expect(tiles()).toEqual(['fx.one'])
    await view.press('arrange-home')
    expect(flip('fx.one').disabled).toBe(true)
    await view.click(flip('fx.two'))
    expect(view.text('arrange-spoken')).toBe('Two: shown')
    await view.click(flip('fx.one'))
    expect(flip('fx.two').disabled).toBe(true)
    await view.press('arrange-save')
    expect(layouts.prefs[data.ids.personal]!.quick_actions).toEqual(['of.tomorrow', 'fx.two'])
    expect(tiles()).toEqual(['fx.two'])

    await view.press('arrange-home')
    await view.press('arrange-standard')
    expect(layouts.prefs[data.ids.personal]!.quick_actions).toEqual([])
    expect(tiles()).toEqual(['fx.one'])
    expect(flip('fx.one').disabled).toBe(true)
  })

  it('keeps the focus on the button that moved, or on the other one at the end', async () => {
    const view = await openDialog(new HomeApi())
    await view.click(button(view, 'fx_month', up))
    expect(document.activeElement).toBe(button(view, 'fx_month', up))
    await view.click(button(view, 'fx_month', up))
    expect(rows(view)[0]).toBe('fx_month')
    expect((button(view, 'fx_month', up) as HTMLButtonElement).disabled).toBe(true)
    expect(document.activeElement).toBe(button(view, 'fx_month', down))
  })

  it('lists the hidden ones, and leaves what this app cannot draw where it is', async () => {
    const api = new HomeApi([...standard, 'of_tomorrow'])
    api.layouts.arrange(data.ids.personal, { dashboard_layout: { order: ['of_tomorrow', 'fx_month', 'hidden_tomorrow', 'fx_top'], hidden: ['fx_month', 'hidden_tomorrow'] } })
    const view = await openDialog(api)
    expect(rows(view)).toEqual(['fx_month', 'fx_top', 'fx_accounts', 'fx_latest'])
    await view.click(button(view, 'fx_month', toggle))
    await view.click(button(view, 'fx_month', down))
    await view.press('arrange-save')
    expect(api.layouts.prefs[data.ids.personal]!.dashboard_layout).toEqual({ order: ['of_tomorrow', 'fx_top', 'hidden_tomorrow', 'fx_month', 'fx_accounts', 'fx_latest'], hidden: ['hidden_tomorrow'] })
    expect(keys(view)).toEqual(['fx_top', 'fx_month', 'fx_accounts', 'fx_latest'])
  })

  it('changes nothing and says so when saving fails', async () => {
    const api = new HomeApi()
    api.on('PUT', '/me/ui-prefs', fail(422, 'validation_failed', { fields: {} }, 'Not like this.'))
    const view = await openDialog(api)
    await view.click(button(view, 'fx_top', up))
    await view.press('arrange-save')
    expect(view.text('arrange-failure')).toBe('Nothing was changed. Not like this.')
    expect(rows(view)[2]).toBe('fx_top')
    expect(keys(view)).toEqual(standard)
    expect(document.activeElement).toBe(view.get('arrange-save').element)
  })

  it('looks whether it was saved when the answer got lost', async () => {
    const api = new HomeApi()
    const view = await openDialog(api)
    await view.click(button(view, 'fx_top', up))
    loseAnswers('PUT', '/me/ui-prefs')
    await view.press('arrange-save')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(keys(view)).toEqual(['fx_accounts', 'fx_latest', 'fx_top', 'fx_month'])
  })

  it('says that it does not know when nothing answers any more', async () => {
    const api = new HomeApi()
    const view = await openDialog(api)
    await view.click(button(view, 'fx_top', up))
    api.on('PUT', '/me/ui-prefs', fail(502, 'server_error'))
    await view.press('arrange-save')
    expect(view.text('arrange-failure')).toContain('We do not know whether this was saved.')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(true)
  })

  it('goes back to the standard order, and keeps what was chosen to be hidden for saving', async () => {
    const api = new HomeApi()
    api.layouts.arrange(data.ids.personal, { ...api.layouts.prefs[data.ids.personal], dashboard_layout: { order: [...standard].reverse(), hidden: [] } })
    const view = await openDialog(api)
    expect(rows(view)).toEqual([...standard].reverse())
    await view.click(button(view, 'fx_month', toggle))
    await view.press('arrange-standard')
    expect(api.layouts.prefs[data.ids.personal]!).toMatchObject({ hidden_modules: ['zakat'], dashboard_layout: { order: [], hidden: [] } })
    expect(rows(view)).toEqual(standard)
    expect(view.text('arrange-spoken')).toBe('Your home page is in the standard order again.')
    expect(view.textOf('[data-arrange="fx_month"]')).toContain('Hidden')
    await view.press('arrange-save')
    expect(api.layouts.prefs[data.ids.personal]!.dashboard_layout).toEqual({ order: [], hidden: ['fx_month'] })
    expect(keys(view)).toEqual(standard.filter((key) => key !== 'fx_month'))
  })

  it('still offers it when everything is hidden', async () => {
    const api = new HomeApi()
    api.layouts.arrange(data.ids.personal, { dashboard_layout: { order: [], hidden: standard } })
    const view = await openHome(api)
    expect(view.text('all-hidden')).toContain('You hid every card of this page.')
    expect(view.has('arrange-home')).toBe(true)
    await view.click(view.part('[data-testid="all-hidden"] button').element)
    await view.click(button(view, 'fx_latest', toggle))
    await view.press('arrange-save')
    expect(keys(view)).toEqual(['fx_latest'])
    expect(view.has('all-hidden')).toBe(false)
  })

  it('asks before an arrangement that is not saved goes away', async () => {
    const api = new HomeApi()
    const view = await openDialog(api)
    await view.click(button(view, 'fx_top', up))
    await view.press('arrange-cancel')
    expect(view.textOf('[data-testid="unsaved"]')).toContain('The new arrangement is not saved yet.')
    await view.click(view.part('[data-testid="unsaved"] [data-testid="cancel"]').element)
    expect(rows(view)[2]).toBe('fx_top')
    await view.press('arrange-cancel')
    await view.click(view.part('[data-testid="unsaved"] [data-testid="confirm"]').element)
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(api.calls('PUT', '/me/ui-prefs')).toEqual([])
    // It starts with what is saved.
    await view.press('arrange-home')
    expect(rows(view)).toEqual(standard)
  })

  it('can be tried again when the preferences do not load', async () => {
    const api = new HomeApi()
    const works = new HomeApi()
    api.on('GET', '/me/ui-prefs', fail(503, 'server_error'))
    const view = await openDialog(api)
    expect(view.part('[data-testid="arrange-dialog"]').find('[data-testid="error-state"]').exists()).toBe(true)
    expect(view.has('arrange-save')).toBe(false)
    api.on('GET', '/me/ui-prefs', (request) => works.handle('GET', '/api/v1/me/ui-prefs', request.headers, null))
    await view.click(view.part('[data-testid="arrange-dialog"] [data-testid="error-state"] button').element)
    expect(rows(view)).toEqual(standard)
  })

  it('writes to the workspace it was opened in, and says nothing in the next', async () => {
    const api = new HomeApi()
    const view = await openDialog(api)
    await view.click(button(view, 'fx_top', up))
    const held = holdAnswers('GET', '/me/ui-prefs')
    await view.press('arrange-save')
    await useWorkspaces().open(data.ids.shop)
    await settle()
    expect(view.path()).toBe(home)
    held.stop()
    await held.release()
    expect(api.calls('PUT', '/me/ui-prefs').map((call) => call.headers['x-workspace-id'])).toEqual([data.ids.personal])
    expect(api.layouts.prefs[data.ids.shop]!.dashboard_layout).toEqual({ order: [], hidden: [] })
    expect(view.text('toasts')).not.toContain('Your home page is arranged.')
    expect(useCapabilities().capabilities.value?.workspace.id).toBe(data.ids.shop)
  })

  it('is there for who may change nothing, in Arabic too', async () => {
    const view = await openDialog(new HomeApi(standard, []), '/app')
    expect(view.text('arrange-dialog')).toContain('رتّب صفحتك الرئيسية')
    expect(view.textOf('[data-arrange="fx_top"]')).toContain('إلى أين')
    expect(button(view, 'fx_top', up).getAttribute('aria-label')).toBe('حرّك لأعلى: إلى أين')
  })
})
