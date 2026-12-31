import type { WorkInvoice } from '../types/projects'

/** Hours, days and invoice numbers in words, the same on every page about work. */
export function useWorkText() {
  const { t, te, locale } = useI18n()
  const { today } = useExchangeRates()

  /** Arabic counts one, two, 3 to 10 and 11 and more each its own way. */
  function counted(key: string, count: number, values: Record<string, string> = {}): string {
    const form = new Intl.PluralRules(locale.value).select(count)
    return t(`${key}.${te(`${key}.${form}`) ? form : 'other'}`, { ...values, count: formatCount(count, locale.value) })
  }

  /** `3 h 30 min`, `3 h`, `45 min`. */
  function duration(minutes: number): string {
    const [hours, rest] = [Math.floor(minutes / 60), minutes % 60]
    const words = [...(hours || !rest ? [t('work.hours', { count: formatCount(hours, locale.value) })] : []), ...(rest ? [t('work.minutes', { count: String(rest) })] : [])]
    return words.join(' ')
  }

  /** Whole hours, for where the minutes say nothing: `38 h`. */
  const roughly = (minutes: number): string => (minutes < 600 ? duration(minutes) : t('work.hours', { count: formatCount(Math.round(minutes / 60), locale.value) }))

  function day(date: string): string {
    if (date === today.value) return t('work.today')
    return date === addDays(today.value, -1) ? t('work.yesterday') : formatDate(date, locale.value)
  }

  const invoiceName = (invoice: Pick<WorkInvoice, 'number'>): string => (invoice.number ? isolate(invoice.number) : t('work.draft_invoice'))

  /** An amount inside a sentence. */
  const money = ({ amount, currency }: { amount: number; currency: string }): string => isolate(formatMoney(amount, currency, locale.value))

  return { counted, duration, roughly, day, invoiceName, money }
}
