import type { NuxtPage } from '@nuxt/schema'

// How many people come, how far they get and what they use (packages/contracts/openapi/analytics.yaml): the growth page of
// the super-admin panel, the parts of a user's page about it, and what the app itself tells, which screens were opened
// (app/plugins/screen-events.client.ts).

// The module of the API a layer is for, where the two have different names.
const moduleOfLayer: Record<string, string> = { currency: 'multi_currency' }
/** The home page is a page of the shell; the API has its widgets, and the use of it, in a module too. */
const HOME = 'dashboard'

/** Puts the module on the home page and on every page under /app that a feature layer brings, as `route.meta.featureModule`. */
function nameModules(pages: NuxtPage[]): void {
  for (const page of pages) {
    const layer = page.file?.match(/\/layers\/([^/]+)\/app\/pages\/app\//)?.[1]
    const module = layer ? (moduleOfLayer[layer] ?? layer) : page.file?.endsWith('/app/pages/app/index.vue') ? HOME : null
    if (module) page.meta = { ...page.meta, featureModule: module }
    nameModules(page.children ?? [])
  }
}

export default defineNuxtConfig({
  hooks: { 'pages:extend': nameModules },
  i18n: {
    locales: [
      { code: 'ar', language: 'ar', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
  },
})
