// Tells the API which feature modules somebody opened a screen of (POST /events), so that the super-admin panel can say what
// people use: the key of the module and the workspace, never an address or what is on the page. Nothing for guests, nothing
// under /admin, and nothing while a super-admin acts as the user.
export default defineNuxtPlugin((nuxtApp) => {
  const router = useRouter()
  const { user } = useSession()
  const { currentId, moving } = useWorkspaces()
  const { capabilities, moduleState } = useCapabilities()
  const impersonation = useImpersonation()

  // A client of its own: it answers nobody, so an error must not sign anybody out or show a message, and no change waits
  // for it. The API takes a workspace only from its members, so nothing is counted for the wrong person.
  let leaving = false
  const { user: api } = createApiClients({
    baseURL: useRuntimeConfig().public.apiBase,
    locale: () => nuxtApp.$i18n.locale.value,
    workspaceId: () => null,
    fetch: (input, init) => globalThis.fetch(input, { ...init, keepalive: leaving }),
  })
  const events = createScreenEvents((batch, isLeaving) => {
    if (impersonation.state.value.active) return Promise.resolve()
    leaving = isLeaving
    return api.post('/events', { events: batch })
  })

  /** The module of the page that is open, once it is known that it is on in this workspace. */
  const screen = computed(() => {
    const module = router.currentRoute.value.meta.featureModule
    // While another workspace opens, the page of the one before is still there.
    if (!module || !user.value || !currentId.value || moving.value || impersonation.state.value.active) return null
    if (capabilities.value?.workspace.id !== currentId.value || !['enabled', 'hidden'].includes(moduleState(module) ?? '')) return null
    return { userId: user.value.id, workspaceId: currentId.value, module }
  })
  watch([() => router.currentRoute.value.path, screen], () => screen.value && events.opened(screen.value))

  registerStateReset((change) => change === 'user' && events.forget())
  document.addEventListener('visibilitychange', () => document.visibilityState === 'hidden' && events.flush(true))
  window.addEventListener('pagehide', () => events.flush(true))
})
