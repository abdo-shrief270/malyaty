// For pages that work inside a workspace (everything under /app): loads the user's workspaces, picks the current
// one and loads its capabilities before the page renders. Runs after `auth`. A user without any workspace is led
// to create one, except from the pages about their own account, which need none. Failures do not stop the
// navigation: the layout shows them with a way to try again.
export default defineNuxtRouteMiddleware(async (to) => {
  if (import.meta.server) return

  const workspaces = useWorkspaces()
  const { capabilities, refresh } = useCapabilities()
  const localePath = useLocalePath()

  await workspaces.load()
  if (!workspaces.loaded.value) return

  if (!workspaces.current.value) {
    const isOpen = [welcomePath(), NEW_WORKSPACE_PATH].some((path) => to.path === localePath(path)) || isAccountPath(to.path)
    return isOpen ? undefined : navigateTo(localePath(welcomePath()))
  }
  if (capabilities.value?.workspace.id !== workspaces.current.value.id) await refresh()
})
