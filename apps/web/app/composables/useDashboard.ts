import type { Component } from 'vue'

export interface DashboardWidget {
  key: string
  size: string
  component: Component
}

export interface DashboardQuickAction {
  key: string
  label: string
  icon: Component | null
  to: string | null
  run: (() => void) | null
}

/**
 * The dashboard, built only from `GET /me/capabilities`: `widgets` (already in the member's order, without the
 * ones they hid) and `quick_actions`. Each key is looked up in the registry a feature layer added to
 * (utils/registries.ts); a key nobody registered is ignored, so the API can ship a widget before the web app
 * does (docs/04, section 6). `allHidden`: there are widgets, and the member hid every one.
 */
export function useDashboard() {
  const { capabilities } = useCapabilities()
  const { t, te } = useI18n()
  const localePath = useLocalePath()

  const drawn = computed<DashboardWidget[]>(() =>
    (capabilities.value?.widgets ?? []).flatMap((widget) => {
      const component = widgetComponent(widget.key)
      return component ? [{ key: widget.key, size: widget.size, component }] : []
    }),
  )
  const ownOrder = useOwnHomeOrder()
  const hasHero = computed(() => drawn.value.some(({ key }) => looksOfWidget(key).hero))
  const widgets = computed<DashboardWidget[]>(() => homeWidgets(drawn.value, ownOrder.value ?? [], looksOfWidget))
  /** With a hero, the places depend on whether the member arranged the page. */
  const isPlaced = computed(() => !hasHero.value || ownOrder.value !== null)
  /** Nobody arranged the page, so what has nothing to say may wait at its end. */
  const isStandard = computed(() => hasHero.value && !ownOrder.value?.length)

  const quickActions = computed<DashboardQuickAction[]>(() =>
    (capabilities.value?.quick_actions ?? []).flatMap((key) => {
      const definition = quickActionDefinition(key)
      if (!definition || !te(definition.label)) return []
      return [
        {
          key,
          label: t(definition.label),
          icon: resolveIcon(definition.icon),
          to: definition.to ? localePath(definition.to) : null,
          run: definition.run ?? null,
        },
      ]
    }),
  )

  // Without a widget to show, the member may have hidden them all, which only their preferences say. Without an answer the
  // page is as empty as it looks, and can still be arranged. With a hero they say whether the member has an order.
  const arrangement = useHomeArrangement()
  const hidden = ref(false)
  let asked = 0
  watch(
    [() => widgets.value.length, capabilities],
    async ([count]) => {
      const call = ++asked
      hidden.value = false
      if ((count && !hasHero.value) || !capabilities.value) return
      const prefs = await arrangement.read().catch(() => null)
      if (call !== asked) return
      hidden.value = !count && !!prefs && arrangement.widgetsOf(prefs).length > 0
      ownOrder.value = prefs?.dashboard_layout.order ?? ownOrder.value ?? []
    },
    { immediate: true },
  )
  const allHidden = computed(() => hidden.value && !widgets.value.length)

  return { widgets, quickActions, allHidden, hasHero, isPlaced, isStandard }
}
