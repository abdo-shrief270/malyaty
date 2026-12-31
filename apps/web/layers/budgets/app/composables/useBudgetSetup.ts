import type { ByCategoryReport } from '#layers/reports/app/types/reports'
import type { ApiData, Money } from '~/types/api'
import type { BudgetMode, BudgetStatus, BudgetTargets, CategoryLimitInput, EnvelopeInput, EnvelopeMonth } from '../types/budgets'

export type PlanWay = Exclude<BudgetMode, 'none'>
export const PLAN_WAYS: PlanWay[] = ['category_limit', 'envelope', 'percentage']
const GROUPS = ['needs', 'wants', 'savings'] as const

/** What the three switches of a plan say. */
export interface PlanSwitches {
  near: PlanSwitch
  used: PlanSwitch
  carry: PlanSwitch
}

/** What each category cost in these days, with the ones inside it. */
export function spentByCategory(report: ByCategoryReport): Map<string, Money> {
  const spent = new Map<string, Money>()
  for (const { category, amount, children } of report.categories) {
    if (category) spent.set(category.id, amount)
    for (const child of children) spent.set(child.category.id, child.amount)
  }
  return spent
}

/**
 * The plan of this month while somebody changes it. Saving takes two calls, the way and then what is in it. What is typed stays
 * when one of them fails, and saving again goes on from there.
 */
export function useBudgetSetup() {
  const api = useWorkspaceApi()
  const { can, refresh: refreshCapabilities } = useCapabilities()
  const { today } = useExchangeRates()
  const categories = useCategories()
  const stillHere = useStillHere()

  const mode = ref<BudgetMode>('none')
  const way = ref<PlanWay>('category_limit')
  const month = ref('')
  const income = shallowRef<Money>({ amount: 0, currency: 'EGP' })
  /** What there is to share out this month. */
  const pot = ref(0)
  const lastMonth = shallowRef<ReadonlyMap<string, Money> | null>(null)

  const limits = ref<PlanRow[]>([])
  const limitsOut = ref<PlanRow[]>([])
  const envelopes = ref<PlanRow[]>([])
  const envelopesOut = ref<PlanRow[]>([])
  const targets = reactive<Record<keyof BudgetTargets, string>>({ needs: '50', wants: '30', savings: '20' })
  const savedTargets = ref<BudgetTargets | null>(null)
  const switches = reactive<PlanSwitches>({ near: true, used: true, carry: false })
  const envelopeSwitch = ref<PlanSwitch>(true)
  let untouched = ''
  const touched = (): string => JSON.stringify([switches, envelopeSwitch.value])

  // --- it is read -------------------------------------------------------------------------------------------------------
  const readStatus = async (): Promise<BudgetStatus> => (await api.get<ApiData<BudgetStatus>>('/budgets/status')).data
  const readEnvelopes = async (): Promise<EnvelopeMonth> => (await api.get<ApiData<EnvelopeMonth>>('/envelopes')).data
  async function readLastMonth(): Promise<Map<string, Money> | null> {
    if (!can('reports.view')) return null
    try {
      const days = budgetMonthDays(addBudgetMonths(budgetMonthOf(today.value), -1))
      return spentByCategory((await api.get<ApiData<ByCategoryReport>>('/reports/by-category', { query: { ...days, type: 'expense' } })).data)
    } catch {
      return null
    }
  }

  function heed(status: BudgetStatus, envelopeMonth: EnvelopeMonth | null): void {
    mode.value = status.mode
    month.value = status.month
    income.value = status.income
    pot.value = envelopeMonth ? sumUnits(envelopeMonth.income.amount, envelopeMonth.from_before.amount) : status.income.amount
    const groups = status.percentage?.groups
    if (groups) savedTargets.value = Object.fromEntries(groups.map((group) => [group.group, group.target_percent])) as unknown as BudgetTargets
  }

  const plan = useRecord(async () => {
    const [status, spent] = await Promise.all([readStatus(), readLastMonth(), categories.load()])
    const envelopeMonth = status.mode === 'envelope' ? await readEnvelopes() : null
    heed(status, envelopeMonth)
    way.value = status.mode === 'none' ? 'category_limit' : status.mode
    lastMonth.value = spent
    const suggested = () => suggestedRows(categories.list.value ?? [], spent)
    const kept = limitRows(status.budgets)
    limits.value = kept.length ? kept : suggested()
    envelopes.value = envelopeMonth?.envelopes.length ? envelopeRows(envelopeMonth.envelopes) : suggested()
    limitsOut.value = []
    envelopesOut.value = []
    if (savedTargets.value) for (const group of GROUPS) targets[group] = String(savedTargets.value[group])
    switches.near = commonSwitch(kept, (row) => row.thresholds.includes(80), true)
    switches.used = commonSwitch(kept, (row) => row.thresholds.includes(100), true)
    switches.carry = commonSwitch(kept, (row) => row.rollover, false)
    envelopeSwitch.value = commonSwitch(envelopes.value, (row) => row.rollover, true)
    untouched = touched()
    return true
  })

  /** Reads the plan again under what is typed. Gives the limits that came in. */
  async function follow(): Promise<PlanRow[]> {
    const status = await readStatus()
    const envelopeMonth = status.mode === 'envelope' ? await readEnvelopes() : null
    heed(status, envelopeMonth)
    if (envelopeMonth) followPlan(envelopes.value, envelopesOut.value, envelopeRows(envelopeMonth.envelopes))
    return status.mode === 'category_limit' ? followPlan(limits.value, limitsOut.value, limitRows(status.budgets)) : []
  }

  // --- what it comes to -------------------------------------------------------------------------------------------------
  const percents = computed(() => GROUPS.map((group) => readWholePercent(targets[group])))
  const percentSum = computed(() => percents.value.reduce<number>((sum, percent) => sum + (percent ?? 0), 0))
  const wantedTargets = computed<BudgetTargets | null>(() => {
    const [needs, wants, savings] = percents.value
    return needs == null || wants == null || savings == null || percentSum.value !== 100 ? null : { needs, wants, savings }
  })
  const shared = computed(() => sumUnits(...envelopes.value.map((row) => row.amount ?? 0)))
  const toShare = computed(() => sumUnits(pot.value, -shared.value))

  const isDirty = computed(
    () =>
      (mode.value !== 'none' && way.value !== mode.value) ||
      [...limits.value, ...envelopes.value].some(rowChanged) ||
      limitsOut.value.length + envelopesOut.value.length > 0 ||
      GROUPS.some((group) => targets[group] !== String(savedTargets.value?.[group] ?? { needs: 50, wants: 30, savings: 20 }[group])) ||
      touched() !== untouched,
  )

  // --- it is saved ------------------------------------------------------------------------------------------------------
  const money = (amount: number): Money => ({ amount, currency: income.value.currency })
  const typedLimits = (): PlanRow[] => limits.value.filter((row) => row.amount !== null)
  const limitInputs = (): CategoryLimitInput[] =>
    typedLimits().map((row) => ({ category_id: row.category.id, amount: money(row.amount!), rollover: switches.carry ?? row.rollover, alert_thresholds: thresholdsWith(row, switches.near, switches.used) }))

  function envelopeInputs(): EnvelopeInput[] {
    const filled = envelopes.value.filter((row) => row.amount !== null)
    const carries = (row: PlanRow): boolean => envelopeSwitch.value ?? row.rollover
    return [
      ...filled.filter((row) => row.amount !== row.saved || carries(row) !== row.rollover).map((row) => ({ category_id: row.category.id, amount: money(row.amount!), rollover: carries(row) })),
      ...envelopesOut.value.filter((row) => row.saved !== null).map((row) => ({ category_id: row.category.id, amount: null })),
    ]
  }

  const sameTargets = (): boolean => way.value !== 'percentage' || JSON.stringify(savedTargets.value) === JSON.stringify(wantedTargets.value)
  const hasWay = (): boolean => mode.value === way.value && sameTargets()

  /** What a change that got no answer did, as far as the API can say. */
  async function look(): Promise<void> {
    try {
      await follow()
    } catch {
      // What is typed stays, and saving again reads it once more.
    }
  }

  async function saveWay(): Promise<void> {
    try {
      await api.put('/workspace/budget-mode', { mode: way.value, ...(way.value === 'percentage' ? { targets: wantedTargets.value! } : {}) })
    } catch (cause) {
      if (!isAnswerLost(cause) || !stillHere()) throw cause
      await look()
      if (!hasWay()) throw cause
    }
    mode.value = way.value
    if (way.value === 'percentage') savedTargets.value = wantedTargets.value
  }

  async function saveRows(): Promise<void> {
    const isLimits = way.value === 'category_limit'
    const wanted = isLimits ? limitInputs() : envelopeInputs()
    if (!isLimits && !wanted.length) return
    sent.value = wanted.map((row) => row.category_id)
    try {
      if (isLimits) await api.put('/budgets/category-limits', { limits: wanted })
      else await api.put('/envelopes', { envelopes: wanted }, { query: { month: month.value } })
    } catch (cause) {
      if (!isBehind(cause) || !stillHere()) throw cause
      if (isApiError(cause) && cause.code === 'budget_mode') {
        mode.value = oneOf<BudgetMode>(String(cause.details.mode), ['none', ...PLAN_WAYS]) ?? 'none'
        isHalf.value = false
      }
      await look()
      const left = isLimits ? limitsOut.value.some((row) => row.saved !== null) || limits.value.some(rowChanged) : envelopeInputs().length > 0
      if (!isAnswerLost(cause) || left || (isLimits && !sameSettings())) throw cause
    }
  }
  /** The switches are saved too: `follow()` put what the API has in the rows. */
  const sameSettings = (): boolean => limits.value.every((row) => row.rollover === (switches.carry ?? row.rollover) && JSON.stringify(row.thresholds) === JSON.stringify(thresholdsWith(row, switches.near, switches.used)))

  /** The categories of the last call, in its order: a refusal names them by their place. */
  const sent = shallowRef<string[]>([])
  /** The way is chosen, but what is in it is not saved yet. */
  const isHalf = ref(false)

  /** Saves it, and gives the names of limits from an earlier time that came back with the way. */
  async function save(): Promise<string[]> {
    let back: PlanRow[] = []
    const switched = !hasWay()
    try {
      if (switched) {
        await saveWay()
        if (way.value !== 'percentage') isHalf.value = true
        // The list is all the limits there will be, so the ones that are back have to be in it.
        if (way.value === 'category_limit' && stillHere()) back = await follow()
      }
      if (way.value !== 'percentage' && stillHere()) await saveRows()
      isHalf.value = false
    } finally {
      if (switched && stillHere() && mode.value === way.value) await refreshCapabilities({ fresh: true })
    }
    return back.map((row) => row.category.name)
  }

  return { plan, mode, way, income, pot, lastMonth, limits, limitsOut, envelopes, envelopesOut, targets, percents, percentSum, wantedTargets, switches, envelopeSwitch, toShare, isDirty, isHalf, sent, save }
}
