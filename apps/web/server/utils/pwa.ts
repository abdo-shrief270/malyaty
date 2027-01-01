// What makes the web app installable on a phone, made from the language files when the site is built: the web app
// manifest (one per language) and the service worker.
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

const languages = {
  ar: { dir: 'rtl', prefix: '', messages: ar },
  en: { dir: 'ltr', prefix: '/en', messages: en },
} as const

export type PwaLanguage = keyof typeof languages

export function webAppManifest(lang: PwaLanguage) {
  const { dir, prefix, messages } = languages[lang]
  return {
    // The same in both languages, so the phone keeps one app whichever language it was installed in.
    id: '/app',
    name: messages.app.name,
    short_name: messages.app.name,
    description: messages.app.tagline,
    lang,
    dir,
    start_url: `${prefix}/app`,
    scope: '/',
    display: 'standalone',
    // `ground` of the design system: the screen while the app starts, and the bar with the clock.
    background_color: '#ffffff',
    theme_color: '#ffffff',
    categories: ['finance', 'productivity'],
    icons: [
      { src: '/icons/icon-192.png', sizes: '192x192', type: 'image/png', purpose: 'any' },
      { src: '/icons/icon-512.png', sizes: '512x512', type: 'image/png', purpose: 'any' },
      { src: '/icons/maskable-512.png', sizes: '512x512', type: 'image/png', purpose: 'maskable' },
    ],
  }
}

const escapeHtml = (text: string): string => text.replace(/[&<>"]/g, (char) => `&#${char.charCodeAt(0)};`)

/** The page for a start without a connection. It has to stand alone: nothing else can be loaded then. */
export function offlinePage(lang: PwaLanguage): string {
  const { dir, messages } = languages[lang]
  const text = { title: messages.errors.unreachable_title, text: messages.errors.unreachable_text, retry: messages.states.retry }
  // Colours are the tokens of docs/06-design-system.md. The link leads to the address that did not open.
  return `<!DOCTYPE html><html lang="${lang}" dir="${dir}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>${escapeHtml(messages.app.name)}</title><style>
body{margin:0;background:#fff;color:#0f1b2d;font:400 1rem/1.5 system-ui,sans-serif}
main{box-sizing:border-box;min-height:100dvh;max-width:28rem;margin:auto;padding:1.5rem;display:flex;flex-direction:column;align-items:flex-start;justify-content:center;gap:1.25rem}
h1{margin:0;font-size:1.625rem}p{margin:0;color:#525e76}
a{display:inline-flex;align-items:center;min-height:3rem;padding:0 1.25rem;border-radius:999px;background:#1d55e8;color:#fff;font-weight:700;text-decoration:none}
</style></head><body><main><svg viewBox="0 0 100 100" width="56" height="56" fill="none" stroke="#1d55e8" stroke-width="14" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="63" cy="36" r="20"/><path d="M63 56H22V90"/></svg><h1>${escapeHtml(text.title)}</h1><p>${escapeHtml(text.text)}</p><a href="">${escapeHtml(text.retry)}</a></main></body></html>`
}

/**
 * The service worker. It does two things. When a page cannot be loaded it answers with the offline page, which it carries
 * inside itself; every other request passes it by. And it shows what comes by push, and opens the app at it.
 *
 * It keeps nothing on the device, neither pages nor answers of the API: this app shows people's money, and what is on a
 * phone outlives signing out.
 *
 * What the API sends (WP-603): `{ id, workspace_id, title, body, lang, target: { kind, id } | null }`. The id of a target is a
 * ULID, or a month such as `2026-12` for the plan of it. An address in it would not be used: a tap leads to our own page /app/notifications/open, which gets the ids and finds the way (layers/notifications).
 * A window of the app that is open already is told the same, `{ type: 'notification-open', query }`, and goes there itself, so
 * that what is being typed in it is asked about first. `{ type: 'push-changed' }` says that the browser has a new address.
 */
export function serviceWorker(): string {
  const texts = { ar: { title: ar.app.name, body: ar.push.unreadable }, en: { title: en.app.name, body: en.push.unreadable } }
  return `const pages = ${JSON.stringify({ ar: offlinePage('ar'), en: offlinePage('en') })}
const texts = ${JSON.stringify(texts)}
self.addEventListener('install', () => self.skipWaiting())
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()))
self.addEventListener('fetch', (event) => {
  if (event.request.mode !== 'navigate') return
  event.respondWith(
    fetch(event.request).catch(() => {
      const english = /^\\/en(\\/|$)/.test(new URL(event.request.url).pathname)
      return new Response(english ? pages.en : pages.ar, {
        status: 503,
        headers: {
          'Content-Type': 'text/html; charset=utf-8',
          'Content-Security-Policy': "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'",
        },
      })
    }),
  )
})

const isId = (value) => typeof value === 'string' && /^[0-9a-z]{26}$/i.test(value)
const isTarget = (value) => isId(value) || (typeof value === 'string' && /^[0-9]{4}-(0[1-9]|1[0-2])$/.test(value))
const isKind = (value) => typeof value === 'string' && /^[a-z_]{1,40}$/.test(value)
function read(data) {
  try {
    const message = data.json()
    return typeof message.title === 'string' && message.title.trim() ? message : null
  } catch {
    return null
  }
}

self.addEventListener('push', (event) => {
  // Something has to be shown for every push, or the browser takes the permission away.
  const message = read(event.data) || {}
  const lang = ['ar', 'en'].includes(message.lang) ? message.lang : /^ar\\b/i.test(self.navigator.language) ? 'ar' : 'en'
  const text = message.title ? { title: message.title, body: typeof message.body === 'string' ? message.body : '' } : texts[lang]
  const target = message.target || {}
  const query = isId(message.id) && isId(message.workspace_id) ? { workspace: message.workspace_id, notification: message.id } : null
  if (query && isKind(target.kind) && isTarget(target.id)) Object.assign(query, { kind: target.kind, id: target.id })
  event.waitUntil(
    self.registration.showNotification(text.title, {
      body: text.body,
      lang,
      dir: lang === 'ar' ? 'rtl' : 'ltr',
      icon: '/icons/icon-192.png',
      badge: '/icons/badge-96.png',
      tag: isId(message.id) ? message.id : 'notification',
      data: { lang, query },
    }),
  )
})

const windows = async () =>
  (await self.clients.matchAll({ type: 'window', includeUncontrolled: true })).filter((client) => /^(\\/en)?\\/app(\\/|$)/.test(new URL(client.url).pathname))

self.addEventListener('notificationclick', (event) => {
  event.notification.close()
  const { lang, query } = event.notification.data
  const open = async () => {
    // The one that was used last comes first.
    const [client] = await windows()
    if (client) {
      try {
        await client.focus()
        return client.postMessage({ type: 'notification-open', query })
      } catch {
        // It may not come to the front: another one opens.
      }
    }
    return self.clients.openWindow((lang === 'en' ? '/en' : '') + '/app/notifications' + (query ? '/open?' + new URLSearchParams(query) : ''))
  }
  event.waitUntil(open())
})

self.addEventListener('pushsubscriptionchange', (event) => {
  const renew = async () => {
    // Only the app can tell the API, since that takes the session: at once if it is open, else when it starts next.
    if (!event.newSubscription && event.oldSubscription) await self.registration.pushManager.subscribe(event.oldSubscription.options).catch(() => undefined)
    for (const client of await windows()) client.postMessage({ type: 'push-changed' })
  }
  event.waitUntil(renew())
})
`
}
