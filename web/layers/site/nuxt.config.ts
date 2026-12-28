// The public site (WP-608): the home page at /, and /privacy, /terms and /support, in Arabic and under /en.
// Pre-rendered to static files: nothing here may need a session or the API.
export default defineNuxtConfig({
  runtimeConfig: {
    public: {
      // Where people write to about their data and for help (NUXT_PUBLIC_CONTACT_EMAIL).
      contactEmail: '',
      // Who runs the service, as the privacy policy and the terms name them (NUXT_PUBLIC_OPERATOR_NAME).
      operatorName: '',
    },
  },
  nitro: {
    prerender: { routes: ['/robots.txt', '/sitemap.xml'] },
  },
  i18n: {
    locales: [
      { code: 'ar', language: 'ar', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
  },
})
