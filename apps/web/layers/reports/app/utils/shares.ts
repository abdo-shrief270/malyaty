const formats = new Map<string, Intl.NumberFormat>()

/** A share of the API (hundredths of a percent) as text: 3425 is `34.3%`. */
export function formatShare(share: number, locale: string): string {
  let format = formats.get(locale)
  if (!format) formats.set(locale, (format = new Intl.NumberFormat(intlLocale(locale), { style: 'percent', maximumFractionDigits: 1, numberingSystem: 'latn' })))
  return format.format(share / 10_000)
}

/** Below this it would be shown as 0%. */
export const isTinyShare = (share: number, amount: number): boolean => amount > 0 && share < 5
