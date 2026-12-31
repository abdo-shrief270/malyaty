// Accounts (WP-102): the pages under /app/accounts, the dashboard widget `account_balances`, and what the forms of other
// layers use (<AccountPicker>, <AccountBalance>, useAccounts()).
export default defineNuxtConfig({
  i18n: {
    locales: [
      { code: 'ar', language: 'ar', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
  },
})
