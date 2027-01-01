import type { Capabilities, UiPrefs } from '~/types/api'
import * as data from '../fixtures/data'
import { ok, type FakeApi, type FakeRequest } from './fake-api'

/**
 * Keeps the preferences of the member in a FakeApi, by workspace, and lets its capabilities follow them as the API's do. Make
 * it when the capabilities have their widgets.
 */
export class HomeLayouts {
  prefs: Record<string, UiPrefs> = {}
  /** The widgets by workspace, as the API has them without preferences. */
  private readonly all: Record<string, Capabilities['widgets']> = {}
  private readonly quick: Record<string, Pick<Capabilities, 'quick_actions' | 'quick_actions_more'>> = {}

  constructor(private readonly api: FakeApi) {
    for (const [workspace, { widgets, quick_actions, quick_actions_more }] of Object.entries(api.capabilities)) {
      this.all[workspace] = widgets
      this.quick[workspace] = { quick_actions, quick_actions_more }
      this.prefs[workspace] = { ...data.uiPrefs, dashboard_layout: { order: [], hidden: [] } }
    }
    const of = ({ headers }: FakeRequest): string => headers['x-workspace-id'] ?? ''
    api.on('GET', '/me/ui-prefs', (request) => ok({ data: this.prefs[of(request)] }))
    api.on('PUT', '/me/ui-prefs', (request) => {
      this.arrange(of(request), request.body as unknown as UiPrefs)
      return ok({ data: this.prefs[of(request)] })
    })
  }

  /** Whatever is left out goes back to the default. */
  arrange(workspace: string, { hidden_modules = [], dashboard_layout: layout = { order: [], hidden: [] }, nav_order = [], quick_actions = [] }: Partial<UiPrefs>): void {
    this.prefs[workspace] = { hidden_modules, dashboard_layout: layout, nav_order, quick_actions }
    const place = (key: string): number => (layout.order.includes(key) ? layout.order.indexOf(key) : layout.order.length)
    const widgets = this.all[workspace]!.filter((widget) => !layout.hidden.includes(widget.key)).sort((a, b) => place(a.key) - place(b.key))
    const { quick_actions: offered, quick_actions_more: more } = this.quick[workspace]!
    const every = [...offered, ...more]
    const quick = quick_actions.length ? quick_actions.filter((key) => every.includes(key)) : offered
    this.api.capabilities[workspace] = { ...this.api.capabilities[workspace]!, widgets, quick_actions: quick, quick_actions_more: every.filter((key) => !quick.includes(key)) }
  }
}
