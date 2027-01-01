import type { AdminAi, AdminAiSettings } from '#layers/ai/app/types/ai'
import { ok } from '../../../../tests/support/fake-api'
import { AdminApi } from '../../../admin/tests/support/admin-api'
import { december, quiet } from '../fixtures/admin-ai'

/** The panel's side of /packages/contracts/openapi/ai.yaml, in December 2026. */
export class AdminAiApi extends AdminApi {
  settings: AdminAiSettings
  month: AdminAi

  constructor(changes: Partial<AdminAi> = {}) {
    super()
    this.month = { ...december, ...changes }
    this.settings = this.month.settings
    this.read('/admin/ai', ({ query }) => ok({ data: { ...(query.get('month') ? { ...quiet, month: query.get('month') } : this.month), settings: this.settings } }))
    this.write('PATCH', '/admin/ai/settings', ({ body }) => {
      const next = { ...this.settings, ...(body as Partial<AdminAiSettings>) }
      const counted = this.settings.counted_micros ?? this.month.total.cost_micros
      const because = !next.is_enabled ? 'off' : next.monthly_limit_micros !== null && next.monthly_limit_micros <= counted ? 'limit' : null
      return ok({ data: (this.settings = { ...next, is_paused: because !== null, paused_because: because }) })
    })
  }
}
