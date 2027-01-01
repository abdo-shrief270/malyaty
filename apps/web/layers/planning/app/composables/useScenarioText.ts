import type { Scenario, ScenarioAdjustment, ScenarioOutcome } from '../types/planning'

/** Sentences about what somebody tries. */
export function useScenarioText() {
  const { t, locale } = useI18n()
  const { money } = useWorkText()
  const { day } = useForecastText()
  const { today } = useExchangeRates()

  /** `February`, with its year when that is another one. */
  function monthText(month: string): string {
    return new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'long', ...(month.slice(0, 4) === today.value.slice(0, 4) ? {} : { year: 'numeric' }), numberingSystem: 'latn', calendar: 'gregory', timeZone: 'UTC' }).format(new Date(`${month}-01T00:00:00Z`))
  }

  /** What it would do to the lowest balance, without a minus that stands alone. */
  function outcomeText({ lowest, difference }: Pick<ScenarioOutcome, 'lowest' | 'difference'>): string {
    const { amount, currency } = lowest.balance
    if (amount < 0) return t('planning.outcome.short', { amount: money({ amount: -amount, currency }), day: day(lowest.on, 'long') })
    const key = difference.lowest.amount < 0 ? 'falls' : difference.lowest.amount > 0 ? 'better' : difference.end.amount === 0 ? 'nothing' : 'same'
    return t(`planning.outcome.${key}`, { amount: money(lowest.balance) })
  }

  const ignoredText = ({ ignored }: Pick<ScenarioOutcome, 'ignored'>): string[] => [...new Set(ignored.map(({ reason }) => t(`planning.ignored.${reason}`)))]

  function adjustmentText(adjustment: ScenarioAdjustment, items: Scenario['items']): string {
    const itemName = (id: string): string => isolate(items.find((item) => item.id === id)?.title) || t('planning.missing_item')
    switch (adjustment.type) {
      case 'purchase': return t('planning.changes.purchase', { title: isolate(adjustment.title) || t('planning.something'), amount: money(adjustment.amount), day: day(adjustment.on) })
      case 'monthly': return t(`planning.changes.monthly.${adjustment.direction}`, { title: isolate(adjustment.title) || t('planning.something'), amount: money(adjustment.amount), day: day(adjustment.on) })
      case 'change_item': return t('planning.changes.change_item', { title: itemName(adjustment.item_id), amount: money(adjustment.amount), month: monthText(adjustment.from) })
      case 'leave_out': return t('planning.changes.leave_out', { title: itemName(adjustment.item_id) })
    }
  }

  return { monthText, outcomeText, ignoredText, adjustmentText }
}
