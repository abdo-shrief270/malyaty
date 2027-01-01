import type {
  AccountDeletion,
  Activity,
  Capabilities,
  DataExport,
  Device,
  ImpersonationInfo,
  Invitation,
  Member,
  Module,
  Permission,
  Role,
  RoleSummary,
  UiPrefs,
  UsageResult,
  User,
  Workspace,
} from '~/types/api'

// Sample answers of the API, shared by the unit, component and end-to-end tests.
// `tests/unit/contract.test.ts` checks every one of them against the OpenAPI files in /contracts, so a fixture
// cannot drift from the contract.

const id = (n: number): string => `01jtest${String(n).padStart(19, '0')}`

export const ids = {
  user: id(1),
  personal: id(10),
  shop: id(11),
  roleOwner: id(20),
  roleAdmin: id(21),
  roleMember: id(22),
  roleViewer: id(23),
  roleAccountant: id(24),
  me: id(30),
  sara: id(31),
  karim: id(32),
  invited: id(33),
  thisDevice: id(40),
  phone: id(41),
}

export const user: User = {
  id: ids.user,
  name: 'Abdo Hassan',
  email: 'abdo@example.com',
  phone: null,
  locale: 'ar',
  display_currency: 'EGP',
  timezone: 'Africa/Cairo',
  email_verified: true,
  two_factor_enabled: false,
  last_workspace_id: null,
  created_at: '2026-12-01T08:00:00Z',
}

const summary = (roleId: string, key: string, name: string, system = true): RoleSummary => ({ id: roleId, key, name, is_system: system })

export const roleNames = {
  ar: { owner: 'مالك', admin: 'مدير', member: 'عضو', viewer: 'مشاهد' },
  en: { owner: 'Owner', admin: 'Admin', member: 'Member', viewer: 'Viewer' },
} as const

export const owner = summary(ids.roleOwner, 'owner', 'Owner')
export const admin = summary(ids.roleAdmin, 'admin', 'Admin')
export const member = summary(ids.roleMember, 'member', 'Member')
export const viewer = summary(ids.roleViewer, 'viewer', 'Viewer')
export const accountant = summary(ids.roleAccountant, 'accountant', 'Accountant', false)

export const personal: Workspace = {
  id: ids.personal,
  type: 'personal',
  persona: 'essentials',
  name: 'Home',
  owner_id: ids.user,
  base_currency: 'EGP',
  country: 'EG',
  timezone: 'Africa/Cairo',
  locale: 'ar',
  budget_mode: 'none',
  settings: {},
  role: owner,
  created_at: '2026-12-01T08:00:00Z',
}

export const shop: Workspace = { ...personal, id: ids.shop, type: 'business', persona: 'business', name: 'Al Noor Shop', role: admin }

export const permissions: Permission[] = [
  { key: 'tenancy.view', module: 'tenancy', action: 'view', owner_only: false },
  { key: 'tenancy.manage', module: 'tenancy', action: 'manage', owner_only: false },
  { key: 'tenancy.delete', module: 'tenancy', action: 'delete', owner_only: true },
  { key: 'entitlements.view', module: 'entitlements', action: 'view', owner_only: false },
  { key: 'entitlements.manage', module: 'entitlements', action: 'manage', owner_only: false },
]

const allKeys = permissions.map((permission) => permission.key)
const adminKeys = allKeys.filter((key) => key !== 'tenancy.delete')
const viewKeys = ['tenancy.view', 'entitlements.view']

export const roles: Role[] = [
  { ...owner, permissions: allKeys },
  { ...admin, permissions: adminKeys },
  { ...member, permissions: viewKeys },
  { ...viewer, permissions: viewKeys },
  { ...accountant, permissions: ['tenancy.view'] },
]

/** What the API answers today: no feature module is built yet, so every list is empty. */
export const emptyCapabilities: Capabilities = {
  workspace: { id: ids.personal, type: 'personal', base_currency: 'EGP', budget_mode: 'none' },
  role: 'owner',
  permissions: allKeys,
  modules: {},
  nav: [],
  nav_more: [],
  widgets: [],
  quick_actions: [],
  quick_actions_more: [],
  fields: {},
  limits: { members: { used: 1, limit: 5, period: null } },
}

/** A company once feature modules exist. The keys are made up on purpose: the shell may know none of them. */
export const fullCapabilities: Capabilities = {
  workspace: { id: ids.shop, type: 'business', base_currency: 'EGP', budget_mode: 'none' },
  role: 'admin',
  permissions: adminKeys,
  modules: {
    fx_ledger: { state: 'enabled' },
    fx_inbox: { state: 'enabled' },
    fx_projects: { state: 'available' },
    fx_quiet: { state: 'hidden' },
    fx_locked: { state: 'unavailable', reason: 'plan' },
  },
  nav: [
    { key: 'fx_home', route: '/app', icon: 'home' },
    { key: 'fx_ledger', route: '/app/fx-ledger', icon: 'list' },
    { key: 'fx_inbox', route: '/app/fx-inbox', icon: 'check' },
    { key: 'fx_not_in_this_client', route: '/app/unknown', icon: 'nothing' },
  ],
  nav_more: [
    { key: 'fx_projects', module: 'fx_projects' },
    { key: 'fx_not_in_this_client', module: 'fx_other' },
  ],
  widgets: [
    { key: 'fx_balance', size: 'sm' },
    { key: 'fx_unknown_widget', size: 'lg' },
    { key: 'fx_upcoming', size: 'lg' },
  ],
  quick_actions: ['fx.expense', 'fx.unknown', 'fx.income'],
  quick_actions_more: [],
  fields: { 'transaction.project': false, 'transaction.cost_center': true },
  limits: { ai_credits: { used: 12, limit: 100, period: '2027-01' }, members: { used: 4, limit: 5, period: null } },
}

/** The same company while we have stopped one of its features for everybody for now. */
export const pausedCapabilities: Capabilities = {
  ...fullCapabilities,
  modules: { ...fullCapabilities.modules, fx_ledger: { state: 'unavailable', reason: 'paused', message: 'We are fixing the list. Your records are safe.' } },
  nav: fullCapabilities.nav.filter((entry) => entry.key !== 'fx_ledger'),
}

export const viewerCapabilities: Capabilities = {
  ...emptyCapabilities,
  role: 'viewer',
  permissions: viewKeys,
  modules: { fx_ledger: { state: 'enabled' }, fx_projects: { state: 'available' } },
}

const module_ = (key: string, changes: Partial<Module> = {}): Module => ({
  key,
  core: false,
  requires: [],
  required_by: [],
  workspace_types: ['personal', 'business'],
  state: 'enabled',
  reason: null,
  message: null,
  enabled: true,
  enabled_via: 'manual',
  hidden: false,
  ...changes,
})

export const modules: Module[] = [
  module_('fx_ledger', { core: true, enabled_via: null }),
  module_('budgets', { required_by: ['goals'] }),
  module_('goals', { requires: ['budgets'] }),
  module_('projects', { state: 'available', enabled: false, enabled_via: null }),
  module_('custody', { state: 'unavailable', reason: 'workspace_type', enabled: false, enabled_via: null, workspace_types: ['business'] }),
  module_('assistant', { state: 'unavailable', reason: 'plan', enabled: false, enabled_via: null }),
]

/** Stopped by us for everybody for now: on for the workspace, and out of reach. */
export const pausedModule: Module = module_('budgets', { state: 'unavailable', reason: 'paused', message: 'We are fixing budgets. Your records are safe.' })

export const uiPrefs: UiPrefs = {
  hidden_modules: ['zakat'],
  dashboard_layout: { order: ['fx_balance'], hidden: [] },
  nav_order: ['fx_home'],
  quick_actions: ['fx.expense'],
}

export const members: Member[] = [
  { id: ids.invited, user: null, invited_email: 'mona@example.com', role: viewer, status: 'invited', is_me: false, invite_expires_at: '2026-12-29T08:00:00Z', joined_at: null, created_at: '2026-12-22T08:00:00Z' },
  { id: ids.karim, user: { id: id(3), name: 'Karim Adel', email: 'karim@example.com' }, invited_email: null, role: accountant, status: 'suspended', is_me: false, invite_expires_at: null, joined_at: '2026-12-10T08:00:00Z', created_at: '2026-12-09T08:00:00Z' },
  { id: ids.sara, user: { id: id(2), name: 'Sara Nabil', email: 'sara@example.com' }, invited_email: null, role: member, status: 'active', is_me: false, invite_expires_at: null, joined_at: '2026-12-05T08:00:00Z', created_at: '2026-12-04T08:00:00Z' },
  { id: ids.me, user: { id: ids.user, name: user.name, email: user.email }, invited_email: null, role: owner, status: 'active', is_me: true, invite_expires_at: null, joined_at: '2026-12-01T08:00:00Z', created_at: '2026-12-01T08:00:00Z' },
]

export const invitation: Invitation = {
  workspace: { name: shop.name, type: 'business' },
  invited_email: 'abdo@example.com',
  invited_by: 'Sara Nabil',
  role: member,
  expires_at: '2026-12-29T08:00:00Z',
}

export const devices: Device[] = [
  { id: ids.thisDevice, platform: 'web', name: 'Chrome on Linux', current: true, last_seen_at: '2026-12-22T09:30:00Z', created_at: '2026-12-01T08:00:00Z' },
  { id: ids.phone, platform: 'android', name: 'Pixel 9', current: false, last_seen_at: '2026-12-21T19:05:00Z', created_at: '2026-12-03T08:00:00Z' },
]

export const usage: UsageResult = {
  data: [
    { metric: 'ai_credits', used: 100, limit: 100, period: '2026-12', resets_on: '2027-01-01' },
    { metric: 'storage_bytes', used: 157286400, limit: 1073741824, period: null, resets_on: null },
    { metric: 'members', used: 4, limit: null, period: null, resets_on: null },
  ],
  meta: { plan: { key: 'free', name: 'Free' } },
}

export const activity: Activity[] = [
  { id: id(60), user: { id: ids.user, name: user.name }, action: 'member.invited', subject_type: 'member', subject_id: ids.invited, changes: {}, via_support: false, created_at: '2026-12-22T08:00:00Z' },
  { id: id(61), user: null, action: 'subscription.started', subject_type: 'subscription', subject_id: id(70), changes: {}, via_support: false, created_at: '2026-12-01T08:00:00Z' },
]

export const impersonation: ImpersonationInfo = {
  user: { id: ids.user, name: user.name, email: user.email },
  admin: { id: id(90), name: 'Nour Support' },
  started_at: '2026-12-22T10:00:00Z',
  expires_at: '2026-12-22T11:00:00Z',
}

export const accountDeletion: AccountDeletion = {
  days: 30,
  owned: [{ id: ids.personal, name: 'Home', other_members: 0 }],
  joined: [{ id: ids.shop, name: 'Al Noor Shop' }],
}

export const dataExport: DataExport = {
  id: '01jexport0000000000000000a',
  status: 'ready',
  size: 1_572_864,
  requested_at: '2027-01-10T11:58:00Z',
  ready_at: '2027-01-10T12:00:00Z',
  expires_at: '2027-01-17T12:00:00Z',
}
