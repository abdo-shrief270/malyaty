import type { Money } from '~/types/api'
import type { Days } from '../types/reports'
import type { ReportFilters } from './useReportFilters'

/** The sentences at the top of the reports: the number a person asks for, about the period on screen. */
export function useReportWords(of: Pick<ReportFilters, 'period' | 'today'>) {
  const { t, locale } = useI18n()

  /** The currency stays on the line of its number. */
  const money = ({ amount, currency }: Money): string => formatMoney(amount, currency, locale.value).replaceAll(' ', '\u00A0')
  const days = (period: Days): string => formatDays(period, locale.value)
  const day = (value: string): string => formatDate(value, locale.value)

  /** "this month", "from 3 Dec 2026 to 9 Dec 2026" */
  function during(period: Days): string {
    if (of.period.value !== 'days') return t(`reports.during.${of.period.value}`)
    return period.from === period.to ? t('reports.during.day', { day: day(period.from) }) : t('reports.during.days', { from: day(period.from), to: day(period.to) })
  }

  /** "by this day last month": until today in a period that goes on, else the whole one before. Own days have no such name: the ones compared with. */
  function before(period: Days, { from, to }: Days): string {
    if (of.period.value === 'days') return from === to ? t('reports.before.day', { day: day(from) }) : t('reports.before.days', { from: day(from), to: day(to) })
    const goesOn = period.from <= of.today.value && of.today.value < period.to
    return t(`reports.before.${of.period.value}${goesOn && ['this-month', 'this-year', 'last-12-months'].includes(of.period.value) ? '_so_far' : ''}`)
  }

  /** "EGP 800 less than by this day last month"; null when there is nothing to compare with. */
  function compared(now: Money, then: Money, when: string): string | null {
    if (!then.amount) return null
    const difference = now.amount - then.amount
    if (!difference) return t('reports.compared.same', { when })
    return t(difference < 0 ? 'reports.compared.less' : 'reports.compared.more', { amount: money({ amount: Math.abs(difference), currency: now.currency }), when })
  }

  return { money, days, day, during, before, compared }
}
