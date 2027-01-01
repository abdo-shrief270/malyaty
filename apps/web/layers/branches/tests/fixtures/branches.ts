import type { Money } from '~/types/api'
import type { Branch, BranchFlow } from '#layers/branches/app/types/branches'
import type { Department } from '#layers/departments/app/types/departments'
import { ids as accountIds } from '../../../accounts/tests/fixtures/accounts'

// Sample answers of /packages/contracts/openapi/branches.yaml and departments.yaml, checked against them by tests/contract.test.ts. The
// company is the one on the screen that was agreed.

const id = (n: number): string => `01jbra${String(n).padStart(20, '0')}`
export const ids = { maadi: id(1), nasr: id(2), oldShop: id(3), sales: id(20), marketing: id(21), warehouse: id(22), office: id(23), closed: id(24), inMaadi: id(40), taxi: id(41) }
const actions = (module: string): string[] => ['view', 'create', 'update', 'delete', 'manage'].map((action) => `${module}.${action}`)
export const branchKeys = actions('branches')
export const departmentKeys = actions('departments')

export const egp = (amount: number): Money => ({ amount, currency: 'EGP' })
export const flowOf = (income: number, expense: number): BranchFlow => ({ in: egp(income), out: egp(expense), net: egp(income - expense) })

export const branch = (own: string, name: string, changes: Partial<Branch> = {}): Branch => ({ id: own, name, code: null, is_archived: false, accounts: [], can: { update: true, delete: true }, created_at: '2026-10-01T08:00:00Z', ...changes })
export const maadi = branch(ids.maadi, 'Maadi', { code: 'MD', accounts: [{ id: accountIds.cash, name: 'Pocket', is_archived: false }, { id: accountIds.bank, name: 'Salary', is_archived: false }] })
export const nasr = branch(ids.nasr, 'Nasr City', { accounts: [{ id: accountIds.wallet, name: 'Phone', is_archived: false }] })
export const oldShop = branch(ids.oldShop, 'The old shop', { is_archived: true })
export const flows: Record<string, BranchFlow> = { [ids.maadi]: flowOf(8_400_000, 6_100_000), [ids.nasr]: flowOf(6_200_000, 5_500_000) }

export const department = (own: string, name: string, changes: Partial<Department> = {}): Department => ({ id: own, parent_id: null, name, is_archived: false, can: { update: true, archive: true, delete: true }, created_at: '2026-10-01T08:00:00Z', ...changes })
export const sales = department(ids.sales, 'Sales')
export const marketing = department(ids.marketing, 'Marketing', { parent_id: ids.sales })
export const warehouse = department(ids.warehouse, 'Warehouse')
export const office = department(ids.office, 'Office')
export const closed = department(ids.closed, 'Closed', { is_archived: true })
/** Without their parts. */
export const spent: Record<string, number> = { [ids.sales]: 4_400_000, [ids.marketing]: 1_800_000, [ids.warehouse]: 3_400_000, [ids.office]: 2_000_000 }
