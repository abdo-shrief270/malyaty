import type { Currency, ExchangeRate } from '#layers/currency/app/types/currency'
import list from './currencies.json' with { type: 'json' }

// Every currency of the API, with its names in both languages: taken from Modules/Currency/database/data.
export const currenciesIn = (language: string): Currency[] =>
  (list as [string, number, string, string, string, string][]).map(([code, minor_unit, name, nameAr, symbol, symbolAr]) =>
    language.startsWith('ar') ? { code, name: nameAr, symbol: symbolAr, minor_unit } : { code, name, symbol, minor_unit },
  )

/** A Tuesday. */
export const today = '2026-12-22'

/** One US dollar in each currency, as the feed has it. The other currencies of the list have no rate. */
export const perDollar: Record<string, string> = {
  USD: '1', EGP: '54.23', EUR: '0.8512', GBP: '0.7431', SAR: '3.75', AED: '3.6725', KWD: '0.3071', QAR: '3.64', BHD: '0.376', OMR: '0.3845',
  JOD: '0.709', LBP: '89500', SYP: '11020', IQD: '1310', YER: '238.4', LYD: '5.43', TND: '2.913', DZD: '129.7', MAD: '9.142', SDG: '601.5',
  TRY: '42.71', ILS: '3.271', CHF: '0.7982', CNY: '7.061', JPY: '156.32', AUD: '1.5061', CAD: '1.3764', INR: '90.18', IRR: '1400000', KRW: '1472.5',
  NGN: '1451.2', PKR: '280.3', RUB: '80.14', SEK: '9.271', ZAR: '16.84',
}

export const rate = (changes: Partial<ExchangeRate> = {}): ExchangeRate => ({
  base: 'USD',
  quote: 'EGP',
  rate: '54.23000000',
  rate_on: today,
  source: 'feed',
  provider: 'frankfurter',
  derived: false,
  ...changes,
})
