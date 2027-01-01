import type { RouteLocationRaw } from 'vue-router'
import type { BudgetUsage } from '../types/budgets'
import type { BudgetStanding } from '../utils/budget-usage'

/** The words of a budget, the same on its page and on the home page. */
export function useBudgetText() {
  const { t, locale } = useI18n()
  const { money, counted } = useWorkText()

  const monthName = (month: string): string => budgetMonthName(month, locale.value)

  /** `EGP 150 left`, `EGP 220 over`, `All used`. */
  function leftText(usage: BudgetUsage, standing: BudgetStanding): string {
    if (standing === 'over') return t('budgets.over', { amount: money(positive(usage.left)) })
    return standing === 'used' ? t('budgets.all_used') : t('budgets.left', { amount: money(usage.left) })
  }
  const positive = <T extends { amount: number }>(value: T): T => ({ ...value, amount: Math.abs(value.amount) })

  return { money, counted, monthName, leftText, positive }
}

/** The address of the transactions a number is made of: what is recorded, in these days. Undefined for who may not see them. */
export function useBudgetLinks() {
  const localePath = useLocalePath()
  const { can } = useCapabilities()

  function spent(what: { category: string | null } | { project: string } | { costCenter: string }, days: { from: string; to: string }): string | undefined {
    if (!can('transactions.view')) return undefined
    const which = 'project' in what ? { project: what.project } : 'costCenter' in what ? { cost_center: what.costCenter } : what.category ? { category: what.category } : { uncategorised: 'true' }
    return localePath({ path: '/app/transactions', query: { type: 'expense', status: 'posted', ...which, ...days } } as RouteLocationRaw)
  }

  return { spent }
}
