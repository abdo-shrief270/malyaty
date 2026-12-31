// Invoices to clients (WP-204): written, sent, paid, at /app/invoices, and what is on every one at /app/settings/invoices.
export default defineNuxtConfig({
  i18n: {
    locales: [
      { code: 'ar', language: 'ar', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
  },
})
