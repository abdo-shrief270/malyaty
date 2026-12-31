import type { Locale, MemberStatus, RoleSummary, Workspace, WorkspaceType } from '~/types/api'

// Shapes of the super-admin endpoints, written from /packages/contracts/openapi/admin.yaml. Keep them in step with it.

export type AdminSection = 'growth' | 'feedback' | 'users' | 'workspaces' | 'plans' | 'modules' | 'ai' | 'announcements' | 'system' | 'audit_log'

export interface AdminUserRef {
  id: string
  name: string
  email: string
}

/** GET /admin/session: who the admin is and what the panel shows. */
export interface AdminSession {
  user: AdminUserRef
  two_factor: { enabled: boolean; required: boolean; recent: boolean }
  sections: AdminSection[]
  impersonation: { minutes: number; reason_min_length: number; reason_max_length: number }
}

export interface AdminUser {
  id: string
  name: string
  email: string
  phone: string | null
  locale: Locale
  display_currency: string
  timezone: string
  email_verified: boolean
  email_verified_at: string | null
  two_factor_enabled: boolean
  super_admin: boolean
  suspended: boolean
  suspended_at: string | null
  /** They deleted their own account: from then on it is removed for good. */
  purge_after: string | null
  last_workspace_id: string | null
  created_at: string
  /** What this admin may do with this user now. */
  can: { suspend: boolean; restore: boolean; impersonate: boolean }
}

export interface AdminUserWorkspace {
  id: string
  name: string
  type: WorkspaceType
  role: RoleSummary
  status: MemberStatus
  is_owner: boolean
  closed: boolean
  joined_at: string | null
}

export interface AdminDevice {
  id: string
  platform: 'web' | 'android' | 'ios'
  name: string
  last_seen_at: string
  created_at: string
}

export interface AdminUserDetail extends AdminUser {
  workspaces: AdminUserWorkspace[]
  devices: AdminDevice[]
}

export interface AdminPlanRef {
  id: string
  key: string
  name: string
}

export interface AdminWorkspace {
  id: string
  type: WorkspaceType
  name: string
  owner: AdminUserRef
  base_currency: string
  country: string
  timezone: string
  locale: Locale
  budget_mode: Workspace['budget_mode']
  plan: AdminPlanRef
  members_count: number
  closed: boolean
  closed_at: string | null
  /** The owner closed it: from then on it is removed for good. */
  purge_after: string | null
  created_at: string
}

export interface AdminWorkspaceMember {
  id: string
  /** Null for an invitation nobody accepted yet. */
  user: AdminUserRef | null
  invited_email: string | null
  role: RoleSummary
  status: MemberStatus
  joined_at: string | null
}

export interface AdminUsage {
  metric: string
  used: number
  /** Null when the plan does not limit the metric. */
  limit: number | null
  period: string | null
  resets_on: string | null
}

export interface AdminWorkspaceModule {
  key: string
  core: boolean
  requires: string[]
  /** Modules that are switched on here and need this one. */
  required_by: string[]
  workspace_types: WorkspaceType[]
  state: 'enabled' | 'available' | 'unavailable'
  reason: 'plan' | 'workspace_type' | null
  /** The workspace's own switch, which can be on while the module is `unavailable`. */
  switched_on: boolean
  enabled_via: 'onboarding' | 'manual' | 'auto' | 'suggestion' | null
  enabled_by: string | null
  enabled_at: string | null
}

export interface AdminWorkspaceDetail extends AdminWorkspace {
  members: AdminWorkspaceMember[]
  usage: AdminUsage[]
  modules: AdminWorkspaceModule[]
}

/** Null: not limited. 0: nothing allowed. */
export type PlanLimits = Record<string, number | null>

export interface AdminPlan extends AdminPlanRef {
  is_default: boolean
  all_modules: boolean
  /** Empty with `all_modules`; core modules are never listed. */
  modules: string[]
  limits: PlanLimits
  /** Open workspaces on the plan now. */
  workspaces_count: number
  created_at: string | null
  updated_at: string | null
}

export interface AdminPlanInput {
  /** Only when the plan is created. */
  key?: string
  name: string
  is_default: boolean
  all_modules: boolean
  modules: string[]
  /** Replaces every limit, so every metric is in it. */
  limits: PlanLimits
}

/** GET /admin/plan-options: what a plan can be made of. */
export interface AdminPlanOptions {
  metrics: { key: string; period: 'month' | 'day' | 'total' | 'count' }[]
  modules: { key: string; core: boolean; requires: string[]; workspace_types: WorkspaceType[] }[]
}

export interface AdminModule {
  key: string
  core: boolean
  requires: string[]
  required_by: string[]
  workspace_types: WorkspaceType[]
  /** Keys of the plans that include it. */
  plans: string[]
  /** Open workspaces that have it on. */
  workspaces_enabled: number
}

export interface AdminModulesResult {
  data: AdminModule[]
  meta: { workspaces: number }
}

export type AuditSubjectType = 'user' | 'workspace' | 'plan' | 'module' | 'feedback' | 'announcement'

export interface AdminAuditEntry {
  id: string
  /** Null for a change made from the console. */
  admin: AdminUserRef | null
  action: string
  /** The action in words, in the request language. */
  summary: string
  subject: { type: AuditSubjectType; id: string; label: string | null } | null
  changes: Record<string, unknown>
  ip: string | null
  user_agent: string | null
  created_at: string
}

export interface StartedImpersonation {
  user: AdminUserRef
  admin: { id: string; name: string }
  started_at: string
  expires_at: string
  /** Where the web app goes next, a path without a language prefix. */
  redirect_to: string
}
