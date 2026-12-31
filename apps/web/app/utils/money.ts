// Money for display (CLAUDE.md rule 3, docs/06-design-system.md section 5). Amounts are integers in minor units
// plus an ISO currency code; nothing here turns an amount into a float.

export interface MoneyParts {
  /** `-` or `+` or empty. */
  sign: string
  /** Grouped Western digits, with the decimals when they are shown: `4,250` or `1,250.50`. */
  number: string
  /** What stands for the currency in this language: `ج.م` in Arabic, the ISO code in English. */
  currency: string
  /** Arabic puts the currency after the number, English before it. */
  currencyFirst: boolean
}

export interface MoneyFormatOptions {
  /** `auto` leaves `.00` out; `always` keeps every decimal of the currency. */
  decimals?: 'auto' | 'always'
  /** Incoming amounts carry a `+` (the design system never lets colour carry the meaning alone). */
  plus?: boolean
  /** Overrides the exponent, for a currency list from the API (`currencies.minor_unit`). */
  exponent?: number
}

const exponents = new Map<string, number>()

/** Decimal places of a currency (EGP 2, KWD 3, JPY 0), from the browser's currency data. Unknown codes get 2. */
export function currencyExponent(currency: string): number {
  const code = currency.toUpperCase()
  const known = exponents.get(code)
  if (known !== undefined) return known
  let exponent = 2
  try {
    exponent = new Intl.NumberFormat('en', { style: 'currency', currency: code }).resolvedOptions().maximumFractionDigits ?? 2
  } catch {
    // Not a code the browser knows: keep the common case.
  }
  exponents.set(code, exponent)
  return exponent
}

/** Lets a currency list from the API (GET /currencies, `minor_unit`) take precedence over the browser's data. */
export function setCurrencyExponent(currency: string, exponent: number): void {
  exponents.set(currency.toUpperCase(), exponent)
}

/** The short Arabic name of a currency (`ج.م`); other languages show the ISO code. */
export function currencyLabel(currency: string, locale: string): string {
  const code = currency.toUpperCase()
  if (!locale.startsWith('ar')) return code
  try {
    const part = new Intl.NumberFormat('ar-EG', { style: 'currency', currency: code, currencyDisplay: 'symbol' })
      .formatToParts(0)
      .find((p) => p.type === 'currency')
    // Drop the direction marks and the closing dot the browser adds ("ج.م.‏").
    const label = part?.value.replace(/[\u200e\u200f\u061c]/g, '').replace(/\.$/, '')
    return label || code
  } catch {
    return code
  }
}

const grouping = new Intl.NumberFormat('en-US', { useGrouping: true, maximumFractionDigits: 0 })

/** Splits an amount in minor units into what the UI lays out. Integer arithmetic only. */
export function moneyParts(amount: number, currency: string, locale: string, options: MoneyFormatOptions = {}): MoneyParts {
  if (!Number.isSafeInteger(amount)) throw new TypeError('A money amount is an integer in minor units.')
  const exponent = options.exponent ?? currencyExponent(currency)
  const unit = 10 ** exponent
  const absolute = Math.abs(amount)
  const major = Math.trunc(absolute / unit)
  const minor = absolute % unit
  const showDecimals = exponent > 0 && (options.decimals === 'always' || minor !== 0)
  const number = grouping.format(major) + (showDecimals ? `.${String(minor).padStart(exponent, '0')}` : '')
  return {
    sign: amount < 0 ? '-' : options.plus && amount > 0 ? '+' : '',
    number,
    currency: currencyLabel(currency, locale),
    currencyFirst: !locale.startsWith('ar'),
  }
}

/** One string, for places that cannot lay the parts out (titles, aria labels): `EGP 4,250` or `4,250 ج.م`. */
export function formatMoney(amount: number, currency: string, locale: string, options: MoneyFormatOptions = {}): string {
  const parts = moneyParts(amount, currency, locale, options)
  const figure = `${parts.sign}${parts.number}`
  // "US$" is laid out left to right also inside an Arabic sentence, or it would read "$US".
  const label = /[A-Z]/i.test(parts.currency) ? `\u2066${parts.currency}\u2069` : parts.currency
  return parts.currencyFirst ? `${parts.currency} ${figure}` : `${figure} ${label}`
}
