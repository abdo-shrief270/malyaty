import tailwindcss from '@tailwindcss/vite'
import { withContentSecurityPolicy } from './scripts/content-security-policy'

// One Nuxt app (CLAUDE.md): marketing pages at /, the product under /app, the super-admin panel under /admin.
// `pnpm build` writes static files: the marketing pages are pre-rendered in both languages; everything that needs
// the session (/app, /auth, /invites, /admin) is a client-only app that talks to the Laravel API.
// Feature modules are Nuxt layers in ./layers/<module>, registered automatically.

// Areas that depend on who is signed in: never rendered on the server, in either language.
const clientOnly = Object.fromEntries(
  ['/app', '/auth', '/invites', '/admin'].flatMap((path) => [
    [path, { ssr: false }],
    [`${path}/**`, { ssr: false }],
    [`/en${path}`, { ssr: false }],
    [`/en${path}/**`, { ssr: false }],
  ]),
)

export default defineNuxtConfig({
  compatibilityDate: '2026-12-01',
  devtools: { enabled: false },
  modules: ['@nuxtjs/i18n', '@nuxt/eslint'],
  css: ['~/assets/css/main.css'],
  app: {
    head: {
      // Browser tab and home-screen icons, exported from docs/design/logo (docs/06-design-system.md section 9).
      link: [
        { rel: 'icon', href: '/favicon.ico', sizes: '32x32' },
        { rel: 'icon', href: '/favicon.svg', type: 'image/svg+xml' },
        { rel: 'apple-touch-icon', href: '/apple-touch-icon.png' },
      ],
    },
  },
  vite: { plugins: [tailwindcss()] },
  runtimeConfig: {
    public: {
      // Base URL of the Laravel API, e.g. https://api.example.com (NUXT_PUBLIC_API_BASE).
      apiBase: '',
      // Public URL of this site (NUXT_PUBLIC_SITE_URL).
      siteUrl: '',
    },
  },
  routeRules: clientOnly,
  nitro: {
    // The manifests and the service worker (server/routes) make the app installable on a phone.
    prerender: { routes: ['/', '/en', '/manifest.webmanifest', '/en/manifest.webmanifest', '/sw.js'], crawlLinks: true },
    hooks: {
      'prerender:generate'(route) {
        if (route.contents && route.fileName?.endsWith('.html')) {
          route.contents = withContentSecurityPolicy(route.contents, process.env.NUXT_PUBLIC_API_BASE || '')
        }
      },
    },
  },
  i18n: {
    // Arabic is the default language and has no URL prefix; English lives under /en.
    defaultLocale: 'ar',
    strategy: 'prefix_except_default',
    detectBrowserLanguage: false,
    // Canonical and alternate-language links need the public address; set at build time.
    baseUrl: process.env.NUXT_PUBLIC_SITE_URL || 'http://localhost:3000',
    locales: [
      { code: 'ar', language: 'ar', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
  },
  typescript: {
    strict: true,
    // Fail the type check when a template uses a component that does not exist.
    tsConfig: { vueCompilerOptions: { checkUnknownComponents: true } },
  },
})
