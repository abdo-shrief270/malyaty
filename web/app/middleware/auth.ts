// Requires a signed-in user: `definePageMeta({ middleware: 'auth' })`. A guest is sent to the sign-in screen with
// the page they wanted as the return path, so this serves every signed-in area (/app, /admin, an invitation).
export default defineNuxtRouteMiddleware(async (to) => {
  // The signed-in areas render in the browser only; there is no session on the server.
  if (import.meta.server) return

  const session = useSession()
  const localePath = useLocalePath()
  try {
    await session.load()
  } catch {
    // The API did not answer: that is not "signed out". The error page offers to try again.
    return abortNavigation(createError({ statusCode: 503, statusMessage: 'api_unreachable', fatal: true }))
  }
  if (!session.user.value) {
    return navigateTo(localePath({ path: '/auth/sign-in', query: { redirect: to.fullPath } }))
  }
})
