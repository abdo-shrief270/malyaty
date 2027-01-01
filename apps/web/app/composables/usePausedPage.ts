export interface PausedPage {
  /** The key of the feature module the page belongs to. */
  module: string
  /** What to tell people, in the request language. */
  message: string | null
}

/**
 * The page that is open, when its feature is stopped for everybody for now (the reason `paused` in the capabilities), so the
 * layout shows that in its place. Which module a page belongs to is `featureModule` of its route, which the build sets
 * (nuxt.config.ts of `layers/analytics`); a page without it is never paused.
 *
 * `keeps`: something typed in it was not saved when it stopped. Then the page stays as it was (useCapabilities().can()), with
 * a word over it, until it is left or the words are taken out. Once they are saved it works again, whatever the capabilities
 * still say, and the record shows.
 *
 * It asks for the capabilities again while something is paused, and says when the feature of the page is back. Only the
 * layout calls this.
 */
export function usePausedPage() {
  // Not useRoute(): that one waits for a page to be shown, and a paused one never is.
  const router = useRouter()
  const { capabilities, moduleState, recheckPaused } = useCapabilities()
  const { t } = useI18n()
  const labels = useLabels()
  const toasts = useToasts()

  const proved = useState<string | null>('capabilities:proved', () => null)
  const ownModule = computed(() => (router.currentRoute.value.meta as { featureModule?: string }).featureModule)
  const page = computed<PausedPage | null>(() => {
    const key = ownModule.value
    const module = key ? capabilities.value?.modules[key] : undefined
    if (!key || module?.reason !== 'paused' || (proved.value === key && !hasUnsavedWords())) return null
    return { module: key, message: module.message ?? null }
  })

  const kept = useState<string | null>('capabilities:kept', () => null)
  // Before anything is drawn from the new capabilities: a page hides its form from who may not use it, and the words with it.
  watch(() => page.value?.module ?? null, (module) => (kept.value = module && hasUnsavedWords() ? module : null), { flush: 'sync', immediate: true })
  watch(hasUnsavedWords, (has) => {
    if (!has) kept.value = null
  })
  const keeps = computed(() => page.value !== null && kept.value === page.value.module)

  // Another page; a filter in the address is the same one.
  watch(() => router.currentRoute.value.path, () => recheckPaused(), { immediate: true })
  const onVisible = (): void => {
    if (document.visibilityState === 'visible') recheckPaused()
  }
  onMounted(() => document.addEventListener('visibilitychange', onVisible))
  onBeforeUnmount(() => document.removeEventListener('visibilitychange', onVisible))

  watch(
    page,
    (now, before) => {
      if (now || !before || ownModule.value !== before.module) return
      // Switched off in the workspace meanwhile, or not in its plan: gone, and not back.
      if (!capabilities.value || ['available', 'unavailable'].includes(moduleState(before.module) ?? '')) return
      toasts.success(t('paused.back', { name: labels.moduleName(before.module) }))
      // "Check again" went away with the word that it is paused.
      void keepFocus('#main')
    },
    { flush: 'post' },
  )

  return { page, keeps }
}
