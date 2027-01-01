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
 * a word over it, until it is left or the words are taken out. Only the layout calls this.
 */
export function usePausedPage() {
  // Not useRoute(): that one waits for a page to be shown, and a paused one never is.
  const router = useRouter()
  const { capabilities } = useCapabilities()

  const page = computed<PausedPage | null>(() => {
    const key = (router.currentRoute.value.meta as { featureModule?: string }).featureModule
    const module = key ? capabilities.value?.modules[key] : undefined
    return key && module?.reason === 'paused' ? { module: key, message: module.message ?? null } : null
  })

  const kept = useState<string | null>('capabilities:kept', () => null)
  // Before anything is drawn from the new capabilities: a page hides its form from who may not use it, and the words with it.
  watch(() => page.value?.module ?? null, (module) => (kept.value = module && hasUnsavedWords() ? module : null), { flush: 'sync', immediate: true })
  watch(hasUnsavedWords, (has) => {
    if (!has) kept.value = null
  })
  const keeps = computed(() => page.value !== null && kept.value === page.value.module)

  return { page, keeps }
}
