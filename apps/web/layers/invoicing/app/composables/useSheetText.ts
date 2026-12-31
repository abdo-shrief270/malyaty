import type { InvoiceLanguage } from '../types/invoicing'

/** The words of an invoice in its own language, whatever language the app is in. */
export function useSheetText(language: () => InvoiceLanguage) {
  const { t } = useI18n()
  const { $i18n } = useNuxtApp()
  /** Which languages there are words for: the invoice can change its own, or come later than the page. */
  const loaded = reactive(new Set<InvoiceLanguage>())
  const isLoaded = computed(() => loaded.has(language()))
  async function ready(): Promise<void> {
    const now = language()
    await $i18n.loadLocaleMessages(now)
    loaded.add(now)
  }
  watch(language, ready, { immediate: true })

  const word = (key: string, values: Record<string, string> = {}): string => t(key, values, { locale: language() })
  /** `December 31, 2026` and `31 ديسمبر 2026`, as on the PDF. */
  const date = (day: string): string =>
    new Intl.DateTimeFormat(language() === 'ar' ? 'ar-EG' : 'en-US', { dateStyle: 'long', numberingSystem: 'latn', calendar: 'gregory', timeZone: 'UTC' }).format(new Date(`${day}T00:00:00Z`))

  return { isLoaded, ready, word, date }
}
