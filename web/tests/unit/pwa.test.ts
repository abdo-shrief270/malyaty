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
