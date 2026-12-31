// Categories and tags (WP-103): the page under /app/settings/categories, and the pickers other layers use in their
// forms (<CategoryPicker>, <TagPicker>, <CategoryIcon>).
export default defineNuxtConfig({
  i18n: {
    locales: [
      { code: 'ar', language: 'ar', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
  },
})
