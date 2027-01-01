import type { Money } from '~/types/api'
import type { AssetLog, AssetReminder, CostCenter, CostCenterSummary } from '#layers/cost_centers/app/types/cost-centers'

// Sample answers of /packages/contracts/openapi/cost_centers.yaml, checked against it by tests/contract.test.ts. The car is the one on
// the screens that were agreed.

const id = (n: number): string => `01jcar${String(n).padStart(20, '0')}`

export const ids = { car: id(1), home: id(2), generator: id(3), oldCar: id(4), full: id(20), before: id(21), reading: id(22), oil: id(40), licence: id(41), insurance: id(42), belt: id(43), fuelMoney: id(60), fuelBefore: id(61), repairs: id(62) }
export const costCenterKeys = ['view', 'create', 'update', 'delete', 'manage'].map((action) => `cost_centers.${action}`)

export const today = '2026-12-22'
export const egp = (amount: number): Money => ({ amount, currency: 'EGP' })

export const costCenter = (own: string, name: string, changes: Partial<CostCenter> = {}): CostCenter => ({
  id: own,
  type: 'vehicle',
  name,
  plate: null,
  model: null,
  odometer: null,
  is_archived: false,
  can: { update: true, delete: true },
  created_at: '2026-01-04T08:00:00Z',
  ...changes,
})
export const car = costCenter(ids.car, 'Car', { model: 'Hyundai Elantra 2020', plate: 'س ط ع 1234', odometer: { value: 90_750, logged_on: '2026-12-20' } })
export const home = costCenter(ids.home, 'Flat in Nasr City', { type: 'property' })
export const generator = costCenter(ids.generator, 'Generator', { type: 'equipment', model: '5 kVA' })
export const oldCar = costCenter(ids.oldCar, 'The old car', { is_archived: true })

export const log = (own: string, loggedOn: string, changes: Partial<AssetLog> = {}): AssetLog => ({
  id: own,
  logged_on: loggedOn,
  odometer: null,
  fuel_liters: null,
  is_full_tank: false,
  note: null,
  expense: null,
  can: { update: true, delete: true, cancel_transaction: false },
  created_at: `${loggedOn}T08:00:00Z`,
  ...changes,
})
export const paid = (transaction: string, amount: number, total = amount): Pick<AssetLog, 'expense' | 'can'> => ({ expense: { transaction_id: transaction, amount: egp(amount), total: egp(total), status: 'posted' }, can: { update: true, delete: true, cancel_transaction: true } })
/** The latest day first. */
export const logs: AssetLog[] = [
  log(ids.full, '2026-12-20', { odometer: 90_750, fuel_liters: '42', is_full_tank: true, ...paid(ids.fuelMoney, 63_000) }),
  log(ids.reading, '2026-12-11', { odometer: 90_400, note: 'Before the trip' }),
  log(ids.before, '2026-12-07', { odometer: 90_250, fuel_liters: '40', is_full_tank: true, ...paid(ids.fuelBefore, 60_000) }),
]

const dayOf = (date: string): number => Date.parse(date) / 86_400_000
/** What the API works out of the days and distances of a reminder. */
export function reminderOf(changes: Partial<AssetReminder> & Pick<AssetReminder, 'id' | 'title'>, one: CostCenter = car): AssetReminder {
  const { state, ...rest } = changes
  const all = { due_on: null, due_odometer: null, repeat_months: null, repeat_distance: null, amount: null, scheduled_item: null, last_done_on: null, last_done_odometer: null, snoozed_until: null, can: { update: true, delete: true, complete: true }, created_at: '2026-10-01T08:00:00Z', ...rest }
  const isDone = state === 'done'
  const days = all.due_on && !isDone ? dayOf(all.due_on) - dayOf(today) : null
  const distance = all.due_odometer !== null && one.odometer && !isDone ? all.due_odometer - one.odometer.value : null
  const least = Math.min(days ?? 1, distance ?? 1)
  return {
    ...all,
    cost_center: { id: one.id, name: one.name, type: one.type },
    state: isDone ? 'done' : all.snoozed_until ? 'snoozed' : least < 0 ? 'late' : least === 0 ? 'due' : 'coming',
    days_left: days,
    distance_left: distance,
  }
}
export const reminders: AssetReminder[] = [
  reminderOf({ id: ids.oil, title: 'Oil change', due_odometer: 92_000, repeat_distance: 10_000, last_done_on: '2026-04-02', last_done_odometer: 82_000 }),
  reminderOf({ id: ids.licence, title: 'Licence renewal', due_on: '2027-02-10', repeat_months: 12 }),
  reminderOf({ id: ids.insurance, title: 'Insurance', due_on: '2027-02-17', repeat_months: 12, amount: egp(1_800_000) }),
]
export const doneReminder = reminderOf({ id: ids.belt, title: 'Timing belt', due_odometer: 80_000, state: 'done', last_done_on: '2026-02-01', last_done_odometer: 79_500 })

const category = (n: number, name: string) => ({ id: `01jcac${String(n).padStart(20, '0')}`, name, icon: null, color: null })
export const costs: Omit<CostCenterSummary, 'cost_center' | 'reminders' | 'fuel_logs'> = {
  period: { from: '2026-01-01', to: '2026-12-31' },
  cost: egp(3_140_000),
  months: 12,
  average_per_month: egp(261_667),
  categories: [
    { category: category(1, 'Fuel'), amount: egp(1_510_000) },
    { category: category(2, 'Repairs'), amount: egp(980_000) },
    { category: category(3, 'Licence'), amount: egp(350_000) },
    { category: category(4, 'Washing and parking'), amount: egp(300_000) },
  ],
  fuel: { distance: 11_900, per_100_km: '8.4', per_100_km_missing: null, cost_per_km: egp(126), cost_per_km_missing: null },
}
export const noCosts: typeof costs = { ...costs, cost: egp(0), months: 0, average_per_month: null, categories: [], fuel: { distance: 0, per_100_km: null, per_100_km_missing: 'too_few_full_tanks', cost_per_km: null, cost_per_km_missing: 'too_few_full_tanks' } }
