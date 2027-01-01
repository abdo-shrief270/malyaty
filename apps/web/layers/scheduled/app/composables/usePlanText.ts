import type { ScheduledItem } from '../types/scheduled'

/** The words of something paid in parts, the same in the list, on its page and in the form that changes it. */
export function usePlanText() {
  const { t, locale } = useI18n()
  const { money } = useWorkText()
  const { rhythm } = useScheduleText()

  const day = (date: string): string => formatDate(date, locale.value)
  /** Which words fit: `loan_out` was borrowed, `loan_in` was lent. */
  const sort = ({ kind, direction }: Pick<ScheduledItem, 'kind' | 'direction'>): string => (kind === 'loan' ? (direction === 'inflow' ? 'loan_in' : 'loan_out') : kind === 'gameya' ? 'gameya' : 'parts')

  /** `3 of 12 paid` */
  const progress = (item: ScheduledItem): string => (item.plan ? t(`scheduled.plan.progress.${item.direction}`, { paid: item.plan.paid, count: item.plan.count }) : '')
  /** `EGP 18,000 left` */
  const left = (item: ScheduledItem): string => (item.plan ? t('scheduled.plan.left', { amount: money(item.plan.left) }) : '')
  const turn = (item: ScheduledItem): string => (item.plan?.gameya?.turn_on ? t('scheduled.plan.turn_on', { date: day(item.plan.gameya.turn_on) }) : '')

  /** The terms it has, as facts with their labels. */
  function terms(item: ScheduledItem): { key: string; text: string }[] {
    const { plan } = item
    if (!plan) return []
    return [
      { key: 'each', text: money(item.amount) },
      { key: 'count', text: t('scheduled.plan.counted', { count: plan.count, rhythm: rhythm(item.schedule) }) },
      { key: `total_${sort(item)}`, text: money(plan.total) },
      ...(plan.loan ? [{ key: 'rate', text: t('scheduled.plan.rate_of', { rate: plan.loan.annual_rate, method: t(`scheduled.plan.methods.${plan.loan.method}.title`) }) }] : []),
      ...(plan.fee ? [{ key: 'fee', text: money(plan.fee) }] : []),
      ...(plan.gameya ? [{ key: 'turn', text: [t('scheduled.plan.turn_of', { turn: plan.gameya.turn, count: plan.count }), ...(plan.gameya.turn_on ? [day(plan.gameya.turn_on)] : [])].join(' · ') }, { key: 'payout', text: money(plan.gameya.payout) }] : []),
    ]
  }

  return { money, day, sort, progress, left, turn, terms }
}
