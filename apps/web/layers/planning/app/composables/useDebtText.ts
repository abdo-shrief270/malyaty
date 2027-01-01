import type { DebtPlan, DebtRecord, PlannedDebt } from '../types/debts'

/** So near that the name of the month alone says which one is meant. */
const NEAR = 11

/** The words of the debt plan. */
export function useDebtText(plan: () => DebtPlan) {
  const { t, locale } = useI18n()
  const localePath = useLocalePath()
  const { can } = useCapabilities()
  const { money } = useWorkText()

  function monthName(month: string, withYear = debtMonths(plan().starts_on, month) > NEAR): string {
    return new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'long', ...(withYear ? { year: 'numeric' } : {}), numberingSystem: 'latn', calendar: 'gregory', timeZone: 'UTC' }).format(new Date(`${month}-01T00:00:00Z`))
  }

  function debtName({ kind, name, contact_name: contact }: PlannedDebt): string {
    // "Loan from Hany" says it already.
    if (!contact || name.includes(contact)) return isolate(name)
    return kind === 'borrowed' ? t('debts.loan_from', { name: isolate(contact) }) : t('debts.owed_to', { title: isolate(name), name: isolate(contact) })
  }
  /** A card of which nobody knows what it costs. */
  const isWithoutTerms = ({ kind, rate }: PlannedDebt): boolean => kind === 'card' && !rate
  /** `Gold card, 3% a month` */
  function withRate(debt: PlannedDebt): string {
    if (isWithoutTerms(debt)) return t('debts.rate.unknown', { name: debtName(debt) })
    return debt.rate && Number(debt.rate.percent) > 0 ? t(`debts.rate.${debt.rate.per}`, { name: debtName(debt), percent: debt.rate.percent }) : debtName(debt)
  }

  const endText = (debt: PlannedDebt): string => (debt.ends_on ? t('debts.done_in', { month: monthName(debt.ends_on) }) : t(`debts.problem.${debt.problem ?? 'never_ends'}`))

  /** What the debt that gets the extra money first has of it. */
  function extraText(): string | null {
    const { extra, debts } = plan()
    const first = debts[0]
    if (!extra.amount || !first?.ends_on) return null
    // One card is "your card", as somebody would say it.
    const isTheCard = first.kind === 'card' && debts.filter(({ kind }) => kind === 'card').length === 1
    return t(isTheCard ? 'debts.with_extra_card' : 'debts.with_extra', { extra: money(extra), name: debtName(first), month: monthName(first.ends_on) })
  }

  /** What to do about a debt without an end or without terms. */
  function adviceOf(debt: PlannedDebt): string {
    return t(isWithoutTerms(debt) ? 'debts.advice.card' : debt.problem === 'no_payment' ? 'debts.advice.no_payment' : 'debts.advice.never_ends', { name: debtName(debt) })
  }

  /** Where the debt is, for who may see that page. */
  function debtPath({ type, id }: DebtRecord): string | null {
    const [permission, path] = { credit_card: ['credit_cards.view', 'cards'], scheduled_item: ['scheduled.view', 'scheduled'], due: ['dues.view', 'dues'] }[type] as [string, string]
    if (can(permission)) return localePath(`/app/${path}/${id}`)
    // A card is an account while nobody uses the cards.
    return type === 'credit_card' && can('accounts.view') ? localePath(`/app/accounts/${id}`) : null
  }

  return { money, monthName, debtName, withRate, endText, extraText, adviceOf, isWithoutTerms, debtPath }
}
