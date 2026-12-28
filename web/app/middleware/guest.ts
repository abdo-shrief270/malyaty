// For the screens only a guest needs (sign in, register, forgot password): somebody who is signed in already goes
// on to where they were heading, or to the product.
export default defineNuxtRouteMiddleware(async (to) => {
  if (import.meta.server) return

  const session = useSession()
  const localePath = useLocalePath()
  try {
    await session.load()
  } catch {
    // The API did not answer: show the form; submitting it will say what is wrong.
    return
  }
  if (session.user.value) return navigateTo(safeRedirect(to.query.redirect, localePath('/app')))
})
