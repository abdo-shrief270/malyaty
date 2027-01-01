import type { ApiData, UiPrefs } from '~/types/api'
import type { ArrangedWidget } from '../utils/home-arrangement'

type Layout = UiPrefs['dashboard_layout']

/** The order the member gave the home page, as the preferences had it last; null until somebody asked. Emptied with the workspace. */
export const useOwnHomeOrder = () => useState<string[] | null>('home:own-order', () => null)

/**
 * The member's own order of the widgets on the home page. PUT /me/ui-prefs replaces all of the preferences, so each change
 * reads them, puts only `dashboard_layout` and `quick_actions` in and sends the rest back as it was, also what this app does not know.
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

  /** The quick actions there are, those the member has first. */
  const actions = (): ArrangedWidget[] =>
    [...(capabilities.value?.quick_actions ?? []).map((key) => ({ key, hidden: false })), ...(capabilities.value?.quick_actions_more ?? []).map((key) => ({ key, hidden: true }))].filter(({ key }) => !!quickActionDefinition(key))

  /** Throws when nothing was changed. An answer that got lost counts when the preferences are as wanted. */
  async function change(wanted: (prefs: UiPrefs) => Pick<UiPrefs, 'dashboard_layout' | 'quick_actions'>): Promise<void> {
    const workspaceId = currentId.value
    const prefs = await read(workspaceId)
    const next = wanted(prefs)
    try {
      await api.put('/me/ui-prefs', { ...prefs, ...next }, { workspaceId })
    } catch (cause) {
      if (!isAnswerLost(cause)) throw cause
      const now = await read(workspaceId).catch(() => null)
      if (!now || !isSameLayout(now.dashboard_layout, next.dashboard_layout) || JSON.stringify(now.quick_actions) !== JSON.stringify(next.quick_actions)) {
        // Nobody knows: the home page shows what the API has.
        if (!now && currentId.value === workspaceId) void refresh({ fresh: true })
        throw cause
      }
    }
    if (currentId.value !== workspaceId) return
    ownOrder.value = next.dashboard_layout.order
    await refresh({ fresh: true })
  }

  /** Without `quick`, the quick actions stay as they are. */
  const save = (widgets: ArrangedWidget[], quick?: ArrangedWidget[]): Promise<void> =>
    change(({ dashboard_layout: layout, quick_actions: own }) => ({
      dashboard_layout: applyArrangement(asShown(layout), shown(layout), widgets),
      quick_actions: quick ? chosenActions(own.length ? own : (capabilities.value?.quick_actions ?? []), quick) : own,
    }))
  /** The order and the quick actions of the API. Cards that are hidden stay hidden. */
  const standard = (): Promise<void> => change(({ dashboard_layout: layout }) => ({ dashboard_layout: { ...layout, order: [] }, quick_actions: [] }))

  return { read, widgetsOf, actions, save, standard }
}
