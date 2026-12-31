/** Chrome's offer to install the site; other browsers have none (https://web.dev/articles/customize-install). */
export interface InstallOffer extends Event {
  prompt: () => Promise<{ outcome: 'accepted' | 'dismissed' }>
}

const HIDDEN = 'install:hidden'

/**
 * Putting the web app on the home screen. Where the browser offers it (Chrome, Edge and Samsung on Android, Chrome on a
 * computer) `install()` opens the browser's own question; everywhere else on a phone it opens the steps to do it by hand
 * (<ShellInstallDialog>). plugins/install.client.ts listens for the browser's offer. For the signed-in area only: it
 * reads the browser, so not for a page that is pre-rendered.
 */
export function useInstall() {
  const offer = useState<InstallOffer | null>('install:offer', () => null)
  const installed = useState<boolean>('install:installed', () => isInstalledApp())
  // What the person closed stays closed on this device, whoever signs in.
  const hidden = useState<boolean>('install:hidden', () => {
    try {
      return window.localStorage.getItem(HIDDEN) !== null
    } catch {
      return false
    }
  })
  const stepsOpen = useState<boolean>('install:steps', () => false)
  const phone = phoneOf(navigator)

  /** Whether there is a way to install it here. */
  const available = computed(() => !installed.value && (phone !== null || offer.value !== null))
  /** Whether to point it out: on a phone, until it is installed or the notice was closed. */
  const suggested = computed(() => available.value && phone !== null && !hidden.value)

  function hide(): void {
    hidden.value = true
    try {
      window.localStorage.setItem(HIDDEN, '1')
    } catch {
      // Without storage it only comes back at the next visit.
    }
  }

  function markInstalled(): void {
    installed.value = true
    offer.value = null
    hide()
  }

  async function install(): Promise<void> {
    const current = offer.value
    if (!current) {
      stepsOpen.value = true
      return
    }
    // The browser lets one offer be used once; it makes a new one when it sees fit.
    offer.value = null
    await current.prompt()
  }

  return { phone, offer, available, suggested, stepsOpen, install, hide, markInstalled }
}
