// Shapes of /packages/contracts/openapi/analytics.yaml. Keep them in step with it. Every day is one of the platform
// (platformDay()), not of UTC or of the viewer.

export type GrowthStep = 'signed_up' | 'email_confirmed' | 'workspace_ready' | 'first_transaction' | 'came_back'

/** GET /admin/growth */
export interface Growth {
  users: { total: number; new: number; new_before: number }
  active: { week: number; share: number }
  signups: { date: string; count: number }[]
  steps: { key: GrowthStep; count: number }[]
  /** Most used first; one that nobody used is not in it. */
  modules: { key: string; people: number }[]
  /** `after`: how many of them were here in the first to fourth week after that one, null for a week that is not over. */
  retention: { week_start: string; people: number; after: (number | null)[] }[]
}

export interface ModuleLastUsed {
  key: string
  last_used_on: string
}

/** GET /admin/users/{id}/activity */
export interface UserActivity {
  last_seen_on: string | null
  last_seen_at: string | null
  /** The last 30 days, oldest first. */
  days: { date: string; used: boolean }[]
  /** `at` is null for a step not taken. `first_invoice` is only there for somebody who issued one. */
  steps: { key: 'signed_up' | 'email_confirmed' | 'workspace_ready' | 'first_transaction' | 'first_invoice'; at: string | null }[]
  modules: ModuleLastUsed[]
}

/** GET /admin/workspaces/{id}/activity */
export interface WorkspaceActivity {
  last_used_on: string | null
  modules: ModuleLastUsed[]
}

/** One of POST /events. */
export interface ScreenEvent {
  name: 'screen.opened'
  module: string
  workspace_id: string
  occurred_at: string
}
