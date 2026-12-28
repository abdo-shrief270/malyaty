// Attachments (WP-105): no page and no navigation entry, only the parts that a record's own page and form use:
// <AttachmentsPanel>, <AttachmentPicker> and useAttachmentUploads(). Each file starts with how to use it.
export default defineNuxtConfig({
  i18n: {
    locales: [
      { code: 'ar', language: 'ar', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
  },
})
