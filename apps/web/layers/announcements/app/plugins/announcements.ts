import AnnouncementBar from '../components/AnnouncementBar.vue'

export default defineNuxtPlugin((nuxtApp) => {
  // Each time anew: a handler runs long after this, when the state may have been emptied.
  const line = () => nuxtApp.runWithContext(useAnnouncementLine) as ReturnType<typeof useAnnouncementLine>

  registerTopLine(AnnouncementBar)
  registerStateReset((change) => change === 'user' && line().forget())
  if (import.meta.server) return

  const { user } = useSession()
  const isInApp = (path: string): boolean => /^\/app(\/|$)/.test(barePath(path))

  // Asked as soon as it is known who it is for and that the app opens: then the answer comes with the page as a rule.
  let heading = ''
  const ask = (): void => {
    if (user.value && isInApp(heading)) void line().ask()
  }
  nuxtApp.$router.beforeEach((to) => {
    heading = to.path
    ask()
  })
  watch(() => user.value?.id, ask, { flush: 'sync' })
  // A filter in the address is the same page.
  nuxtApp.$router.afterEach((to, from) => {
    if (to.path !== from.path) line().turnPage()
  })
  // The first page of a visit is there only when the app is.
  nuxtApp.hook('app:suspense:resolve', notePageShown)
  for (const event of ['pointerdown', 'keydown', 'wheel']) window.addEventListener(event, notePageUse, { capture: true, passive: true })
})
