/** Title, description and link preview of a public page. */
export function useSitePage(title: () => string, description: () => string): void {
  const { t } = useI18n()
  useSeoMeta({
    title,
    description,
    ogTitle: title,
    ogDescription: description,
    ogSiteName: () => t('app.name'),
    ogType: 'website',
    twitterCard: 'summary',
  })
}

/** Who runs the service and where to reach them, both set when the site is built (layers/site/nuxt.config.ts). */
export function useOperator() {
  const { t } = useI18n()
  const { contactEmail, operatorName } = useRuntimeConfig().public
  return { email: contactEmail, name: computed(() => operatorName || t('app.name')) }
}
