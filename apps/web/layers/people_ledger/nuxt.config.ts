// Money between people (WP-203): who owes whom at /app/people, what is lent and borrowed at /app/people/lend.
export default defineNuxtConfig({
  i18n: {
    locales: [
      { code: 'ar', language: 'ar', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
  },
})
