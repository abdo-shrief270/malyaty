import type { Money } from '~/types/api'
import type { Budget, BudgetCategory, BudgetUsage } from '#layers/budgets/app/types/budgets'
import type { Category } from '#layers/categories/app/types/categories'
import { categories, ids as categoryIds } from '../../../categories/tests/fixtures/categories'
import { ids as projectIds } from '../../../projects/tests/fixtures/projects'

// Sample answers of /packages/contracts/openapi/budgets.yaml, checked against it by tests/contract.test.ts.

const id = (n: number): string => `01jbud${String(n).padStart(20, '0')}`
const category = (n: number): string => `01jcab${String(n).padStart(20, '0')}`

export const ids = { food: categoryIds.food, groceries: category(1), eating: category(2), transport: category(3), school: category(4), clothes: category(5), bills: category(6), gifts: category(7), website: projectIds.website, menu: projectIds.menu, websiteLimit: id(1), menuLimit: id(2) }
export const budgetKeys = ['budgets.view', 'budgets.create', 'budgets.update', 'budgets.delete', 'budgets.manage']

export const month = '2026-12'
export const egp = (amount: number): Money => ({ amount, currency: 'EGP' })

const own = (at: number, categoryId: string, name: string, icon: string, group: Category['budget_group']): Category => ({ ...categories[0]!, id: categoryId, name, icon, color: '#1D55E8', budget_group: group, sort: 10 + at })
/** The categories of the screens that were agreed, after those every other test has. */
export const planned: Category[] = [
  own(1, ids.groceries, 'Weekly groceries', 'shopping-basket', 'needs'),
  own(2, ids.eating, 'Eating out', 'utensils', 'wants'),
  own(3, ids.transport, 'Transport', 'bus', 'needs'),
  own(4, ids.school, 'School', 'graduation-cap', 'needs'),
  own(5, ids.clothes, 'Clothes', 'shirt', 'wants'),
  own(6, ids.bills, 'Home bills', 'lightbulb', 'needs'),
  own(7, ids.gifts, 'Gifts', 'gift', null),
]
export const allCategories = [...categories.filter((item) => !['Eating out'].includes(item.name)), ...planned]

export const summaryOf = ({ id: own, name, icon, color, is_archived, parent_id }: Category): BudgetCategory => ({ id: own, name, icon, color, is_archived, parent_id })

/** What was spent in the month, by category. */
export const spent: Record<string, number> = { [ids.groceries]: 320_000, [ids.eating]: 185_000, [ids.transport]: 95_000, [ids.school]: 350_000, [ids.clothes]: 172_000, [ids.bills]: 110_000 }
export const lastMonth: Record<string, number> = { [ids.groceries]: 565_000, [ids.eating]: 230_000, [ids.transport]: 170_000, [ids.school]: 350_000, [ids.clothes]: 90_000, [ids.bills]: 215_000 }

const all = { update: true, delete: true }
export const limitId = (category: string): string => category.replace('01jc', '01jb')
export const limit = (own: string, amount: number, changes: Partial<Budget> = {}): Budget => ({
  id: limitId(own),
  scope_type: 'category',
  scope_id: own,
  category: summaryOf(allCategories.find((item) => item.id === own)!),
  period: 'monthly',
  amount: egp(amount),
  rollover: false,
  alert_thresholds: [80, 100],
  starts_on: '2026-10-01',
  ends_on: null,
  can: all,
  ...changes,
})
export const limits: Budget[] = [
  limit(ids.groceries, 600_000),
  limit(ids.eating, 200_000),
  limit(ids.transport, 180_000),
  limit(ids.school, 350_000),
  limit(ids.clothes, 150_000),
  limit(ids.bills, 240_000),
]
export const projectLimit = (own: string, projectId: string, amount: number, changes: Partial<Budget> = {}): Budget => ({ ...limit(ids.food, amount), id: own, scope_type: 'project', scope_id: projectId, category: null, ...changes })
export const projectLimits: Budget[] = [
  projectLimit(ids.websiteLimit, ids.website, 300_000),
  projectLimit(ids.menuLimit, ids.menu, 1_000_000, { period: 'total', starts_on: '2026-11-15', ends_on: '2027-02-28' }),
]

export function usage(amount: number, used: number, carried = 0): BudgetUsage {
  const all = amount + carried
  return { amount: egp(amount), carried_over: egp(carried), spent: egp(used), left: egp(all - used), percent: all > 0 ? Math.floor((used * 100) / all) : null }
}
