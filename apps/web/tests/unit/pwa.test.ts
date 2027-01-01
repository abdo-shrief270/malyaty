import { existsSync } from 'node:fs'
import { join } from 'node:path'
import { runInNewContext } from 'node:vm'
import { describe, expect, it, vi } from 'vitest'
import { phoneOf } from '../../app/utils/install'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import { serviceWorker, webAppManifest } from '../../server/utils/pwa'

describe('the web app manifest', () => {
  it('has the name of the product and opens it in its language', () => {
    expect(webAppManifest('ar')).toMatchObject({ name: ar.app.name, lang: 'ar', dir: 'rtl', start_url: '/app' })
    expect(webAppManifest('en')).toMatchObject({ name: en.app.name, lang: 'en', dir: 'ltr', start_url: '/en/app' })
  })

  it('is one app in both languages', () => {
    expect(webAppManifest('ar').id).toBe(webAppManifest('en').id)
  })

  it('names icons that exist', () => {
    for (const { src } of webAppManifest('ar').icons) expect(existsSync(join(import.meta.dirname, '..', '..', 'public', src)), src).toBe(true)
  })
})

describe('the service worker', () => {
  type Listener = (event: { request: { mode: string; url: string }; respondWith: (answer: Promise<Response>) => void }) => void

  /** Runs it, sends one request through it and gives back its answer: null when it left the request alone. */
  async function answerTo(mode: string, path: string, fetch: () => Promise<Response>): Promise<Response | null> {
    const listeners: Record<string, Listener> = {}
    const self = { addEventListener: (type: string, listener: Listener) => (listeners[type] = listener) }
    // No `caches` here: it would fail if it kept anything.
    runInNewContext(serviceWorker(), { self, fetch, Response, URL })
    let answer: Promise<Response> | null = null
    listeners.fetch!({ request: { mode, url: `https://example.com${path}` }, respondWith: (value) => (answer = value) })
    return answer
  }
  const offline = () => Promise.reject(new TypeError('Failed to fetch'))

  it('leaves every request but the opening of a page alone', async () => {
    const fetch = vi.fn(offline)
    for (const mode of ['cors', 'no-cors', 'same-origin']) expect(await answerTo(mode, '/api/v1/me', fetch)).toBeNull()
    expect(fetch).not.toHaveBeenCalled()
  })

  it('hands on the page itself while there is a connection', async () => {
    const page = new Response('the page')
    expect(await answerTo('navigate', '/app', () => Promise.resolve(page))).toBe(page)
  })

  it('says in the language of the address that it could not be opened', async () => {
    expect(await (await answerTo('navigate', '/app/accounts', offline))!.text()).toContain(ar.errors.unreachable_title)
    expect(await (await answerTo('navigate', '/en', offline))!.text()).toContain(en.errors.unreachable_title)
    expect(await (await answerTo('navigate', '/entry', offline))!.text()).toContain(ar.errors.unreachable_title)
  })
})

describe('what comes by push', () => {
  const id = (n: number) => `01jpush${String(n).padStart(19, '0')}`
  const message = { id: id(1), workspace_id: id(2), title: 'الإيجار مستحق اليوم', body: 'اضغط عندما تدفعه', lang: 'ar', target: { kind: 'scheduled_item', id: id(3) } }
  interface Client { url: string; focus: () => Promise<void>; postMessage: (message: unknown) => void }

  /** The worker of a browser with these windows, and what it did. */
  function start(clients: Client[] = [], language = 'en-GB') {
    const listeners: Record<string, (event: object) => void> = {}
    const done = { shown: [] as { title: string; options: NotificationOptions }[], opened: [] as string[], subscribed: [] as unknown[] }
    const self = {
      addEventListener: (type: string, listener: (event: object) => void) => (listeners[type] = listener),
      navigator: { language },
      registration: {
        showNotification: async (title: string, options: NotificationOptions) => done.shown.push({ title, options }),
        pushManager: { subscribe: async (options: unknown) => done.subscribed.push(options) },
      },
      clients: { matchAll: async () => clients, openWindow: async (path: string) => done.opened.push(path) },
    }
    runInNewContext(serviceWorker(), { self, URL, URLSearchParams })
    const fire = async (type: string, event: object) => {
      let work: Promise<unknown> = Promise.resolve()
      listeners[type]!({ ...event, waitUntil: (value: Promise<unknown>) => (work = value) })
      await work
    }
    return {
      ...done,
      fire,
      push: (text: string | null) => fire('push', { data: text === null ? null : { json: () => JSON.parse(text) as unknown } }),
      tap: () => fire('notificationclick', { notification: { close: () => undefined, data: done.shown.at(-1)!.options.data as unknown } }),
    }
  }
  const window = (path: string, focus = () => Promise.resolve()) => ({ url: `https://example.com${path}`, focus: vi.fn(focus), postMessage: vi.fn() })
  const query = { workspace: id(2), notification: id(1), kind: 'scheduled_item', id: id(3) }

  it('is shown in its language, once for each notification', async () => {
    const worker = start()
    await worker.push(JSON.stringify(message))
    expect(worker.shown[0]).toMatchObject({ title: message.title, options: { body: message.body, lang: 'ar', dir: 'rtl', tag: message.id } })
    await worker.push(JSON.stringify({ ...message, title: 'Rent is due today', body: null, lang: 'en' }))
    expect(worker.shown[1]).toMatchObject({ title: 'Rent is due today', options: { body: '', lang: 'en', dir: 'ltr' } })
    for (const { options } of worker.shown) for (const src of [options.icon!, options.badge!]) expect(existsSync(join(import.meta.dirname, '..', '..', 'public', src)), src).toBe(true)
  })

  it.each([null, 'not json', 'null', '[]', '{}', '{"title":{"a":1}}', '{"title":" ","body":"x"}'])('shows a neutral text for what it cannot read: %s', async (text) => {
    const english = start()
    await english.push(text)
    expect(english.shown).toMatchObject([{ title: en.app.name, options: { body: en.push.unreadable, dir: 'ltr' } }])
    const arabic = start([], 'ar-EG')
    await arabic.push(text)
    expect(arabic.shown).toMatchObject([{ title: ar.app.name, options: { body: ar.push.unreadable, dir: 'rtl' } }])
    await arabic.tap()
    expect(arabic.opened).toEqual(['/app/notifications'])
  })

  it('opens the app at it, in its language', async () => {
    const worker = start([window('/'), window('/auth/sign-in'), window('/apples')])
    await worker.push(JSON.stringify(message))
    await worker.tap()
    await worker.push(JSON.stringify({ ...message, lang: 'en', target: null }))
    await worker.tap()
    await worker.push(JSON.stringify({ ...message, target: { kind: 'budget_month', id: '2026-12' } }))
    await worker.tap()
    expect(worker.opened).toEqual([
      `/app/notifications/open?workspace=${id(2)}&notification=${id(1)}&kind=scheduled_item&id=${id(3)}`,
      `/en/app/notifications/open?workspace=${id(2)}&notification=${id(1)}`,
      `/app/notifications/open?workspace=${id(2)}&notification=${id(1)}&kind=budget_month&id=2026-12`,
    ])
  })

  it('never opens an address that came with it', async () => {
    const worker = start()
    const bad = 'https://evil.example/'
    await worker.push(JSON.stringify({ ...message, url: bad, target: { kind: bad, id: '../../x' } }))
    await worker.tap()
    await worker.push(JSON.stringify({ ...message, workspace_id: bad, lang: bad }))
    await worker.tap()
    expect(worker.opened).toEqual([`/app/notifications/open?workspace=${id(2)}&notification=${id(1)}`, '/en/app/notifications'])
  })

  it('leads the window that is open there, and opens another one when that does not come to the front', async () => {
    const open = window('/en/app/accounts')
    const worker = start([window('/privacy'), open, window('/app')])
    await worker.push(JSON.stringify(message))
    await worker.tap()
    expect(open.focus).toHaveBeenCalledOnce()
    expect(open.postMessage).toHaveBeenCalledWith({ type: 'notification-open', query })
    expect(worker.opened).toEqual([])
    const stuck = start([window('/app', () => Promise.reject(new Error('no')))])
    await stuck.push(JSON.stringify(message))
    await stuck.tap()
    expect(stuck.opened).toHaveLength(1)
  })

  it('takes a new address when the browser drops the old one, and tells the open app', async () => {
    const open = window('/app')
    const worker = start([open])
    const options = { userVisibleOnly: true }
    await worker.fire('pushsubscriptionchange', { oldSubscription: { options }, newSubscription: null })
    await worker.fire('pushsubscriptionchange', { oldSubscription: { options }, newSubscription: {} })
    await worker.fire('pushsubscriptionchange', { oldSubscription: null, newSubscription: null })
    expect(worker.subscribed).toEqual([options])
    expect(open.postMessage).toHaveBeenCalledTimes(3)
    expect(open.postMessage).toHaveBeenCalledWith({ type: 'push-changed' })
  })
})

describe('phoneOf', () => {
  it.each([
    ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15', 5, 'apple'],
    ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15', 5, 'apple'],
    ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15', 0, null],
    ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36', 5, 'android'],
    ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36', 10, null],
  ])('%s with %i touch points', (userAgent, maxTouchPoints, phone) => {
    expect(phoneOf({ userAgent, maxTouchPoints })).toBe(phone)
  })
})
