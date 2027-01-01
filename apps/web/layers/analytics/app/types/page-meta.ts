declare module '#app' {
  interface PageMeta {
    /** The feature module the page belongs to, from the layer it is in (nuxt.config.ts of `layers/analytics`). */
    featureModule?: string
  }
}

export {}
