import type { Money } from '~/types/api'
import type { HijriDate, ZakatCalculation, ZakatGroup, ZakatPayment } from '../types/zakat'
import type { HijriDay } from '../utils/hijri'

/** The words of zakat: days of both calendars, and what is counted. */
export function useZakatText() {
  const { t } = useI18n()
  const { money, weight, day } = useHoldingText()

  /** `1 Ramadan 1448`, in the language of the page. */
  const hijri = ({ day: date, month, year }: HijriDay): string => t('zakat.hijri.date', { day: date, month: t(`zakat.hijri.months.${month}`), year })
  /** The day it is due, by the calendar somebody goes by. */
  const both = (on: string, { calendar, hijri: date }: { calendar: string; hijri: HijriDate | null }): string => (calendar === 'hijri' && date ? t('zakat.hijri.both', { hijri: hijri(date), date: day(on) }) : day(on))

  function groupName({ kind, count, items }: ZakatGroup): string {
    if (kind === 'accounts') return t('worth.accounts')
    if (kind === 'receivables') return t('zakat.receivables')
    const grams = kind === 'gold' && items?.length === 1 ? items[0]!.grams : null
    return grams ? t('zakat.gold', { weight: weight(grams) }) : t(kind !== 'gold' && count === 1 ? `worth.types.${kind}` : `worth.types_many.${kind}`)
  }
  /** What is taken off, as one line. */
  function taken(groups: ZakatGroup[]): Money | null {
    const first = groups[0]
    return first ? { ...first.amount, amount: -groups.reduce((sum, group) => sum + group.amount.amount, 0) } : null
  }

  /** What the zakat of a year before is called. */
  const yearOf = ({ calendar, due_on: on, due_on_hijri: date }: ZakatCalculation): string => (calendar === 'hijri' ? String(date.year) : on.slice(0, 4))
  const paidText = (payment: ZakatPayment): string => t(payment.counts ? 'zakat.before.paid' : 'zakat.before.waits', { date: day(payment.paid_on) })

  return { money, day, hijri, both, groupName, taken, yearOf, paidText }
}
