import type { AdminAllowance, AdminModule, AdminPlan, AdminSupportNote, AdminUserDetail, AdminWorkspaceDetail } from '#layers/admin/app/types/admin'
import { emptyCapabilities, user as me } from '../../../../tests/fixtures/data'
import { FakeApi, fail, noContent, ok, signedIn, type FakeHandler, type FakeResponse } from '../../../../tests/support/fake-api'
import * as analytics from '../../../analytics/tests/fixtures/analytics'
import * as admin from '../fixtures/admin'

export const RIGHT_CODE = '123456'

/**
 * The API with a super-admin signed in: the endpoints of the panel over the fixtures, with the rules a screen
 * depends on. A change asks for the second factor until POST /auth/2fa/challenge got the right code; starting an
 * impersonation turns the session into the user's.
 */
export class AdminApi extends FakeApi {
  users: AdminUserDetail[] = admin.users
  adminWorkspaces: AdminWorkspaceDetail[] = admin.workspaces
  adminPlans: AdminPlan[] = admin.plans
  /** Empty by default: the pages that need features set admin.modules. */
  modules: AdminModule[] = []
  /** A second factor was proved in the last 15 minutes. */
  recent = true

  constructor(user = { ...me, two_factor_enabled: true }) {
    super(user)
    const list = (rows: unknown[], limit = 25) => ok({ data: rows.slice(0, limit), meta: { next_cursor: null } })
    const bare = <T extends object>(row: T, ...keys: string[]) => Object.fromEntries(Object.entries(row).filter(([key]) => !keys.includes(key)))

    this.read('/admin/session', () => ok({ data: admin.session }))
    this.read('/admin/growth', ({ query }) => ok({ data: analytics.growth(Number(query.get('days') ?? 30)) }))
    this.read('/admin/users/*/activity', () => ok({ data: analytics.userActivity }))
    this.read('/admin/workspaces/*/activity', () => ok({ data: analytics.workspaceActivity }))
    this.read('/admin/feedback/summary', () => ok({ data: admin.feedbackSummary }))
    this.read('/admin/system/failed-tasks', () => ok(admin.failedTasks))
    this.read('/admin/ai', () => ok({ data: admin.claude }))
    this.read('/admin/users/*/ai', () => ok({ data: admin.userClaude }))
    this.read('/admin/users', ({ query }) => {
      const search = (query.get('search') ?? '').toLowerCase()
      const flag = (name: string, value: boolean) => !query.has(`filter[${name}]`) || query.get(`filter[${name}]`) === String(value)
      const found = this.users.filter((row) => `${row.name} ${row.email}`.toLowerCase().includes(search) && flag('suspended', row.suspended) && flag('super_admin', row.super_admin) && flag('verified', row.email_verified))
      return list(found.map((row) => bare(row, 'workspaces', 'devices', 'support_note')))
    })
    this.read('/admin/users/*', (_request, [id]) => this.one(this.users, id))
    this.read('/admin/workspaces', ({ query }) => {
      const plan = query.get('filter[plan_id]')
      const near = (row: AdminWorkspaceDetail) => !row.closed && row.usage.some(({ used, limit }) => limit && used >= limit * 0.85)
      return list(this.adminWorkspaces.filter((row) => (!plan || row.plan.id === plan) && (query.get('filter[near_limit]') !== 'true' || near(row))).map((row) => ({ ...bare(row, 'members', 'usage', 'modules'), near_limits: query.get('filter[near_limit]') === 'true' ? row.usage.filter(({ used, limit }) => limit && used >= limit * 0.85).map(({ metric }) => metric) : null })))
    })
    this.read('/admin/workspaces/*', (_request, [id]) => this.one(this.adminWorkspaces, id))
    this.read('/admin/workspaces/near-limit', () => ok({ data: admin.nearLimit }))
    this.read('/admin/plans', () => ok({ data: this.adminPlans }))
    this.read('/admin/plans/*', (_request, [id]) => this.one(this.adminPlans, id))
    this.read('/admin/plan-options', () => ok({ data: admin.planOptions }))
    this.read('/admin/modules', () => ok({ data: this.modules, meta: { workspaces: 1240 } }))
    this.read('/admin/audit-log', ({ query, headers }) => {
      const language = headers['accept-language'] === 'ar' ? 'ar' : 'en'
      const subject = query.get('filter[subject_id]')
      return list(admin.audit.filter((row) => !subject || row.subject?.id === subject).map((row) => ({ ...row, summary: admin.summaries[row.action]?.[language] ?? row.summary })), Number(query.get('limit') ?? 25))
    })

    const change = (id: string | undefined, changes: Partial<AdminUserDetail>): FakeResponse => {
      this.users = this.users.map((row) => (row.id === id ? { ...row, ...changes } : row))
      return this.one(this.users, id)
    }
    this.write('POST', '/admin/users/*/suspend', (_request, [id]) => change(id, { suspended: true, suspended_at: '2026-12-22T11:00:00Z', devices: [], can: { suspend: false, restore: true, impersonate: false } }))
    this.write('POST', '/admin/users/*/restore', (_request, [id]) => change(id, { suspended: false, suspended_at: null, can: { suspend: true, restore: false, impersonate: true } }))
    this.write('POST', '/admin/users/*/sign-out', (_request, [id]) => {
      const devices = this.users.find((row) => row.id === id)?.devices.length ?? 0
      return ok({ ...(change(id, { devices: [] }).body as object), meta: { devices } })
    })
    this.write('DELETE', '/admin/users/*/devices/*', noContent)
    this.write('PUT', '/admin/users/*/note', ({ body }, [id]) => {
      const note = String(body?.note ?? '').trim()
      return change(id, { support_note: note ? ({ note, updated_by: admin.ref(me), updated_at: '2026-12-22T12:00:00Z' } satisfies AdminSupportNote) : null })
    })

    const give = (id: string | undefined, metric: string | undefined, allowance: AdminAllowance | null): FakeResponse => {
      this.adminWorkspaces = this.adminWorkspaces.map((row) =>
        row.id === id ? { ...row, usage: row.usage.map((usage) => (usage.metric === metric && usage.plan_limit !== null ? { ...usage, allowance, limit: usage.plan_limit + (allowance?.amount ?? 0) } : usage)) } : row)
      return this.one(this.adminWorkspaces, id)
    }
    this.write('PUT', '/admin/workspaces/*/allowances/*', ({ body }, [id, metric]) => give(id, metric, { amount: Number(body?.amount), until: (body?.until as string | null) ?? null, reason: String(body?.reason), given_by: admin.ref(me), given_at: '2026-12-22T12:00:00Z' }))
    this.write('DELETE', '/admin/workspaces/*/allowances/*', (_request, [id, metric]) => give(id, metric, null))

    const pause = (key: string | undefined, value: AdminModule['pause']): FakeResponse => {
      this.modules = this.modules.map((row) => (row.key === key ? { ...row, pause: value } : row))
      const row = this.modules.find((item) => item.key === key)
      return row ? ok({ data: row }) : fail(404, 'not_found')
    }
    this.write('POST', '/admin/modules/*/pause', ({ body }, [key]) => {
      const typed = (body?.message ?? {}) as { ar?: string | null; en?: string | null }
      return pause(key, { since: '2026-12-22T12:00:00Z', by: admin.ref(me), message: { ar: typed.ar || admin.pausedWords.ar, en: typed.en || admin.pausedWords.en } })
    })
    this.write('DELETE', '/admin/modules/*/pause', (_request, [key]) => pause(key, null))
    this.write('POST', '/admin/impersonations', ({ body }) => {
      const target = this.users.find((row) => row.id === body?.user_id)
      if (!target) return fail(404, 'not_found')
      // From here on the session is the user's, on every route.
      this.user = { ...me, id: target.id, name: target.name, email: target.email }
      this.capabilities = Object.fromEntries(this.workspaces.map((workspace) => [workspace.id, emptyCapabilities]))
      this.headers = { 'X-Impersonation': 'active', 'X-Impersonation-Expires-At': new Date(Date.now() + 30 * 60_000).toISOString() }
      const data = { ...admin.startedImpersonation, user: admin.ref(target), expires_at: this.headers['X-Impersonation-Expires-At'] }
      this.on('GET', '/impersonation', () => ok({ data: { user: data.user, admin: data.admin, started_at: data.started_at, expires_at: data.expires_at } }))
      return { status: 201, body: { data } }
    })
    this.on('DELETE', '/impersonation', () => {
      this.user = { ...me, two_factor_enabled: true }
      this.headers = {}
      this.recent = false
      return { status: 204, headers: { 'X-Impersonation-Ended': 'admin' } }
    })
    this.on('POST', '/auth/2fa/challenge', ({ body }) => {
      if (body?.code !== RIGHT_CODE) return fail(422, 'two_factor_invalid')
      this.recent = true
      return ok({ data: signedIn(this.user ?? me) })
    })
  }

  /** A route of the panel: `401` for a guest, `403 impersonation_forbidden` while acting as a user. */
  read(path: string, handler: FakeHandler): this {
    return this.on('GET', path, this.guarded(handler))
  }

  /** The same for a change, which also needs a recent second factor. */
  write(method: string, path: string, handler: FakeHandler | FakeResponse): this {
    const answer: FakeHandler = typeof handler === 'function' ? handler : () => handler
    return this.on(method, path, this.guarded((request, params) => (this.recent ? answer(request, params) : fail(403, 'two_factor_required'))))
  }

  private guarded(handler: FakeHandler): FakeHandler {
    return (request, params) => {
      if (!this.user) return fail(401, 'unauthenticated')
      if (this.headers['X-Impersonation']) return fail(403, 'impersonation_forbidden')
      return handler(request, params)
    }
  }

  private one(rows: { id: string }[], id: string | undefined): FakeResponse {
    const row = rows.find((item) => item.id === id)
    return row ? ok({ data: row }) : fail(404, 'not_found')
  }
}

/** Somebody who is signed in and not a super-admin. */
export function notAdmin(): FakeApi {
  return new FakeApi().on('GET', '/admin/session', fail(403, 'admin_forbidden'))
}
