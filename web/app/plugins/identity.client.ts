// Another tab may have changed who is signed in while this one was in the background (useIdentity()).
export default defineNuxtPlugin((nuxtApp) => {
  const { doubt, confirm } = useIdentity()
  const { status } = useSession()

  const leave = (): void => doubt()
  // `focus` and `visibilitychange` often come together; confirm() then asks once.
  const comeBack = (): void => {
    // Nothing to do on a failure: a change loads the page again, and without an answer the next write asks again.
    void nuxtApp.runWithContext(() => confirm()).catch(() => undefined)
  }

  window.addEventListener('blur', leave)
  window.addEventListener('focus', comeBack)
  document.addEventListener('visibilitychange', () => (document.visibilityState === 'hidden' ? leave() : comeBack()))
  // "Back" can bring a page out of the browser's memory as it was left, also after signing out.
  window.addEventListener('pageshow', (event) => {
    if (!event.persisted) return
    if (status.value === 'guest') return hardReload()
    leave()
    comeBack()
  })
})
