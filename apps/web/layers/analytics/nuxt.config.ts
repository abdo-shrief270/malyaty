import type { NuxtPage } from '@nuxt/schema'

// How many people come, how far they get and what they use (packages/contracts/openapi/analytics.yaml): the growth page of
// the super-admin panel, the parts of a user's page about it, and what the app itself tells, which screens were opened
// (app/plugins/screen-events.client.ts).

// The module of the API a layer is for, where the two have different names.
const moduleOfLayer: Record<string, string> = { currency: 'multi_currency' }

/** Puts the module on every page under /app that a feature layer brings, as `route.meta.featureModule`. */
function nameModules(pages: NuxtPage[]): void {
  for (const page of pages) {
    const layer = page.file?.match(/\/layers\/([^/]+)\/app\/pages\/app\//)?.[1]
    if (layer) page.meta = { ...page.meta, featureModule: moduleOfLayer[layer] ?? layer }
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
