import { vi } from 'vitest'
import { publicKey } from '../fixtures/notifications'

const bytes = (key: string): ArrayBuffer => Uint8Array.from(atob(key.replaceAll('-', '+').replaceAll('_', '/')), (char) => char.charCodeAt(0)).buffer

class Subscription {
  constructor(
    readonly endpoint: string,
    readonly options: { applicationServerKey: ArrayBuffer },
    private readonly gone: (one: Subscription) => void,
  ) {}
  toJSON() {
    return { endpoint: this.endpoint, expirationTime: null, keys: { p256dh: 'p256dh-key', auth: 'auth-key' } }
  }
  unsubscribe = vi.fn(async () => {
    this.gone(this)
    return true
  })
}

/** The browser's side of push: what the person answers, and the one subscription there can be. */
export class FakeBrowser {
  permission: NotificationPermission = 'default'
  /** What the person will say. */
  answer: NotificationPermission = 'granted'
  current: Subscription | null = null
  asked = 0
  subscribes = 0
  failure: Error | null = null
  private readonly worker = new EventTarget()

  constructor() {
    const pushManager = {
      getSubscription: async () => this.current,
      subscribe: async ({ applicationServerKey }: { applicationServerKey: string }) => {
        if (this.failure) throw this.failure
        return (this.current ??= this.make(applicationServerKey))
      },
    }
    const registration = { pushManager }
    vi.stubGlobal('PushManager', () => undefined)
    vi.stubGlobal('Notification', Object.defineProperty(() => undefined, 'permission', { get: () => this.permission }))
    Object.assign(Notification, {
      requestPermission: async () => {
        this.asked += 1
        return (this.permission = this.answer)
      },
    })
    Object.defineProperty(navigator, 'serviceWorker', {
      configurable: true,
      value: Object.assign(this.worker, { getRegistration: async () => registration, ready: Promise.resolve(registration) }),
    })
  }

  /** What the browser had from an earlier visit. */
  subscribed(key = publicKey): Subscription {
    this.permission = 'granted'
    return (this.current = this.make(key))
  }

  leave(): void {
    Reflect.deleteProperty(navigator, 'serviceWorker')
  }

  private make(key: string): Subscription {
    return new Subscription(`https://push.example/${++this.subscribes}`, { applicationServerKey: bytes(key) }, (one) => {
      if (this.current === one) this.current = null
    })
  }
}
