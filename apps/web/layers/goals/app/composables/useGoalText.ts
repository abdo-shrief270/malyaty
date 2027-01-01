import type { Goal } from '../types/goals'

/** The words of a goal, the same in the list, on its page and on the home page. */
export function useGoalText() {
  const { t, locale } = useI18n()
  const { today } = useExchangeRates()
  const { money } = useWorkText()

  const day = (date: string): string => formatDate(date, locale.value)
  const isReached = (goal: Goal): boolean => goal.missing.amount === 0
  const hasPassed = (goal: Goal): boolean => !!goal.target_on && goal.target_on < today.value

  const byDay = ({ target_on: date }: Goal): string => (date ? t('goals.by', { date: day(date) }) : t('goals.no_day'))

  /** What it takes from here. */
  function hint(goal: Goal): string {
    if (isReached(goal)) return t('goals.reached')
    if (hasPassed(goal)) return t('goals.hint.passed', { amount: money(goal.missing) })
    if (!goal.suggested_monthly) return t('goals.hint.missing', { amount: money(goal.missing) })
    return t(goal.months_left ? 'goals.hint.monthly' : 'goals.hint.this_month', { amount: money(goal.suggested_monthly) })
  }

  /**
   * `of EGP 24,000, by 31 May 2027`. The day and no count of months: what each month takes counts this one too, so beside it
   * "5 months to go" would not add up.
   */
  function about(goal: Goal): string {
    const target = money(goal.target)
    if (isReached(goal) || !goal.target_on) return t('goals.of', { amount: target })
    if (hasPassed(goal)) return t('goals.about.passed', { amount: target, date: day(goal.target_on) })
    return t('goals.about.by', { amount: target, date: day(goal.target_on) })
  }

  /** The name of its month, with the year when that is another. */
  const monthOf = (date: string): string =>
    new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'long', ...(date.slice(0, 4) === today.value.slice(0, 4) ? {} : { year: 'numeric' }), numberingSystem: 'latn', calendar: 'gregory', timeZone: 'UTC' }).format(new Date(`${date}T00:00:00Z`))

  return { money, day, isReached, hasPassed, byDay, hint, about, monthOf }
}
