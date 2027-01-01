import type { Growth, UserActivity, WorkspaceActivity } from '../../app/types/analytics'

// Sample answers of /packages/contracts/openapi/analytics.yaml, as of 31 December 2026. `tests/contract.test.ts` checks them.

/** `count` days up to and with `last`, oldest first. */
export function daysUpTo(last: string, count: number): string[] {
  const end = Date.parse(`${last}T00:00:00Z`)
  return Array.from({ length: count }, (_, index) => new Date(end - (count - 1 - index) * 86_400_000).toISOString().slice(0, 10))
}

const LAST = '2026-12-31'
const perDay = [3, 4, 2, 5, 6, 4, 5, 3, 7, 6, 4, 8, 5, 6, 9, 7, 5, 8, 6, 10, 9, 7, 11, 8, 9, 6, 12, 10, 13, 16]

export function growth(days = 30): Growth {
  const signups = daysUpTo(LAST, days).map((date, index) => ({ date, count: perDay[(index + 30 * 90 - days) % 30]! }))
  const joined = signups.reduce((sum, day) => sum + day.count, 0)
  const part = (percent: number): number => Math.round((joined * percent) / 100)
  return {
    users: { total: 1284, new: joined, new_before: 149 },
    active: { week: 512, share: 40 },
    signups,
    steps: [
      { key: 'signed_up', count: joined },
      { key: 'email_confirmed', count: part(88) },
      { key: 'workspace_ready', count: part(82) },
      { key: 'first_transaction', count: part(61) },
      { key: 'came_back', count: days === 7 ? 0 : part(50) },
    ],
    modules: [
      { key: 'transactions', people: 498 },
      { key: 'reports', people: 301 },
      { key: 'scheduled', people: 244 },
      { key: 'assistant', people: 197 },
      { key: 'invoicing', people: 88 },
      { key: 'time_tracking', people: 41 },
    ],
    retention: [
      { week_start: '2026-11-23', people: 27, after: [17, 13, 12, 11] },
      { week_start: '2026-11-30', people: 37, after: [23, 20, 17, null] },
      { week_start: '2026-12-07', people: 46, after: [30, 26, null, null] },
      { week_start: '2026-12-14', people: 60, after: [41, null, null, null] },
    ],
  }
}

const used = [1, 1, 0, 1, 1, 1, 0, 0, 1, 1, 1, 1, 0, 1, 1, 1, 0, 1, 1, 1, 1, 1, 0, 1, 1, 1, 0, 1, 1, 1]

export const userActivity: UserActivity = {
  last_seen_on: LAST,
  last_seen_at: '2026-12-31T15:02:00Z',
  days: daysUpTo(LAST, 30).map((date, index) => ({ date, used: used[index] === 1 })),
  steps: [
    { key: 'signed_up', at: '2026-11-22T10:10:00Z' },
    { key: 'email_confirmed', at: '2026-11-22T10:12:00Z' },
    { key: 'workspace_ready', at: '2026-11-22T10:13:00Z' },
    { key: 'first_transaction', at: null },
  ],
  modules: [{ key: 'invoicing', last_used_on: LAST }],
}

/** Somebody who signed up and was never seen again. */
export const noActivity: UserActivity = {
  last_seen_on: null,
  last_seen_at: null,
  days: daysUpTo(LAST, 30).map((date) => ({ date, used: false })),
  steps: [
    { key: 'signed_up', at: '2026-11-22T10:10:00Z' },
    { key: 'email_confirmed', at: null },
    { key: 'workspace_ready', at: null },
    { key: 'first_transaction', at: null },
  ],
  modules: [],
}

export const workspaceActivity: WorkspaceActivity = {
  last_used_on: LAST,
  modules: [
    { key: 'transactions', last_used_on: LAST },
    { key: 'budgets', last_used_on: '2026-12-04' },
  ],
}
