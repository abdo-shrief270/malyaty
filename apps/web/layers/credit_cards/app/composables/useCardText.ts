/** Days, months and amounts as the pages of a card say them. A year is said only when it is another one. */
export function useCardText() {
  const { t, locale } = useI18n()
  const { today } = useExchangeRates()
  const { money, counted } = useWorkText()

  const format = (date: string, options: Intl.DateTimeFormatOptions): string =>
    new Intl.DateTimeFormat(intlLocale(locale.value), {
      ...options,
      ...(date.slice(0, 4) === today.value.slice(0, 4) ? {} : { year: 'numeric' }),
      numberingSystem: 'latn',
      calendar: 'gregory',
      timeZone: 'UTC',
    }).format(new Date(`${date}T00:00:00Z`))

  /** `25 January`, for the large line. */
  const longDay = (date: string): string => format(date, { day: 'numeric', month: 'long' })
  /** `25 Jan`; Arabic has no short names of months. */
  const shortDay = (date: string): string => format(date, { day: 'numeric', month: locale.value.startsWith('ar') ? 'long' : 'short' })
  const monthOf = (date: string): string => format(date, { month: 'long' })

  /** `in 13 days`, `today`, `3 days late` */
  const daysLeft = (days: number): string => (days === 0 ? t('cards.pay.today') : counted(days < 0 ? 'cards.pay.late' : 'cards.pay.in', Math.abs(days)))

  return { money, counted, longDay, shortDay, monthOf, daysLeft }
}
