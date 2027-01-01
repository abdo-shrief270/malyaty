import type { ApiData, User } from '~/types/api'
import type { PushConfig, PushDevice } from '../types/notifications'

/**
 *   unknown       not asked yet, or no answer
 *   none          not set up on the server, or support acts as the user: nothing is said about it
 *   install       an iPhone in the browser: only the installed app can have it
 *   unsupported   this browser cannot do it
 *   blocked       the browser was told not to ask
 */
export type PushStatus = 'unknown' | 'none' | 'install' | 'unsupported' | 'blocked' | 'off' | 'on'

const WORKER_PATIENCE = 10_000

// One thing at a time: two at once could leave the browser and the API with different addresses.
let line: Promise<unknown> = Promise.resolve()
function inLine<T>(job: () => Promise<T>): Promise<T> {
  const next = line.then(job, job)
  line = next.catch(() => undefined)
  return next
}

// Somebody is signing out: nothing may subscribe again behind it.
let leaving = false
// For whom, and in which language, the browser was last looked at.
let followed = ''

const useStatus = () => useState<PushStatus>('push:status', () => 'unknown')
const useConfig = () => useState<PushConfig | null>('push:config', () => null)

/** What empties the state when the user changes, for registerStateReset() in the layer's plugin. */
export function usePushReset(): (change: 'user' | 'workspace') => void {
  const status = useStatus()
  const config = useConfig()
  return (change) => {
    if (change !== 'user') return
    followed = ''
    status.value = 'unknown'
    config.value = null
    const mark = readPushMark()
    // Signed out: gone. A session that ended by itself: the same person goes on having it once they are back.
    if (mark) writePushMark(leaving ? null : { ...mark, renew: true })
    leaving = false
  }
}

const isSupported = (): boolean => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window

async function subscription(): Promise<PushSubscription | null> {
  const worker = await navigator.serviceWorker.getRegistration()
  return (await worker?.pushManager.getSubscription()) ?? null
}

async function subscribe(key: string): Promise<PushSubscription> {
  // `ready` waits for ever where there is no service worker (`pnpm dev`).
  const worker = await Promise.race([navigator.serviceWorker.ready, new Promise<null>((resolve) => setTimeout(() => resolve(null), WORKER_PATIENCE))])
  if (!worker) throw new Error('no service worker')
  return worker.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key })
}

/** Push in this browser (packages/contracts/openapi/notifications.yaml, /push-config and /push-devices). */
export function usePush() {
  const nuxtApp = useNuxtApp()
  // At the time of the call: the layer's plugin asks for this composable before the API client is there.
  const api = () => nuxtApp.runWithContext(() => useApi()) as ReturnType<typeof useApi>
  const user = useState<User | null>('session:user', () => null)
  const { state: support } = useImpersonation()
  const status = useStatus()
  const config = useConfig()
  const language = (): 'ar' | 'en' => (nuxtApp.$i18n.locale.value === 'en' ? 'en' : 'ar')
  const isStill = (owner: string): boolean => user.value?.id === owner && !leaving

  async function loadConfig(): Promise<PushConfig> {
    return (config.value ??= (await api().get<ApiData<PushConfig>>('/push-config')).data)
  }

  /** Tells the API where this browser is reached, and remembers it. */
  async function register(current: PushSubscription, owner: string): Promise<PushDevice> {
    const { endpoint, keys } = current.toJSON()
    const spoken = language()
    const { data } = await api()
      .post<ApiData<PushDevice>>('/push-devices', { kind: 'web', endpoint, keys: { p256dh: keys?.p256dh, auth: keys?.auth }, language: spoken })
      .finally(async () => {
        // Signed out on the way: what was subscribed goes again.
        if (!isStill(owner)) await current.unsubscribe()
      })
    if (!isStill(owner)) return data
    // The API has one address for each session: the one before is gone there.
    writePushMark({ user: owner, device: data.id, endpoint: current.endpoint, language: spoken })
    return data
  }

  async function removeAtApi(device: string): Promise<void> {
    try {
      await api().delete(`/push-devices/${device}`)
    } catch (cause) {
      // Gone already is what was wanted.
      if (!isApiError(cause) || cause.status !== 404) throw cause
    }
  }

  /** Ends it in this browser. What the push service still has for the address does not arrive any more. */
  async function forget(): Promise<void> {
    writePushMark(null)
    await (await subscription())?.unsubscribe()
  }

  /** Brings the browser, the API and what was remembered together, without asking the person anything. */
  async function settle(): Promise<void> {
    const owner = user.value?.id
    if (!owner || !isSupported() || support.value.active || leaving) return
    const mark = readPushMark()
    let current = await subscription()
    if (!mark && !current) return
    // Turned on by somebody else who used this browser: they must not be told anything here any more, nor this person theirs.
    if (mark?.user !== owner) return forget()
    if (Notification.permission !== 'granted') {
      await forget()
      return removeAtApi(mark.device)
    }
    // Removed in the list of another device: that is what they want. With a new address it may only be the API that found the old
    // one gone.
    if (!mark.renew && current?.endpoint === mark.endpoint && !(await api().get<ApiData<PushDevice[]>>('/push-devices')).data.some(({ id }) => id === mark.device)) return forget()
    const key = (await loadConfig()).web?.public_key
    if (!key || !isStill(owner)) return
    if (current && keyText(current.options.applicationServerKey) !== key) {
      await current.unsubscribe()
      current = null
    }
    if (current && !mark.renew && current.endpoint === mark.endpoint && language() === mark.language) return
    current ??= await subscribe(key)
    await register(current, owner)
  }

  /** At the start, and when the user, the language or the address changed. What fails is done at the next start. */
  function sync(): Promise<void> {
    return inLine(settle).catch(() => undefined)
  }

  /** Called after every navigation, which is where a user or a language comes in. */
  async function follow(): Promise<void> {
    if (!user.value || support.value.active) return
    const now = `${user.value.id}:${language()}`
    if (followed === now) return
    followed = now
    await sync()
    if (status.value !== 'unknown') await load()
  }

  async function look(): Promise<PushStatus> {
    if (support.value.active) return 'none'
    if (!(await loadConfig()).web) return 'none'
    const { phone, available } = useInstall()
    if (phone === 'apple' && available.value) return 'install'
    if (!isSupported()) return 'unsupported'
    if (Notification.permission === 'denied') return 'blocked'
    return Notification.permission === 'granted' && readPushMark()?.user === user.value?.id && (await subscription()) ? 'on' : 'off'
  }

  /** How it stands here. Does not throw. */
  async function load(): Promise<void> {
    const owner = user.value?.id
    const found = await inLine(() => nuxtApp.runWithContext(look)).catch(() => 'unknown' as const)
    if (owner === user.value?.id) status.value = found
  }

  /**
   * Only after a tap, and with nothing before it: the browser asks only then. Answers this device as the API has it, or null when
   * it is not on. Throws when it did not work.
   */
  async function turnOn(): Promise<PushDevice | null> {
    const owner = user.value?.id
    const key = config.value?.web?.public_key
    if (!owner || !key) return null
    const permission = await Notification.requestPermission()
    if (permission === 'denied') status.value = 'blocked'
    if (permission !== 'granted') return null
    return inLine(async () => {
      if (!isStill(owner)) return null
      // A new address each time: the one there is may be somebody else's, or dead.
      await (await subscription())?.unsubscribe()
      const current = await subscribe(key)
      const device = await register(current, owner).catch(async (cause: unknown) => {
        await current.unsubscribe().catch(() => undefined)
        throw cause
      })
      if (!isStill(owner)) return null
      status.value = 'on'
      return device
    })
  }

  /** `device` is the one of this browser in the list. */
  async function turnOff(device: string): Promise<void> {
    await removeAtApi(device)
    await inLine(forget)
    if (status.value === 'on') status.value = 'off'
  }

  /** Before signing out, while the session is still there. Does not wait in line: what is running must not hold it up. */
  async function leave(): Promise<void> {
    leaving = true
    if (isSupported()) await (await subscription())?.unsubscribe()
  }

  /** Signing out did not go through: they are still here, and want what they had. */
  function stay(): void {
    leaving = false
    void sync()
  }

  return { status, config, load, sync, follow, turnOn, turnOff, removeAtApi, leave, stay }
}
