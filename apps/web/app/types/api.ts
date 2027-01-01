// Shapes of the API answers the shell uses, written from the OpenAPI files in /packages/contracts/openapi (kernel, auth,
// tenancy, entitlements) and /packages/contracts/schemas/capabilities.schema.json. Keep them in step with the contract.

export type Locale = 'ar' | 'en'
export type WorkspaceType = 'personal' | 'business'

/** An amount in minor units with its currency (kernel.yaml, Money). Never a float. */
export interface Money {
  amount: number
  currency: string
}

/** `{ data }`, the envelope of a single resource. */
export interface ApiData<T> {
  data: T
}

/** `{ data, meta: { next_cursor } }`, one page of a cursor-paged list. */
export interface ApiPage<T> {
  data: T[]
  meta: { next_cursor: string | null }
}

// --- auth.yaml -------------------------------------------------------------------------------------------------

export interface User {
  id: string
  name: string
  email: string
  phone: string | null
  locale: Locale
  display_currency: string
  timezone: string
  email_verified: boolean
  two_factor_enabled: boolean
  last_workspace_id: string | null
  created_at: string
}

export interface Device {
  id: string
  platform: 'web' | 'android' | 'ios'
  name: string
  current: boolean
  last_seen_at: string
  created_at: string
}

// --- account_data.yaml -----------------------------------------------------------------------------------------

export interface AccountDeletion {
  /** How long support can bring the account back. */
  days: number
  owned: { id: string; name: string; other_members: number }[]
  joined: { id: string; name: string }[]
}

export interface DataExport {
  id: string
  status: 'queued' | 'ready' | 'failed' | 'expired'
  size: number | null
  requested_at: string
  ready_at: string | null
  expires_at: string | null
}

export interface AuthResult {
  two_factor_required: boolean
  challenge: string | null
  user: User | null
  token: string | null
  device: Device | null
}

export interface TwoFactorSetup {
  secret: string
  otpauth_url: string
}

export interface TwoFactorCodeInput {
  code?: string | null
  recovery_code?: string | null
}

// --- tenancy.yaml ----------------------------------------------------------------------------------------------

export interface RoleSummary {
  id: string
  key: string
  name: string
  is_system: boolean
}

export interface Role extends RoleSummary {
  permissions: string[]
}

/** Who a workspace is for: the first two are `personal`, the last is `business`. It decides what it starts with. */
export type Persona = 'essentials' | 'freelancer' | 'business'

export interface Workspace {
  id: string
  type: WorkspaceType
  persona: Persona
  name: string
  owner_id: string
  base_currency: string
  country: string
  timezone: string
  locale: Locale
  budget_mode: 'none' | 'category_limit' | 'envelope' | 'percentage'
  settings: Record<string, unknown>
  role: RoleSummary
  created_at: string
}

export type MemberStatus = 'invited' | 'active' | 'suspended'

export interface Member {
  id: string
  user: { id: string; name: string; email: string } | null
  invited_email: string | null
  role: RoleSummary
  status: MemberStatus
  is_me: boolean
  invite_expires_at: string | null
  joined_at: string | null
  created_at: string
}

export interface Invitation {
  workspace: { name: string; type: WorkspaceType }
  invited_email: string | null
  invited_by: string | null
  role: RoleSummary
  expires_at: string | null
}

export type PermissionAction = 'view' | 'create' | 'update' | 'delete' | 'approve' | 'export' | 'manage'

export interface Permission {
  key: string
  module: string
  action: PermissionAction
  owner_only: boolean
}

export interface Activity {
  id: string
  user: { id: string; name: string | null } | null
  action: string
  subject_type: string
  subject_id: string
  changes: Record<string, unknown>
  /** Support did it while signed in as this user. */
  via_support: boolean
  created_at: string
}

// --- entitlements.yaml and capabilities.schema.json --------------------------------------------------------------

export type ModuleState = 'enabled' | 'available' | 'hidden' | 'unavailable'
/** `paused`: it would be on for this member, and we stopped it for everybody for now. */
export type ModuleUnavailableReason = 'plan' | 'workspace_type' | 'role' | 'paused'

export interface CapabilityNavEntry {
  key: string
  route: string
  icon: string
}

export interface CapabilityNavMoreEntry {
  key: string
  module: string
}

export interface CapabilityWidget {
  key: string
  size: string
}

export interface CapabilityLimit {
  used: number
  limit: number | null
  period: string | null
}

/** The answer of GET /me/capabilities: the only source the UI is built from (CLAUDE.md rule 6). */
export interface Capabilities {
  workspace: { id: string; type: WorkspaceType; base_currency: string; budget_mode: Workspace['budget_mode'] }
  role: string
  permissions: string[]
  /** `message`: only with `paused`, what to tell people. */
  modules: Record<string, { state: ModuleState; reason?: ModuleUnavailableReason; message?: string }>
  nav: CapabilityNavEntry[]
  nav_more: CapabilityNavMoreEntry[]
  widgets: CapabilityWidget[]
  quick_actions: string[]
  /** What the member may add to them. */
  quick_actions_more: string[]
  fields: Record<string, boolean>
  limits: Record<string, CapabilityLimit>
}

export interface Module {
  key: string
  core: boolean
  requires: string[]
  required_by: string[]
  workspace_types: WorkspaceType[]
  state: ModuleState
  reason: ModuleUnavailableReason | null
  /** Only with `paused`: what to tell people, in the request language. */
  message: string | null
  enabled: boolean
  enabled_via: 'onboarding' | 'manual' | 'auto' | 'suggestion' | null
  hidden: boolean
}

export interface ModuleSwitchResult {
  data: Module[]
  meta: { changed: string[] }
}

export interface UiPrefs {
  hidden_modules: string[]
  dashboard_layout: { order: string[]; hidden: string[] }
  nav_order: string[]
  quick_actions: string[]
}

export interface UsageRow {
  metric: string
  used: number
  limit: number | null
  period: string | null
  resets_on: string | null
}

export interface UsageResult {
  data: UsageRow[]
  meta: { plan: { key: string; name: string } }
}

// --- admin.yaml, `Impersonation` (the shell's part of it; the panel's types are in layers/admin) -------------------

export interface ImpersonationInfo {
  user: { id: string; name: string; email: string }
  admin: { id: string; name: string }
  started_at: string
  expires_at: string
}
