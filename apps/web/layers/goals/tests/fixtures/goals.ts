import type { Money } from '~/types/api'
import type { Goal, GoalContribution } from '#layers/goals/app/types/goals'
import * as shell from '../../../../tests/fixtures/data'
import { accounts } from '../../../accounts/tests/fixtures/accounts'

// Sample answers of /packages/contracts/openapi/goals.yaml, checked against it by tests/contract.test.ts.

const id = (n: number): string => `01jgoa${String(n).padStart(20, '0')}`
const shared = accounts.find((account) => account.visibility === 'workspace' && account.type === 'bank' && !account.is_archived)!

export const ids = { aswan: id(1), laptop: id(2), hard: id(3), old: id(4), january: id(20), december: id(21), eid: id(22), start: id(23), account: shared.id }
export const goalKeys = ['goals.view', 'goals.create', 'goals.update', 'goals.delete', 'goals.manage']
export const accountName = shared.name

export const today = '2026-12-22'
export const egp = (amount: number): Money => ({ amount, currency: 'EGP' })

/** What the API works out of the rest. */
export function goalOf(fields: Pick<Goal, 'id' | 'name' | 'target' | 'saved' | 'target_on'> & Partial<Goal>): Goal {
  const missing = Math.max(0, fields.target.amount - fields.saved.amount)
  const months = (day: string): number => Number(day.slice(0, 4)) * 12 + Number(day.slice(5, 7))
  const left = fields.target_on === null ? null : Math.max(0, months(fields.target_on) - months(today))
  const isArchived = fields.status === 'archived'
  return {
    account: null,
    created_at: '2026-11-01T08:00:00Z',
    ...fields,
    status: isArchived ? 'archived' : missing ? 'active' : 'reached',
    missing: { ...fields.target, amount: missing },
    percent: Math.floor((fields.saved.amount * 100) / fields.target.amount),
    months_left: left,
    suggested_monthly: left === null ? null : { ...fields.target, amount: fields.target_on! < today ? missing : Math.ceil(missing / (left + 1)) },
    can: { update: true, delete: true, contribute: !isArchived, ...fields.can },
  }
}

export const goals: Goal[] = [
  goalOf({ id: ids.aswan, name: 'Trip to Aswan', target: egp(2_400_000), saved: egp(1_500_000), target_on: '2027-05-31', account: { id: ids.account, name: shared.name } }),
  goalOf({ id: ids.laptop, name: 'New laptop', target: egp(4_000_000), saved: egp(1_000_000), target_on: '2027-11-30' }),
  goalOf({ id: ids.hard, name: 'For hard days', target: egp(6_000_000), saved: egp(6_000_000), target_on: null }),
  goalOf({ id: ids.old, name: 'Old bike', target: egp(500_000), saved: egp(100_000), target_on: null, status: 'archived' }),
]

const omar = { id: shell.ids.user, name: 'Omar' }
export const contribution = (own: string, amount: number, day: string, changes: Partial<GoalContribution> = {}): GoalContribution => ({ id: own, amount: egp(amount), contributed_on: day, note: null, transaction_id: null, counts: true, created_by: omar, can: { delete: true }, created_at: `${day}T08:00:00Z`, ...changes })
/** The latest day first. */
export const contributions: GoalContribution[] = [
  contribution(ids.january, 200_000, '2026-12-05'),
  contribution(ids.december, 150_000, '2026-11-28', { created_by: { id: '01jtest0000000000000000099', name: 'Mona' } }),
  contribution(ids.eid, 350_000, '2026-11-02', { note: 'Eid gift' }),
  contribution(ids.start, 800_000, '2026-10-01', { note: 'Start' }),
]
