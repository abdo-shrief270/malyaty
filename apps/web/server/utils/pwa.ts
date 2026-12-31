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
 * The service worker. It does one thing: when a page cannot be loaded it answers with the offline page, which it
 * carries inside itself. It keeps nothing on the device, neither pages nor answers of the API: this app shows people's
 * money, and what is on a phone outlives signing out. Every other request passes it by.
 */
export function serviceWorker(): string {
  return `const pages = ${JSON.stringify({ ar: offlinePage('ar'), en: offlinePage('en') })}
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
`
}
