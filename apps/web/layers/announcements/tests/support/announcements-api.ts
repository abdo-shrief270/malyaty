import type { AdminAnnouncement, Announcement } from '#layers/announcements/app/types/announcements'
import { fail, noContent, ok, type FakeApi } from '../../../../tests/support/fake-api'
import * as admin from '../../../admin/tests/fixtures/admin'
import { AdminApi } from '../../../admin/tests/support/admin-api'
import * as data from '../fixtures/announcements'

/** The app's side of /packages/contracts/openapi/announcements.yaml. Closing one brings up the next. */
export function withAnnouncements<T extends FakeApi>(api: T, showing: Announcement[] = [data.current]): T & { showing: Announcement[] } {
  const state = Object.assign(api, { showing })
  const note = (id: string | undefined, closes: boolean) => {
    if (!api.user) return fail(401, 'unauthenticated')
    if (api.headers['X-Impersonation']) return fail(403, 'impersonation_forbidden')
    if (!state.showing.some((item) => item.id === id)) return fail(404, 'not_found')
    if (closes) state.showing = state.showing.filter((item) => item.id !== id)
    return noContent()
  }
  api.on('GET', '/announcements/current', () => (api.user ? ok({ data: state.showing[0] ?? null }) : fail(401, 'unauthenticated')))
  api.on('POST', '/announcements/*/seen', (_request, [id]) => note(id, false))
  api.on('POST', '/announcements/*/close', (_request, [id]) => note(id, true))
  return state
}

/** The panel's side. */
export class AdminAnnouncementsApi extends AdminApi {
  announcements: AdminAnnouncement[] = data.announcements

  constructor() {
    super()
    this.read('/admin/session', () => ok({ data: { ...admin.session, sections: [...new Set([...admin.session.sections, 'announcements', 'system'])] } }))
    const stateOf = (item: AdminAnnouncement): AdminAnnouncement['state'] => {
      const now = new Date().toISOString()
      if (!item.is_published) return 'draft'
      if (item.ends_at && item.ends_at <= now) return 'ended'
      return item.starts_at && item.starts_at > now ? 'planned' : 'showing'
    }
    const saved = (item: AdminAnnouncement): AdminAnnouncement => {
      const next = { ...item, published_at: item.is_published ? (item.published_at ?? new Date().toISOString()) : null }
      return { ...next, state: stateOf(next) }
    }
    let made = 50
    this.read('/admin/announcements', () => ok({ data: this.announcements, meta: { next_cursor: null } }))
    this.write('POST', '/admin/announcements', ({ body }) => {
      const item = saved({ ...data.announcements[0]!, opens: null, ...(body as Partial<AdminAnnouncement>), id: `01J9ZQ7K8M3N5P6R7S8TAN${String(++made).padStart(4, '0')}` })
      this.announcements = [item, ...this.announcements]
      return { status: 201, body: { data: item } }
    })
    this.write('PATCH', '/admin/announcements/*', ({ body }, [id]) => {
      const { ends_now: endsNow, ...changes } = body as Partial<AdminAnnouncement> & { ends_now?: true }
      if (endsNow && !this.announcements.find((item) => item.id === id)?.is_published) return fail(422, 'validation_failed', { fields: { ends_now: ['A draft does not show.'] } })
      this.announcements = this.announcements.map((item) => (item.id === id ? saved({ ...item, ...changes, ...(endsNow && { ends_at: new Date().toISOString() }) }) : item))
      const item = this.announcements.find((other) => other.id === id)
      return item ? ok({ data: item }) : fail(404, 'not_found')
    })
    this.write('DELETE', '/admin/announcements/*', (_request, [id]) => {
      if (!this.announcements.some((item) => item.id === id)) return fail(404, 'not_found')
      this.announcements = this.announcements.filter((item) => item.id !== id)
      return noContent()
    })
  }
}
