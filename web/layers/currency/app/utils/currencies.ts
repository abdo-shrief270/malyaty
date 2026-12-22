import type { Currency } from '../types/currency'

// The order currencies are listed in, and finding one among 150.

// What people in the region hold, get paid in and travel with.
const usual = 'USD EUR GBP SAR AED KWD QAR BHD OMR EGP JOD LBP SYP IQD YER LYD TND DZD MAD SDG TRY ILS CHF CNY JPY'.split(' ')

export const isUsualCurrency = (code: string): boolean => usual.includes(code)

/** The workspace's own currency first, then the usual ones, then the others by code. */
export function orderCurrencies<T extends { code: string }>(currencies: T[], own?: string | null): T[] {
  const place = (code: string): number => (code === own ? -1 : isUsualCurrency(code) ? usual.indexOf(code) : usual.length)
  return [...currencies].sort((a, b) => place(a.code) - place(b.code) || (a.code < b.code ? -1 : 1))
}

const displayNames = new Map<string, Intl.DisplayNames>()

/** The browser's name of a currency, for one the API's list does not have (yet); the code when it has none either. */
export function browserCurrencyName(code: string, locale: string): string {
  let names = displayNames.get(locale)
  if (!names) displayNames.set(locale, (names = new Intl.DisplayNames([locale], { type: 'currency' })))
  try {
    return names.of(code) ?? code
  } catch {
    return code
  }
}

// "الدولار" finds "دولار أمريكي".
const lookupKey = (text: string): string => searchKey(text).replace(/(^|\s)ال(?=\S{2})/g, '$1')

// What people call it and the browser does not.
const alsoCalled: Record<string, string> = { LBP: 'ليرة لبنانية' }

/** How well one word fits: 0 is the code itself, null not at all. */
function fit(word: string, currency: Currency): number | null {
  const code = currency.code.toLowerCase()
  if (code === word || searchKey(currency.symbol) === word) return 0
  if (code.startsWith(word)) return 1
  // Both languages, whichever the page is in: the API's list has one of them.
  const names = [currency.name, browserCurrencyName(currency.code, 'ar'), browserCurrencyName(currency.code, 'en'), alsoCalled[currency.code] ?? ''].map(lookupKey)
  if (names.some((name) => name.startsWith(word) || name.includes(` ${word}`))) return 2
  return names.some((name) => name.includes(word)) ? 3 : null
}

/** The currencies that have every word of the query in their code or name, the best matches first. */
export function searchCurrencies<T extends Currency>(currencies: T[], query: string): T[] {
  const words = lookupKey(query).split(' ').filter(Boolean)
  if (!words.length) return currencies
  return currencies
    .flatMap((currency) => {
      const fits = words.map((word) => fit(word, currency))
      return fits.includes(null) ? [] : [{ currency, rank: Math.max(...(fits as number[])) }]
    })
    .sort((a, b) => a.rank - b.rank)
    .map(({ currency }) => currency)
}

/** The short name of a currency for the middle of a sentence. In Arabic it is kept in one piece ("US$", not "$US"). */
export function currencyInText(code: string, locale: string): string {
  const label = currencyLabel(code, locale)
  return locale.startsWith('ar') ? `\u2068${label}\u2069` : label
}
