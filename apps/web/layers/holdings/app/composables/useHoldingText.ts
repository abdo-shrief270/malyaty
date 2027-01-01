import type { Money } from '~/types/api'
import type { Holding, HoldingPayout, HoldingType, NetWorthChange, OwedLine, OwnedLine } from '../types/holdings'

/** The words of what somebody owns, the same in every list, on its page and on the home page. */
export function useHoldingText() {
  const { t, te, locale } = useI18n()
  const { today } = useExchangeRates()
  const { money, counted } = useWorkText()
  const isAlone = useIsAlone()
  const labels = useLabels()

  const day = (date: string): string => formatDate(date, locale.value)
  const typeName = (type: HoldingType): string => t(`worth.types.${type}`)
  /** `Oct 2026`, `أكتوبر 2026`. */
  const monthOf = (date: string, withYear = true): string =>
    new Intl.DateTimeFormat(intlLocale(locale.value), { month: locale.value.startsWith('ar') ? 'long' : 'short', ...(withYear ? { year: 'numeric' } : {}), numberingSystem: 'latn', calendar: 'gregory', timeZone: 'UTC' }).format(new Date(`${date}T00:00:00Z`))

  /** `12.5 g`; Arabic counts grams each their own way. */
  function weight(grams: string): string {
    const form = new Intl.PluralRules(locale.value).select(Number(grams))
    return t(`worth.grams.${te(`worth.grams.${form}`) ? form : 'other'}`, { count: formatDecimal(grams, 'all') })
  }

  const isOfToday = (date: string | null): boolean => !!date && date >= today.value

  /** What a gram costs, and of which day when that is not today. */
  const perGram = (price: Money, on: string | null): string => (isOfToday(on) || !on ? t('worth.gram.today', { price: money(price) }) : t('worth.gram.older', { price: money(price), date: day(on) }))

  /** `12.5 g at EGP 6,200 a gram for 21 karat`, and the day of the price when that is not today. */
  const reckoned = (grams: string, karat: number, price: Money, on: string | null): string =>
    t(`worth.gram.${isOfToday(on) || !on ? 'reckoned' : 'reckoned_older'}`, { weight: weight(grams), price: money(price), karat, date: on ? day(on) : '' })

  const pays = (payout: Pick<HoldingPayout, 'frequency' | 'amount'>): string | null => (payout.amount ? t(`worth.pays.${payout.frequency}`, { amount: money(payout.amount) }) : null)

  /** Where its worth comes from: an estimate, what was paid, or the price of gold. */
  function basis({ type, worth }: Pick<Holding, 'type' | 'worth'>): string {
    if (worth.basis === 'price') return worth.price_per_gram ? perGram(worth.price_per_gram, worth.on) : t('worth.gram.unknown')
    const key = worth.basis === 'estimate' ? (isAlone.value ? 'estimate_own' : 'estimate') : isSavingsHolding(type) ? 'put' : 'purchase'
    return worth.on ? t(`worth.basis.${key}`, { month: monthOf(worth.on) }) : t(`worth.basis.${key}_undated`)
  }

  /** One line under its name. */
  function about(holding: Holding): string {
    if (holding.is_archived) return holding.ended_on ? t('worth.ended_on', { date: day(holding.ended_on) }) : t('worth.ended')
    if (holding.grams && holding.karat) return labelsOf([t('worth.gold', { weight: weight(holding.grams), karat: holding.karat }), basis(holding)])
    if (isSavingsHolding(holding.type)) {
      if (isOver(holding)) return t('worth.over', { date: day(holding.matures_on!) })
      const paid = holding.payout ? pays(holding.payout) : null
      if (paid && holding.payout!.frequency !== 'at_end') return holding.matures_on ? t('worth.until_year', { pays: paid, year: holding.matures_on.slice(0, 4) }) : paid
      const until = holding.matures_on ? t('worth.until', { date: day(holding.matures_on) }) : null
      return labelsOf([paid, until]) || basis(holding)
    }
    return basis(holding)
  }
  /** Its last day has passed, and nobody said yet what became of it. */
  const isOver = (holding: Holding): boolean => !holding.is_archived && !!holding.matures_on && holding.matures_on < today.value
  /** Gold that is not counted, by name. */
  const goldNames = (gold: { name: string }[]): string => labels.list(gold.map(({ name }) => isolate(name)))
  const labelsOf = (parts: (string | null)[]): string => parts.filter(Boolean).join(t('worth.comma'))

  function ownedName(line: OwnedLine): string {
    return line.holding ? line.holding.name : line.kind === 'accounts' ? t('worth.accounts') : t(`worth.types_many.${line.kind}`)
  }
  function ownedAbout(line: OwnedLine): string {
    if (line.holding) return about(line.holding)
    return counted(line.kind === 'accounts' ? 'worth.account_count' : 'worth.thing_count', line.count)
  }

  const owedName = (line: OwedLine): string => line.name ?? counted('worth.more_dues', line.count)
  function owedAbout(line: OwedLine): string {
    const words = [
      // "Loan from Hany" says it already.
      line.person && !line.name?.includes(line.person) ? isolate(line.person) : null,
      line.payments_left === null ? null : counted('worth.payments_left', line.payments_left),
      line.due_on ? t(`worth.${line.due_on < today.value ? 'was_due' : line.kind === 'due' ? 'by' : 'due'}`, { date: day(line.due_on) }) : null,
    ]
    return labelsOf(words) || (line.kind === 'account' ? t(line.account_type === 'credit_card' ? 'worth.on_card' : 'worth.below_zero') : line.kind === 'more' ? t('worth.smaller') : t('worth.no_day'))
  }

  /** `EGP 31,200 more than a year ago` */
  function changed(change: NetWorthChange | null): string | null {
    if (!change) return null
    const { amount, currency } = change.amount
    return t(`worth.change.${amount > 0 ? 'more' : amount < 0 ? 'less' : 'same'}`, { amount: money({ amount: Math.abs(amount), currency }) })
  }

  return { money, counted, day, monthOf, typeName, weight, perGram, reckoned, pays, basis, about, ownedName, ownedAbout, owedName, owedAbout, changed, isOfToday, isOver, goldNames }
}
