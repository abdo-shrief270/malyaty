import type { InstallOffer } from '~/composables/useInstall'

// Makes the site installable (server/utils/pwa.ts) and keeps the browser's offer to install it for our own button.
export default defineNuxtPlugin(() => {
  const { offer, markInstalled } = useInstall()

  window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault()
    // Raw: prompt() works only on the browser's own object.
    offer.value = markRaw(event as InstallOffer)
  })
  window.addEventListener('appinstalled', markInstalled)

  // Not under `pnpm dev`, where it would stay in the browser for every other project on the same port.
  if (!import.meta.dev && 'serviceWorker' in navigator) {
    // Without it the site works the same, only a start without a connection shows the browser's own page.
    void navigator.serviceWorker.register('/sw.js').catch(() => undefined)
  }
})
