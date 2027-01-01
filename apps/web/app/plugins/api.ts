// Wires the HTTP client (utils/api-client.ts) to the app: the API's address, the active language, the current
// workspace, the check before a write, and what happens when the session ends, a module was switched off or support is impersonating.
// Pages and layers use useApi() and useWorkspaceApi(), never this plugin directly.
export default defineNuxtPlugin((nuxtApp) => {
  const config = useRuntimeConfig()
  // Written by useWorkspaces(); read here on every tenant call.
  const currentWorkspaceId = useState<string | null>('workspaces:current', () => null)

  // The events fire after an await, outside any component: give the composables their Nuxt context back.
  const inApp = (action: () => unknown): void => {
    void nuxtApp.runWithContext(action)
  }

  const clients = createApiClients({
    baseURL: config.public.apiBase,
    locale: () => nuxtApp.$i18n.locale.value,
    workspaceId: () => currentWorkspaceId.value,
    beforeWrite: (call) => nuxtApp.runWithContext(() => useIdentity().beforeWrite(call)),
    events: {
      response: (response, options) => inApp(() => useImpersonation().observe(response, options.changesSession)),
      unauthenticated: (error) => inApp(() => useSession().expire(error)),
      // docs/04, section 3: refetch capabilities when the API answers 403 module_disabled, or 503 module_paused.
      moduleDisabled: () => inApp(() => useCapabilities().refresh()),
      saved: () => inApp(() => useCapabilities().noteSaved()),
      error: (error) => {
        if (error.code === 'impersonation_forbidden') inApp(() => useImpersonation().refused())
        if (error.code === 'workspace_forbidden') inApp(() => useWorkspaces().recheck())
      },
    },
  })

  return { provide: { api: clients.user, workspaceApi: clients.workspace } }
})
