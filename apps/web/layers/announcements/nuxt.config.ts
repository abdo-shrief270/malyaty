// The line at the top of the app (packages/contracts/openapi/announcements.yaml), and the page of the panel where it is written.
export default defineNuxtConfig({
  i18n: {
    locales: [
      { code: 'ar', language: 'ar', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
  },
})
