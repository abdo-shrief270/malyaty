// Currencies and exchange rates (WP-101): the page under /app/settings/exchange-rates, and what other layers use in
// their forms: <CurrencyPicker>, <MoneyInput>, useExchangeRate() and <ExchangeRateText>.
export default defineNuxtConfig({
  i18n: {
    locales: [
      { code: 'ar', language: 'ar', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
  },
})
