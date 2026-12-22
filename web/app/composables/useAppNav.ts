import type { Component } from 'vue'

export interface AppNavItem {
  key: string
  label: string
  icon: Component | null
  /** Path with the language prefix, ready for <NuxtLink>. */
  to: string
  /** Caption above the first entry of a group, already translated. */
  group: string | null
  badge: number | null
}

export interface AppNavMoreItem {
  key: string
  module: string
  label: string
  icon: Component | null
}

/**
 * The navigation of the product, built only from `GET /me/capabilities` (CLAUDE.md rule 6):
 *   - `items`: the `nav` entries in the API's order
 *   - `more`:  the `nav_more` entries, modules that are off and could be switched on, for the faded "More" section
 *
 * How an entry looks comes from the nav registry (utils/registries.ts) or, without a definition, from the i18n
 * key `nav.<key>` and the icon name the API sent. An entry this client has no label for is left out: the API may
 * know a module before the web app does.
 */
export function useAppNav() {
  const { capabilities } = useCapabilities()
  const { t, te } = useI18n()
  const localePath = useLocalePath()

  function labelOf(key: string): string | null {
    const i18nKey = navDefinition(key)?.label ?? `nav.${key}`
    return te(i18nKey) ? t(i18nKey) : null
  }

  const items = computed<AppNavItem[]>(() =>
    (capabilities.value?.nav ?? []).flatMap((entry) => {
      const label = labelOf(entry.key)
      if (!label) return []
      const definition = navDefinition(entry.key)
      const count = definition?.badge?.()
      return [
        {
          key: entry.key,
          label,
          icon: resolveIcon(definition?.icon ?? entry.icon),
          to: localePath(entry.route),
          group: definition?.group && te(definition.group) ? t(definition.group) : null,
          badge: typeof count === 'number' && count > 0 ? count : null,
        },
      ]
    }),
  )

  const more = computed<AppNavMoreItem[]>(() =>
    (capabilities.value?.nav_more ?? []).flatMap((entry) => {
      const label = labelOf(entry.key)
      if (!label) return []
      return [{ key: entry.key, module: entry.module, label, icon: resolveIcon(navDefinition(entry.key)?.icon) }]
    }),
  )

  /** True when the API's own navigation already leads to the given path (so the shell does not repeat it). */
  const hasRoute = (path: string): boolean => (capabilities.value?.nav ?? []).some((entry) => entry.route === path)

  return { items, more, hasRoute }
}
