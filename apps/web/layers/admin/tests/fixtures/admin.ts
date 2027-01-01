import type {
  AdminAuditEntry,
  AdminDevice,
  AdminModule,
  AdminPlan,
  AdminPlanOptions,
  AdminSession,
  AdminUserDetail,
  AdminUserRef,
  AdminWorkspaceDetail,
  AdminWorkspaceModule,
  StartedImpersonation,
} from '#layers/admin/app/types/admin'
import { admin as adminRole, impersonation, member, owner, user as me } from '../../../../tests/fixtures/data'

// Sample answers of the super-admin endpoints. `layers/admin/tests/contract.test.ts` checks every one of them
// against /packages/contracts/openapi/admin.yaml.

const id = (n: number): string => `01jadmin${String(n).padStart(18, '0')}`

export const ids = {
  sara: id(1),
  karim: id(2),
  laila: id(3),
  shop: id(10),
  home: id(11),
  free: id(20),
  pro: id(21),
  trial: id(22),
  browser: id(30),
  phone: id(31),
}

export const ref = ({ id: userId, name, email }: AdminUserRef): AdminUserRef => ({ id: userId, name, email })

export const session: AdminSession = {
  user: ref(me),
  two_factor: { enabled: true, required: true, recent: false },
  sections: ['growth', 'feedback', 'users', 'workspaces', 'plans', 'modules', 'ai', 'announcements', 'system', 'audit_log'],
  impersonation: { minutes: 30, reason_min_length: 10, reason_max_length: 500 },
}

export const devices: AdminDevice[] = [
  { id: ids.browser, platform: 'web', name: 'Chrome on Windows', last_seen_at: '2026-12-22T09:30:00Z', created_at: '2026-12-01T08:00:00Z' },
  { id: ids.phone, platform: 'android', name: 'Pixel 9', last_seen_at: '2026-12-21T19:05:00Z', created_at: '2026-12-03T08:00:00Z' },
]

export const sara: AdminUserDetail = {
  id: ids.sara,
  name: 'Sara Nabil',
  email: 'sara@example.com',
  phone: '+201001234567',
  locale: 'ar',
  display_currency: 'EGP',
  timezone: 'Africa/Cairo',
  email_verified: true,
  email_verified_at: '2026-12-01T08:05:00Z',
  two_factor_enabled: false,
  super_admin: false,
  suspended: false,
  suspended_at: null,
  purge_after: null,
  last_workspace_id: ids.shop,
  created_at: '2026-12-01T08:00:00Z',
  can: { suspend: true, restore: false, impersonate: true },
  workspaces: [
    { id: ids.shop, name: 'متجر النور', type: 'business', role: owner, status: 'active', is_owner: true, closed: false, joined_at: '2026-12-01T08:10:00Z' },
    { id: ids.home, name: 'Old flat (2025)', type: 'personal', role: member, status: 'active', is_owner: false, closed: true, joined_at: '2026-12-02T08:00:00Z' },
  ],
  devices,
  support_note: { note: 'Asked for a logo on the invoice.', updated_by: ref(me), updated_at: '2026-12-20T09:00:00Z' },
}

export const karim: AdminUserDetail = {
  ...sara,
  id: ids.karim,
  name: 'كريم عادل',
  email: 'karim.adel@example.com',
  phone: null,
  email_verified: false,
  email_verified_at: null,
  suspended: true,
  suspended_at: '2026-12-20T12:00:00Z',
  purge_after: null,
  created_at: '2026-12-09T08:00:00Z',
  can: { suspend: false, restore: true, impersonate: false },
  workspaces: [],
  devices: [],
  support_note: null,
}

export const superAdmin: AdminUserDetail = {
  ...sara,
  id: me.id,
  name: me.name,
  email: me.email,
  phone: null,
  two_factor_enabled: true,
  super_admin: true,
  can: { suspend: false, restore: false, impersonate: false },
  workspaces: [],
  support_note: null,
}

export const users: AdminUserDetail[] = [karim, sara, superAdmin]

export const plans: AdminPlan[] = [
  {
    id: ids.free,
    key: 'free',
    name: 'Free',
    is_default: true,
    all_modules: true,
    modules: [],
    limits: { ai_credits: 20, storage_bytes: 157286400, webhook_events: 0, api_requests: 0, members: 5 },
    workspaces_count: 1240,
    created_at: '2026-12-01T08:00:00Z',
    updated_at: '2026-12-01T08:00:00Z',
  },
  {
    id: ids.pro,
    key: 'pro_yearly',
    name: 'Pro',
    is_default: false,
    all_modules: false,
    modules: ['budgets', 'goals'],
    limits: { ai_credits: 500, storage_bytes: 10737418240, webhook_events: 10000, api_requests: null, members: null },
    workspaces_count: 0,
    created_at: '2026-12-05T08:00:00Z',
    updated_at: null,
  },
]

const feature = (key: string, requires: string[] = [], types: ('personal' | 'business')[] = ['personal', 'business'], core = false) => ({ key, core, requires, workspace_types: types })

/** What a plan can be made of once feature modules exist. */
export const planOptions: AdminPlanOptions = {
  metrics: [
    { key: 'ai_credits', period: 'month' },
    { key: 'storage_bytes', period: 'total' },
    { key: 'webhook_events', period: 'month' },
    { key: 'api_requests', period: 'day' },
    { key: 'members', period: 'count' },
  ],
  modules: [feature('transactions', [], ['personal', 'business'], true), feature('budgets'), feature('goals', ['budgets']), feature('vendors', [], ['business'])],
}

const workspaceModule = (key: string, changes: Partial<AdminWorkspaceModule> = {}): AdminWorkspaceModule => ({
  key,
  core: false,
  requires: [],
  required_by: [],
  workspace_types: ['personal', 'business'],
  state: 'enabled',
  reason: null,
  switched_on: true,
  enabled_via: 'onboarding',
  enabled_by: ids.sara,
  enabled_at: '2026-12-01T08:10:00Z',
  ...changes,
})
const off = { switched_on: false, enabled_via: null, enabled_by: null, enabled_at: null } as const

export const shop: AdminWorkspaceDetail = {
  id: ids.shop,
  type: 'business',
  name: 'متجر النور',
  owner: ref(sara),
  base_currency: 'EGP',
  country: 'EG',
  timezone: 'Africa/Cairo',
  locale: 'ar',
  budget_mode: 'category_limit',
  plan: { id: ids.free, key: 'free', name: 'Free' },
  members_count: 2,
  closed: false,
  closed_at: null,
  purge_after: null,
  created_at: '2026-12-01T08:10:00Z',
  members: [
    { id: id(40), user: ref(sara), invited_email: null, role: owner, status: 'active', joined_at: '2026-12-01T08:10:00Z' },
    { id: id(41), user: null, invited_email: 'mona@example.com', role: adminRole, status: 'invited', joined_at: null },
  ],
  usage: [
    { metric: 'ai_credits', used: 20, limit: 20, plan_limit: 20, allowance: null, period: '2026-12', resets_on: '2027-01-01' },
    { metric: 'storage_bytes', used: 52428800, limit: 157286400, plan_limit: 157286400, allowance: null, period: null, resets_on: null },
    { metric: 'webhook_events', used: 0, limit: 0, plan_limit: 0, allowance: null, period: '2026-12', resets_on: '2027-01-01' },
    { metric: 'api_requests', used: 1200, limit: null, plan_limit: null, allowance: null, period: '2026-12-22', resets_on: '2026-12-23' },
    { metric: 'members', used: 2, limit: 5, plan_limit: 5, allowance: null, period: null, resets_on: null },
  ],
  // The state today: no feature module exists yet.
  modules: [],
}

export const home: AdminWorkspaceDetail = {
  ...shop,
  id: ids.home,
  type: 'personal',
  name: 'Old flat (2025)',
  owner: ref(karim),
  members_count: 1,
  closed: true,
  closed_at: '2026-12-15T10:00:00Z',
  purge_after: null,
}

export const workspaces: AdminWorkspaceDetail[] = [shop, home]

/** The modules of a workspace once there are some, in each of their states. */
export const workspaceModules: AdminWorkspaceModule[] = [
  workspaceModule('transactions', { core: true, enabled_via: null, enabled_by: null, enabled_at: null }),
  workspaceModule('budgets', { required_by: ['goals'] }),
  workspaceModule('goals', { requires: ['budgets'] }),
  workspaceModule('forecast', { ...off, state: 'available', requires: ['planning'] }),
  workspaceModule('planning', { ...off, state: 'available' }),
  workspaceModule('assistant', { state: 'unavailable', reason: 'plan' }),
  workspaceModule('zakat', { ...off, state: 'unavailable', reason: 'workspace_type', workspace_types: ['personal'] }),
]

/** What people read when nothing else was typed (`module_paused` of the API's Kernel module). */
export const pausedWords = {
  ar: 'هذه الميزة متوقفة مؤقتاً بينما نصلح شيئاً. ما سجلته محفوظ.',
  en: 'This feature is resting while we fix something. What you recorded is safe.',
}

export const modules: AdminModule[] = [
  { ...feature('transactions', [], ['personal', 'business'], true), required_by: [], plans: ['free', 'pro_yearly'], workspaces_enabled: 1240, pause: null },
  { ...feature('budgets'), required_by: ['goals'], plans: ['free', 'pro_yearly'], workspaces_enabled: 310, pause: null },
  { ...feature('goals', ['budgets']), required_by: [], plans: ['pro_yearly'], workspaces_enabled: 12, pause: null },
  { ...feature('vendors', [], ['business']), required_by: [], plans: [], workspaces_enabled: 0, pause: null },
  { ...feature('time_tracking'), required_by: [], plans: ['free', 'pro_yearly'], workspaces_enabled: 140, pause: { since: '2026-12-22T14:20:00Z', by: ref(me), message: { ar: 'نصلح العداد الآن. وقتك محفوظ.', en: 'We are fixing the timer. Your time is safe.' } } },
]

const entry = (n: number, action: string, summary: string, changes: Partial<AdminAuditEntry>): AdminAuditEntry => ({
  id: id(100 + n),
  admin: ref(me),
  action,
  summary,
  subject: { type: 'workspace', id: ids.shop, label: shop.name },
  changes: {},
  ip: '203.0.113.7',
  user_agent: 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/149.0 Safari/537.36',
  created_at: '2026-12-22T10:00:00Z',
  ...changes,
})

/** `[action, summary in Arabic, summary in English]`, as the API words them in the request language. */
export const summaries: Record<string, { ar: string; en: string }> = {
  'impersonation.stopped': { ar: 'إنهاء الدخول بصفة مستخدم', en: 'Stopped acting as a user' },
  'impersonation.started': { ar: 'بدء الدخول بصفة مستخدم', en: 'Started acting as a user' },
  'workspace.plan_changed': { ar: 'تغيير الباقة', en: 'Plan changed' },
  'workspace.module_enabled': { ar: 'تفعيل ميزة', en: 'Feature switched on' },
  'plan.updated': { ar: 'تعديل باقة', en: 'Plan edited' },
  'module.paused': { ar: 'أُوقفت ميزة عند الجميع', en: 'Feature paused for everyone' },
  'workspace.allowance_given': { ar: 'أُعطيت مساحة العمل أكثر من باقتها', en: 'Workspace given more than its plan' },
  'user.note_changed': { ar: 'تغيّرت ملاحظة الدعم', en: 'Support note changed' },
  'system.task_retried': { ar: 'أُعيدت محاولة مهمة فاشلة', en: 'Failed task tried again' },
  'system.task_removed': { ar: 'حُذفت مهمة فاشلة', en: 'Failed task removed' },
  'announcement.created': { ar: 'أُنشئ إعلان', en: 'Announcement created' },
  'ai.settings_changed': { ar: 'تغيّرت إعدادات Claude', en: 'Claude settings changed' },
  'announcement.updated': { ar: 'تغيّر إعلان', en: 'Announcement changed' },
  'feedback.updated': { ar: 'تغيّرت رسالة من مستخدم', en: 'Message from a user changed' },
  'plan.deleted': { ar: 'حذف باقة', en: 'Plan deleted' },
  'user.suspended': { ar: 'إيقاف مستخدم', en: 'User suspended' },
  'super_admin.granted': { ar: 'منح صفة المشرف العام', en: 'Super-admin granted' },
}
const english = (action: string): string => summaries[action]?.en ?? action

export const audit: AdminAuditEntry[] = [
  entry(1, 'impersonation.stopped', english('impersonation.stopped'), {
    subject: { type: 'user', id: ids.sara, label: sara.email },
    changes: { impersonation: id(90), ended: 'stopped', started_at: '2026-12-22T09:40:00Z', minutes: 12 },
    created_at: '2026-12-22T09:52:00Z',
  }),
  entry(2, 'impersonation.started', english('impersonation.started'), {
    subject: { type: 'user', id: ids.sara, label: sara.email },
    changes: { impersonation: id(90), reason: 'Ticket 1482: she cannot find an invoice', expires_at: '2026-12-22T10:10:00Z' },
    created_at: '2026-12-22T09:40:00Z',
  }),
  entry(3, 'plan.updated', english('plan.updated'), {
    subject: { type: 'plan', id: ids.pro, label: 'pro_yearly' },
    changes: {
      modules: { old: ['*'], new: ['budgets', 'goals'] },
      limits: { old: { ai_credits: 100, storage_bytes: 1073741824, members: 5 }, new: { ai_credits: 500, storage_bytes: 1073741824, members: null } },
    },
    created_at: '2026-12-21T15:00:00Z',
  }),
  entry(4, 'workspace.module_enabled', english('workspace.module_enabled'), { changes: { module: 'goals', changed: ['budgets', 'goals'] }, created_at: '2026-12-21T14:00:00Z' }),
  entry(5, 'workspace.plan_changed', english('workspace.plan_changed'), { changes: { plan: { old: 'free', new: 'pro_yearly' } }, created_at: '2026-12-21T13:00:00Z' }),
  entry(6, 'plan.deleted', english('plan.deleted'), { subject: { type: 'plan', id: ids.trial, label: 'trial' }, changes: { name: 'Trial' }, created_at: '2026-12-20T13:00:00Z' }),
  entry(7, 'user.suspended', english('user.suspended'), {
    subject: { type: 'user', id: ids.karim, label: karim.email },
    changes: { reason: 'Chargeback fraud', devices: 2 },
    created_at: '2026-12-20T12:00:00Z',
  }),
  entry(8, 'super_admin.granted', english('super_admin.granted'), { admin: null, subject: { type: 'user', id: me.id, label: me.email }, ip: null, user_agent: null, created_at: '2026-12-01T08:30:00Z' }),
]

/** What can be changed for everybody, for one workspace and for one user since the panel was first made. */
export const laterAudit: AdminAuditEntry[] = [
  entry(20, 'module.paused', english('module.paused'), { subject: { type: 'module', id: 'time_tracking', label: 'time_tracking' }, changes: { message: { en: 'We are fixing the timer.' } } }),
  entry(21, 'workspace.allowance_given', english('workspace.allowance_given'), { changes: { metric: 'storage_bytes', amount: 1610612736, until: null, reason: 'Scans' } }),
  entry(22, 'user.note_changed', english('user.note_changed'), { subject: { type: 'user', id: ids.sara, label: sara.email }, changes: { removed: true } }),
  entry(23, 'system.task_retried', english('system.task_retried'), { subject: null, changes: { count: 4 } }),
  entry(24, 'announcement.updated', english('announcement.updated'), {
    subject: { type: 'announcement', id: id(220), label: 'Invoices are here' },
    changes: { audience: { old: 'all', new: 'freelance' }, text_ar: { old: null, new: 'الفواتير وصلت' }, ends_at: { old: '2026-12-31T22:00:00Z', new: null }, is_published: { old: false, new: true } },
  }),
  entry(26, 'system.task_removed', english('system.task_removed'), { subject: null, changes: { task: 'send_queued_notifications:VerifyEmailNotification' } }),
  entry(27, 'announcement.created', english('announcement.created'), {
    subject: { type: 'announcement', id: id(221), label: 'Invoices are here' },
    changes: {
      text_ar: { old: null, new: null },
      text_en: { old: null, new: 'Invoices are here' },
      audience: { old: null, new: 'company' },
      opens: { old: null, new: '/app/invoices' },
      starts_at: { old: null, new: '2026-12-31T22:00:00Z' },
      ends_at: { old: null, new: null },
    },
  }),
  entry(28, 'ai.settings_changed', english('ai.settings_changed'), { subject: null, changes: { monthly_limit_micros: { old: null, new: 62_500_000 }, is_enabled: { old: false, new: true } } }),
  entry(25, 'feedback.updated', english('feedback.updated'), { subject: { type: 'feedback', id: id(200), label: 'The invoice PDF does not open' }, changes: { status: { old: 'new', new: 'planned' } } }),
]

export const startedImpersonation: StartedImpersonation = {
  ...impersonation,
  user: ref(sara),
  redirect_to: '/app',
}

/** GET /admin/feedback/summary, GET /admin/ai and GET /admin/users/{id}/ai, whole: what the panel's own pages read of them is in types/overview.ts. */
export const feedbackSummary = {
  counts: { new: 4, planned: 7, done: 19, declined: 5 },
  /** One of the new ones was answered. */
  waiting: 3,
  newest_new: { id: id(200), title: 'The invoice PDF does not open on my phone', kind: 'bug' as const },
}
export const nearLimit = { workspaces: 4, metrics: [{ metric: 'ai_credits', workspaces: 3 }, { metric: 'storage_bytes', workspaces: 1 }] }
export const failedTasks = {
  data: [{ id: '019b4c1e-6a51-7c1e-9d2f-3b1f6f0c2a11', key: 'send_queued_notifications:VerifyEmailNotification', failed_at: '2026-12-22T08:30:00Z', attempts: 3, reason: 'mail', exception: 'TransportException', can_retry: true }],
  meta: { next_cursor: '1', total: 2 },
}
export const claude = {
  settings: { is_enabled: true, monthly_limit_micros: 60_000_000 as number | null, is_paused: false, paused_because: null as 'off' | 'limit' | null, counted_micros: null as number | null },
  is_configured: true,
  month: '2026-12',
  total: { cost_micros: 41_800_000, calls: 4120, messages: 3460, people: 286, failed: 45, unpriced_calls: 0 },
  days: [{ date: '2026-12-01', cost_micros: 620_000, calls: 51 }],
  kinds: [{ kind: 'assistant', cost_micros: 41_800_000, calls: 4120 }],
  failures: [{ reason: 'timeout', count: 45 }],
  workspaces: [],
}
export const userClaude = { month: '2026-12', calls: 212, cost_micros: 3_100_000, has_agreed: true }
