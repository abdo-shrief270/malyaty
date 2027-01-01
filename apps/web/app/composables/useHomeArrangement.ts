import type { ApiData, UiPrefs } from '~/types/api'
import type { ArrangedWidget } from '../utils/home-arrangement'

type Layout = UiPrefs['dashboard_layout']

/** The order the member gave the home page, as the preferences had it last; null until somebody asked. Emptied with the workspace. */
export const useOwnHomeOrder = () => useState<string[] | null>('home:own-order', () => null)

/**
 * The member's own order of the widgets on the home page. PUT /me/ui-prefs replaces all of the preferences, so each change
 * reads them, puts only `dashboard_layout` in and sends the rest back as it was, also what this app does not know.
 */
export function useHomeArrangement() {
  const api = useWorkspaceApi()
  const { currentId } = useWorkspaces()
  const { capabilities, refresh } = useCapabilities()
  const ownOrder = useOwnHomeOrder()

  /** In the order of the page: where the member has none, that is not always the one of the API (homeWidgets()). */
  const shown = (layout: Layout): string[] => homeWidgets(capabilities.value?.widgets ?? [], layout.order, looksOfWidget).map((widget) => widget.key)
  const asShown = (layout: Layout): Layout => ({ ...layout, order: orderWithHero(layout.order, shown(layout), looksOfWidget) })
  const read = async (workspaceId = currentId.value): Promise<UiPrefs> => (await api.get<ApiData<UiPrefs>>('/me/ui-prefs', { workspaceId })).data
  const widgetsOf = (prefs: UiPrefs): ArrangedWidget[] => arrangedWidgets(asShown(prefs.dashboard_layout), shown(prefs.dashboard_layout), (key) => !!widgetComponent(key))

  /** Throws when nothing was changed. An answer that got lost counts when the preferences are as wanted. */
  async function change(wanted: (layout: Layout) => Layout): Promise<void> {
    const workspaceId = currentId.value
    const prefs = await read(workspaceId)
    const layout = wanted(prefs.dashboard_layout)
    try {
      await api.put('/me/ui-prefs', { ...prefs, dashboard_layout: layout }, { workspaceId })
    } catch (cause) {
      if (!isAnswerLost(cause)) throw cause
      const now = await read(workspaceId).catch(() => null)
      if (!now || !isSameLayout(now.dashboard_layout, layout)) {
        // Nobody knows: the home page shows what the API has.
        if (!now && currentId.value === workspaceId) void refresh({ fresh: true })
        throw cause
      }
    }
    if (currentId.value !== workspaceId) return
    ownOrder.value = layout.order
    await refresh({ fresh: true })
  }

  const save = (widgets: ArrangedWidget[]): Promise<void> => change((layout) => applyArrangement(asShown(layout), shown(layout), widgets))
  /** The order of the API. What is hidden stays hidden. */
  const standard = (): Promise<void> => change((layout) => ({ ...layout, order: [] }))

  return { read, widgetsOf, save, standard }
}
