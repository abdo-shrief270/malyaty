import type { ApiData, UiPrefs } from '~/types/api'
import type { ArrangedWidget } from '../utils/home-arrangement'

type Layout = UiPrefs['dashboard_layout']

/**
 * The member's own order of the widgets on the home page. PUT /me/ui-prefs replaces all of the preferences, so each change
 * reads them, puts only `dashboard_layout` in and sends the rest back as it was, also what this app does not know.
 */
export function useHomeArrangement() {
  const api = useWorkspaceApi()
  const { currentId } = useWorkspaces()
  const { capabilities, refresh } = useCapabilities()

  const shown = (): string[] => (capabilities.value?.widgets ?? []).map((widget) => widget.key)
  const read = async (workspaceId = currentId.value): Promise<UiPrefs> => (await api.get<ApiData<UiPrefs>>('/me/ui-prefs', { workspaceId })).data
  const widgetsOf = (prefs: UiPrefs): ArrangedWidget[] => arrangedWidgets(prefs.dashboard_layout, shown(), (key) => !!widgetComponent(key))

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
    if (currentId.value === workspaceId) await refresh({ fresh: true })
  }

  const save = (widgets: ArrangedWidget[]): Promise<void> => change((layout) => applyArrangement(layout, shown(), widgets))
  /** The order of the API. What is hidden stays hidden. */
  const standard = (): Promise<void> => change((layout) => ({ ...layout, order: [] }))

  return { read, widgetsOf, save, standard }
}
