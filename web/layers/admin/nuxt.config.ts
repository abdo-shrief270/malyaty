// The super-admin panel under /admin (WP-007), a layer of the web app. It has no plugin: a plugin would run in
// every visitor's browser, and nothing of the panel belongs in the normal app. Everything it needs is loaded with
// its layout (app/layouts/admin.vue) and its pages.
export default defineNuxtConfig({
  i18n: {
    locales: [
      { code: 'ar', language: 'ar', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
  },
})
