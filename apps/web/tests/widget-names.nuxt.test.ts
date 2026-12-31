import { describe, expect, it } from 'vitest'
import { listWidgets, useNuxtApp } from '#imports'

// What the layers of this app registered in their plugins; no test adds one here. Where the home page is arranged, a widget is
// nothing but its name.
describe('the name of a widget', () => {
  it('is there for each that is registered, in both languages', async () => {
    const { $i18n } = useNuxtApp()
    const keys = listWidgets()
    expect(keys).toContain('account_balances')
    for (const locale of ['ar', 'en'] as const) {
      await $i18n.loadLocaleMessages(locale)
      expect(keys.filter((key) => !$i18n.te(`dashboard.widgets.${key}`, locale)), locale).toEqual([])
    }
  })
})
