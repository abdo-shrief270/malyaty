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
 * `keeps`: something typed in it is not saved. Then the page stays, with a word over it, until it is left.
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
  const keeps = computed(() => page.value !== null && hasUnsavedWords())

  return { page, keeps }
}
