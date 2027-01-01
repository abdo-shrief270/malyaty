import { beforeEach, describe, expect, it } from 'vitest'
import { defineComponent, h } from 'vue'
import { UiAsync, UiEmptyState } from '#components'
import { registerWidgetLooks, registerWidgets } from '~/utils/registries'
import * as data from './fixtures/data'
import { FakeApi } from './support/fake-api'
import { HomeLayouts } from './support/home-layouts'
import { addMessages, isolateTests, open, settle } from './support/nuxt'

// The home page with a hero, with widgets of a made-up layer.
isolateTests()

const sizes: Record<string, string> = { fx_list: 'md', fx_tile: 'sm', fx_other: 'sm', fx_hero: 'lg', fx_next: 'md' }
const empty = new Set<string>()
beforeEach(() => {
  empty.clear()
  const widget = (key: string) =>
    defineComponent({ setup: () => () => h(UiAsync, { empty: empty.has(key) }, { default: () => key, empty: () => h(UiEmptyState, { message: 'Nothing', actionLabel: 'Add' }) }) })
  registerWidgets(Object.fromEntries(Object.keys(sizes).map((key) => [key, widget(key)])))
  registerWidgetLooks({ fx_hero: { hero: true, tile: widget('with the hero') }, fx_next: { place: 30 } })
  const names = Object.fromEntries(Object.keys(sizes).map((key) => [key, key]))
  addMessages({ ar: { dashboard: { widgets: names } }, en: { dashboard: { widgets: names } } })
})

function homeApi(keys = Object.keys(sizes)) {
  const api = new FakeApi()
  for (const id of Object.keys(api.capabilities)) api.capabilities[id] = { ...data.emptyCapabilities, widgets: keys.map((key) => ({ key, size: sizes[key]! })) }
  return { api, layouts: new HomeLayouts(api) }
}
type View = Awaited<ReturnType<typeof open>>
const keys = (view: View) => view.wrapper.findAll('[data-widget]').map((widget) => widget.attributes('data-widget'))
const quietDown = async () => {
  await new Promise((done) => setTimeout(done, 200))
  await settle()
}

describe('a home page with a hero', () => {
  it('opens with it, above the quick actions, and has its tile among the tiles', async () => {
    const view = await open('/en/app', homeApi().api)
    expect(keys(view)).toEqual(['fx_hero', 'fx_tile', 'fx_hero.tile', 'fx_other', 'fx_next', 'fx_list'])
    expect(view.get('hero').text()).toBe('fx_hero')
    expect(view.get('widgets').element.contains(view.get('hero').element)).toBe(false)
  })

  it('lets what has nothing to say wait at the end, also when the page is opened again', async () => {
    empty.add('fx_next')
    const view = await open('/en/app', homeApi().api)
    await quietDown()
    expect(keys(view)).toEqual(['fx_hero', 'fx_tile', 'fx_hero.tile', 'fx_other', 'fx_list', 'fx_next'])
  })

  it('follows a member who placed it, and shows the same order for arranging', async () => {
    const { api, layouts } = homeApi()
    empty.add('fx_tile')
    layouts.arrange(data.ids.personal, { dashboard_layout: { order: ['fx_tile', 'fx_hero', 'fx_list'], hidden: [] } })
    const view = await open('/en/app', api)
    await quietDown()
    expect(view.find('hero').exists()).toBe(false)
    expect(keys(view)).toEqual(['fx_tile', 'fx_hero.tile', 'fx_hero', 'fx_list', 'fx_other', 'fx_next'])
    await view.get('arrange-home').trigger('click')
    await settle()
    expect(view.wrapper.findAll('[data-arrange]').map((row) => row.attributes('data-arrange'))).toEqual(['fx_tile', 'fx_hero', 'fx_list', 'fx_other', 'fx_next'])
  })

  it('is as before without one', async () => {
    empty.add('fx_list')
    const { api } = homeApi(['fx_list', 'fx_tile', 'fx_next'])
    const view = await open('/en/app', api)
    await quietDown()
    expect(keys(view)).toEqual(['fx_list', 'fx_tile', 'fx_next'])
    expect(api.calls('GET', '/me/ui-prefs')).toEqual([])
    expect(view.wrapper.get('[data-widget="fx_tile"]').classes()).toEqual(['col-span-6', 'lg:col-span-3'])
  })
})
