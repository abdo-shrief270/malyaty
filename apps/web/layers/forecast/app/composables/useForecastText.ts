import type { ForecastLowest, SafeToSpend } from '../types/forecast'

/** What a salary is called. The API has the name of the next income, and not of what kind it is. */
const salary = /salary|payday|wage|راتب|مرتب/i

/** The words that the home page, the page Ahead and the calendar have together. */
export function useForecastText() {
  const { t, locale } = useI18n()
  const { today } = useExchangeRates()
  const { counted } = useWorkText()
  const labels = useLabels()

  const day = (date: string, length: 'short' | 'long' = 'short'): string => forecastDay(date, today.value, locale.value, length)
  const isPayday = (title: string | null): boolean => !!title && salary.test(title)

  /** "until payday on 28 January", "until Rent of the flat on 28 January", "until the end of the month". */
  function untilText({ until }: Pick<SafeToSpend, 'until'>): string {
    if (until.reason === 'month_end') return t('forecast.until.month_end')
    const key = isPayday(until.title) ? 'payday' : until.title ? 'named' : 'income'
    return t(`forecast.until.${key}`, { day: day(until.on, 'long'), title: isolate(until.title) })
  }

  /** "on 26 March, 2 days before your salary" */
  function lowestText({ on, next_income: next }: ForecastLowest): string {
    if (on === today.value) return t('forecast.lowest.today')
    if (!next) return t('forecast.lowest.on', { day: day(on, 'long') })
    const income = isPayday(next.title) ? t('forecast.your_salary') : next.title ? isolate(next.title) : t('forecast.next_income')
    return counted('forecast.lowest.before', daysBetween(on, next.on), { day: day(on, 'long'), income })
  }

  /** "15 Jan · in 3 days" */
  function dayAndWhen(date: string): string {
    const away = daysBetween(today.value, date)
    const when = away === 0 ? t('forecast.when.today') : away === 1 ? t('forecast.when.tomorrow') : away > 1 ? counted('forecast.when.in', away) : null
    return when ? `${day(date)} · ${when}` : day(date)
  }

  const missingText = (currencies: string[]): string => t('forecast.missing', { currencies: labels.list(currencies.map((code) => currencyInText(code, locale.value))) })

  return { day, isPayday, untilText, lowestText, dayAndWhen, missingText }
}
