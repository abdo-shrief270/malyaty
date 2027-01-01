import type { Budget, BudgetCategory, BudgetGroupKey, BudgetInput, BudgetMode, BudgetStatus, BudgetTargets, BudgetsWidgetData, CategoryLimitInput, EnvelopeInput, EnvelopeMonth } from '#layers/budgets/app/types/budgets'
import type { ByCategoryReport } from '#layers/reports/app/types/reports'
import * as shell from '../../../../tests/fixtures/data'
import { fail, noContent, ok, type FakeHandler, type FakeResponse } from '../../../../tests/support/fake-api'
import { everyKey as otherKeys, ProjectsApi } from '../../../projects/tests/support/projects-api'
import * as data from '../fixtures/budgets'

export const everyKey = [...otherKeys, 'reports.view', ...data.budgetKeys]
const sum = (amounts: number[]): number => amounts.reduce((total, amount) => total + amount, 0)

/** The routes of /packages/contracts/openapi/budgets.yaml over a plan in memory: enough of the rules for the screens. */
export class BudgetsApi extends ProjectsApi {
  /** The way of this month and later, and the one of the months before. */
  mode: BudgetMode = 'category_limit'
  modeBefore: BudgetMode = 'none'
  limits: Budget[] = data.limits
  projectLimits: Budget[] = []
  envelopes: Record<string, { amount: number; rollover: boolean; carried?: number }> = Object.fromEntries(data.limits.map((limit) => [limit.scope_id, { amount: limit.amount.amount, rollover: true }]))
  targets: BudgetTargets = { needs: 50, wants: 30, savings: 20 }
  income = 2_200_000
  fromBefore = 0
  setAside = 200_000
  spent = data.spent
  projectSpent: Record<string, number> = { [data.ids.website]: 240_000, [data.ids.menu]: 60_000 }
  lastMonth = data.lastMonth

  constructor(keys: string[] = everyKey) {
    super(keys)
    this.categoriesApi.categories = data.allCategories
    if (keys.includes('budgets.view')) this.extend({ nav: [{ key: 'budgets', route: '/app/budgets', icon: 'gauge' }], widgets: [{ key: 'budgets', size: 'md' }] })
    this.widgetData.budgets = () => this.widget()

    const inMode = (mode: BudgetMode, answer: FakeHandler): FakeHandler => (request, params) => (this.mode === mode ? answer(request, params) : fail(409, 'budget_mode', { mode: this.mode }))
    this.on('PUT', '/workspace/budget-mode', ({ body }) => {
      this.mode = body!.mode as BudgetMode
      if (body!.targets) this.targets = body!.targets as BudgetTargets
      this.tellMode()
      return ok({ data: { mode: this.mode, since: data.month, targets: this.mode === 'percentage' ? this.targets : null } })
    })
    this.on('GET', '/budgets/status', ({ query }) => ok({ data: this.status(query.get('month') ?? data.month) }))
    this.on('PUT', '/budgets/category-limits', inMode('category_limit', ({ body }) => {
      this.limits = (body!.limits as CategoryLimitInput[]).map(({ category_id: id, ...rest }) => ({ ...(this.limits.find((limit) => limit.scope_id === id) ?? data.limit(id, 0, { category: this.categoryOf(id) })), ...rest }))
      return ok({ data: this.status(data.month) })
    }))
    this.on('GET', '/envelopes', ({ query }) => {
      const month = query.get('month') ?? data.month
      return this.modeOf(month) === 'envelope' ? ok({ data: this.envelopeMonth(month) }) : fail(409, 'budget_mode', { mode: this.modeOf(month) })
    })
    this.on('PUT', '/envelopes', inMode('envelope', ({ body, query }) => {
      for (const { category_id: id, amount, rollover } of body!.envelopes as EnvelopeInput[]) {
        if (amount) this.envelopes = { ...this.envelopes, [id]: { ...this.envelopes[id], amount: amount.amount, rollover: rollover ?? this.envelopes[id]?.rollover ?? false } }
        else this.envelopes = Object.fromEntries(Object.entries(this.envelopes).filter(([key]) => key !== id))
      }
      return ok({ data: this.envelopeMonth(query.get('month') ?? data.month) })
    }))

    this.on('GET', '/budgets', (request) => this.page([...this.projectLimits, ...(this.mode === 'category_limit' ? this.limits : [])], request))
    this.on('POST', '/budgets', ({ body }) => {
      const input = body as unknown as BudgetInput
      if (this.projectLimits.some((budget) => budget.scope_id === input.scope_id)) return fail(409, 'budget_exists')
      const made = data.projectLimit(this.makeOwnId(), input.scope_id, input.amount.amount, { ...input, starts_on: input.starts_on ?? `${data.month}-01`, ends_on: input.ends_on ?? null })
      this.projectLimits = [...this.projectLimits, made]
      return { status: 201, body: { data: made } }
    })
    const one = (answer: (found: Budget, body: Partial<Budget>) => FakeResponse): FakeHandler => ({ body }, [id]) => {
      const found = this.projectLimits.find((budget) => budget.id === id)
      return found ? answer(found, body ?? {}) : fail(404, 'not_found')
    }
    this.on('PATCH', '/budgets/*', one((found, body) => {
      const now = { ...found, ...body }
      this.projectLimits = this.projectLimits.map((budget) => (budget === found ? now : budget))
      return ok({ data: now })
    }))
    this.on('DELETE', '/budgets/*', one((found) => {
      this.projectLimits = this.projectLimits.filter((budget) => budget !== found)
      return noContent()
    }))
    this.on('GET', '/reports/by-category', ({ query }) => {
      const entries = Object.entries(this.lastMonth).map(([id, amount]) => ({ category: this.categoryOf(id), amount: data.egp(amount), share: 0, own_amount: data.egp(amount), children: [] }))
      const period = { from: query.get('from')!, to: query.get('to')! }
      return ok({ data: { period, type: 'expense', total: data.egp(sum(Object.values(this.lastMonth))), previous: { ...period, total: data.egp(0) }, categories: entries } as unknown as ByCategoryReport })
    })
    this.tellMode()
  }

  modeOf(month: string): BudgetMode {
    return month < data.month ? this.modeBefore : this.mode
  }

  /** More than one member, so that they can see different numbers. */
  addMembers(used = 3): this {
    for (const workspace of [shell.ids.personal, shell.ids.shop]) this.capabilities[workspace] = { ...this.capabilities[workspace]!, limits: { members: { used, limit: 5, period: null } } }
    return this
  }

  /** Plans in this way from now on. */
  plan(mode: BudgetMode): this {
    this.mode = mode
    this.tellMode()
    return this
  }

  private tellMode(): void {
    for (const workspace of [shell.ids.personal, shell.ids.shop]) {
      const before = this.capabilities[workspace]!
      this.capabilities[workspace] = { ...before, workspace: { ...before.workspace, budget_mode: this.mode } }
    }
  }

  protected categoryOf(id: string): BudgetCategory {
    return data.summaryOf(this.categoriesApi.categories.find((category) => category.id === id)!)
  }

  private spentIn(id: string, month: string): number {
    return month === data.month ? (this.spent[id] ?? 0) : month < data.month ? (this.lastMonth[id] ?? 0) : 0
  }

  private passed = (percent: number | null, thresholds: number[]): number[] => thresholds.filter((threshold) => (percent ?? 0) >= threshold)

  status(month: string): BudgetStatus {
    const mode = this.modeOf(month)
    const of = (budget: Budget, spent: number) => {
      const used = data.usage(budget.amount.amount, spent)
      return { ...used, budget, thresholds_passed: this.passed(used.percent, budget.alert_thresholds) }
    }
    const runs = ({ starts_on: from, ends_on: to }: Budget): boolean => from.slice(0, 7) <= month && (!to || to.slice(0, 7) >= month)
    const limits = mode === 'category_limit' ? this.limits.filter(runs).map((budget) => of(budget, this.spentIn(budget.scope_id, month))) : []
    const spent = sum(Object.keys(this.spent).map((id) => this.spentIn(id, month)))
    const income = month <= data.month ? this.income : 0
    const envelopes = mode === 'envelope' ? this.envelopeMonth(month).envelopes : []
    const parts = mode === 'envelope' ? envelopes : limits
    const total =
      mode === 'none' ? null
      : mode === 'percentage' ? data.usage(income, spent + this.setAside)
      : parts.length ? data.usage(sum(parts.map((part) => part.amount.amount)), sum(parts.map((part) => part.spent.amount)), sum(parts.map((part) => part.carried_over.amount))) : null
    const daysLeft = month === data.month ? 10 : null
    return {
      month,
      mode,
      income: data.egp(income),
      expense: data.egp(spent),
      days_left: daysLeft,
      total,
      per_day: total && daysLeft ? data.egp(Math.max(0, Math.floor(total.left.amount / daysLeft))) : null,
      budgets: [...limits, ...this.projectLimits.filter(runs).map((budget) => of(budget, this.projectSpent[budget.scope_id] ?? 0))],
      percentage: mode === 'percentage' ? this.percentage(month, income) : null,
    }
  }

  private percentage(month: string, income: number): BudgetStatus['percentage'] {
    const groupOf = (id: string) => this.categoriesApi.categories.find((category) => category.id === id)!.budget_group
    const spentBy = (group: BudgetGroupKey | null) =>
      Object.keys(this.spent)
        .filter((id) => groupOf(id) === group && this.spentIn(id, month))
        .map((id) => ({ category: this.categoryOf(id), spent: data.egp(this.spentIn(id, month)) }))
        .sort((a, b) => b.spent.amount - a.spent.amount)
    return {
      has_income: income > 0,
      groups: (['needs', 'wants', 'savings'] as const).map((group) => {
        const categories = spentBy(group)
        const spending = sum(categories.map((item) => item.spent.amount))
        const aside = group === 'savings' ? this.setAside : 0
        const used = data.usage(Math.floor((income * this.targets[group]) / 100), spending + aside)
        return { ...used, group, target_percent: this.targets[group], spending: data.egp(spending), set_aside: data.egp(aside), thresholds_passed: this.passed(used.percent, [80, 100]), categories }
      }),
      without_group: { spent: data.egp(sum(spentBy(null).map((item) => item.spent.amount))), categories: spentBy(null) },
      unconverted_currencies: [],
    }
  }

  envelopeMonth(month: string): EnvelopeMonth {
    const envelopes = Object.entries(this.envelopes).map(([id, { amount, rollover, carried }]) => {
      const used = data.usage(amount, this.spentIn(id, month), carried)
      return { ...used, category: this.categoryOf(id), rollover, thresholds_passed: this.passed(used.percent, [80, 100]) }
    })
    const without = Object.keys(this.spent).filter((id) => !this.envelopes[id] && this.spentIn(id, month))
    const [allotted, outside] = [sum(envelopes.map((envelope) => envelope.amount.amount)), sum(without.map((id) => this.spentIn(id, month)))]
    const income = month <= data.month ? this.income : 0
    return {
      month,
      since: data.month,
      income: data.egp(income),
      from_before: data.egp(this.fromBefore),
      allotted: data.egp(allotted),
      to_allot: data.egp(income + this.fromBefore - allotted),
      envelopes,
      without_envelope: { spent: data.egp(outside), left: data.egp(-outside), categories: without.map((id) => ({ category: this.categoryOf(id), spent: data.egp(this.spentIn(id, month)) })) },
    }
  }

  private widget(): BudgetsWidgetData {
    const status = this.status(data.month)
    const rows: BudgetsWidgetData['rows'] = [
      ...status.budgets.map(({ budget, ...used }) => ({ ...used, type: budget.scope_type, id: budget.scope_id, category: budget.category })),
      ...(status.percentage?.groups ?? []).map(({ group, target_percent: _t, spending: _s, set_aside: _a, categories: _c, ...used }) => ({ ...used, type: 'budget_group' as const, id: group, category: null })),
      ...(status.mode === 'envelope' ? this.envelopeMonth(data.month).envelopes.map(({ rollover: _r, category, ...used }) => ({ ...used, type: 'category' as const, id: category.id, category })) : []),
    ]
    rows.sort((a, b) => (b.percent ?? 0) - (a.percent ?? 0))
    return { month: status.month, mode: status.mode, days_left: 10, total: status.total, per_day: status.per_day, rows: rows.slice(0, 5) }
  }
}

/** Somebody who may only look. */
export function budgetViewer(...more: string[]): BudgetsApi {
  const api = new BudgetsApi(['budgets.view', 'projects.view', 'transactions.view', 'categories.view', 'accounts.view', ...more])
  api.limits = data.limits.map((budget) => ({ ...budget, can: { update: false, delete: false } }))
  api.projectLimits = data.projectLimits.map((budget) => ({ ...budget, can: { update: false, delete: false } }))
  return api
}
