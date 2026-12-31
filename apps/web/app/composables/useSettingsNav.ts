export interface SettingsNavItem {
  key: string
  label: string
  to: string
}

/**
 * The sections of /app/settings: the shell's own (plugins/shell.ts) and whatever layers registered with
 * registerSettingsSections(). A section with a `permission` shows only to members who hold it in capabilities.
 */
export function useSettingsNav() {
  const { can } = useCapabilities()
  const { t } = useI18n()
  const localePath = useLocalePath()

  const group = (name: 'account' | 'workspace') =>
    computed<SettingsNavItem[]>(() =>
      listSettingsSections()
        .filter((section) => section.group === name && (!section.permission || can(section.permission)) && (!section.when || section.when()))
        .map((section) => ({ key: section.key, label: t(section.label), to: localePath(section.to) })),
    )

  return { account: group('account'), workspace: group('workspace') }
}
