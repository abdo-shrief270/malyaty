import type { AssetLog, AssetReminder, AssetReminderState } from '../types/cost-centers'

/** The words about cars and other things with running costs, the same on every screen. */
export function useAssetText() {
  const { t, te, locale } = useI18n()
  const { money, counted } = useWorkText()

  const day = (date: string): string => formatDate(date, locale.value)
  const number = (value: number): string => formatCount(value, locale.value)
  const km = (value: number): string => t('cost_centers.km', { count: number(value) })

  /** `42 litres`, `41.5 litres`. Arabic counts them each its own way. */
  function litres(value: string): string {
    const form = new Intl.PluralRules(locale.value).select(Number(value))
    return t(`cost_centers.litres.${te(`cost_centers.litres.${form}`) ? form : 'other'}`, { count: formatDecimal(value, 'all') })
  }

  /** `3 Mar 2027`, `at 92,000 km`, or both. */
  function dueText({ due_on: date, due_odometer: odometer }: Pick<AssetReminder, 'due_on' | 'due_odometer'>): string {
    const at = odometer === null ? '' : t('cost_centers.reminder.at', { distance: km(odometer) })
    if (!date || !at) return date ? day(date) : at
    return t('cost_centers.reminder.either', { date: day(date), distance: at })
  }

  /** `in 1,250 km`, `in 50 days`, `5 days late`. Empty when nobody knows how far it is, and when it is done. */
  function leftText(reminder: AssetReminder): string {
    if (reminder.state === 'snoozed') return t('cost_centers.reminder.snoozed', { date: day(reminder.snoozed_until ?? '') })
    const nearer = nearerOf(reminder)
    if (!nearer) return ''
    const { by, left } = nearer
    if (by === 'distance') {
      if (left === 0) return t('cost_centers.reminder.reached')
      return t(left > 0 ? 'cost_centers.reminder.in_distance' : 'cost_centers.reminder.distance_late', { distance: km(Math.abs(left)) })
    }
    if (left === 0 || left === 1) return t(left ? 'cost_centers.reminder.tomorrow' : 'cost_centers.reminder.today')
    return counted(left > 0 ? 'cost_centers.reminder.in_days' : 'cost_centers.reminder.days_late', Math.abs(left))
  }

  const isMarked = (reminder: AssetReminder): boolean => (['due', 'late'] as AssetReminderState[]).includes(reminder.state) || (reminder.state === 'coming' && !!nearerOf(reminder)?.isSoon)

  /** `every 12 months`, `every 10,000 km`, or both. */
  function repeatText({ repeat_months: months, repeat_distance: distance }: Pick<AssetReminder, 'repeat_months' | 'repeat_distance'>): string {
    return [months && counted('cost_centers.reminder.every_months', months), distance && t('cost_centers.reminder.every_distance', { distance: km(distance) })].filter(Boolean).join(' · ')
  }

  const logTitle = (log: AssetLog): string => (log.fuel_liters ? litres(log.fuel_liters) : t('cost_centers.odometer'))
  const logCaption = (log: AssetLog): string => [day(log.logged_on), log.odometer !== null && km(log.odometer)].filter(Boolean).join(' · ')

  /** Why an odometer was refused, when it does not fit that of another day. */
  function odometerProblem(cause: unknown, typed: number | null): string | null {
    const neighbour = odometerNeighbour(cause)
    if (!neighbour || typed === null) return null
    return t(typed < neighbour.odometer ? 'cost_centers.log.below' : 'cost_centers.log.above', { distance: km(neighbour.odometer), date: day(neighbour.logged_on) })
  }

  return { money, day, number, km, litres, dueText, leftText, isMarked, repeatText, logTitle, logCaption, odometerProblem }
}
