// The welcome is for somebody without a workspace. Another one is made at /app/workspaces/new.
export default defineNuxtRouteMiddleware(() => {
  if (import.meta.client && useWorkspaces().current.value) return navigateTo(useLocalePath()('/app'))
})
