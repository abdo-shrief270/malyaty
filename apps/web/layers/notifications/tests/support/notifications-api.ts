import * as shell from '../../../../tests/fixtures/data'
import { fail, noContent, ok, type FakeRequest, type FakeResponse } from '../../../../tests/support/fake-api'
import { ScheduledApi } from '../../../scheduled/tests/support/scheduled-api'
import type { AppNotification, NotificationPreferences, PreferencesChange, PushConfig, PushDevice } from '../../app/types/notifications'
import * as data from '../fixtures/notifications'

const languageOf = ({ headers }: FakeRequest): 'ar' | 'en' => (headers['accept-language'] === 'en' ? 'en' : 'ar')

/** The routes of /packages/contracts/openapi/notifications.yaml over lists in memory: enough of the rules for the screens. */
export class NotificationsApi extends ScheduledApi {
  /** By workspace; the texts in the language of the request, as the API does it. */
  told: Record<string, (language: 'ar' | 'en') => AppNotification[]> = { [shell.ids.personal]: data.notifications, [shell.ids.shop]: () => [] }
  read = new Map<string, string>()
  preferences: Record<string, NotificationPreferences> = {}
  config: PushConfig = data.pushConfig
  /** Whose they are is told by the user who is signed in. */
  devices: Record<string, PushDevice[]> = { [shell.ids.user]: [data.phone] }
  size = 25
  private added = 500

  constructor() {
    super()
    this.on('GET', '/notifications', (request) => {
      const all = this.list(request)
      const at = Number(request.query.get('cursor') ?? 0)
      return ok({ data: all.slice(at, at + this.size), meta: { next_cursor: at + this.size < all.length ? String(at + this.size) : null, unread: this.unread(request) } })
    })
    this.on('GET', '/notifications/summary', (request) => ok({ data: { unread: this.unread(request) } }))
    this.on('POST', '/notifications/*/read', (request, [id]) => {
      if (!this.list(request).some((item) => item.id === id)) return fail(404, 'not_found')
      if (!this.headers['X-Impersonation']) this.read.set(id!, '2026-12-22T09:00:00Z')
      return ok({ data: this.list(request).find((item) => item.id === id) })
    })
    this.on('POST', '/notifications/read-all', (request) => {
      const all = this.list(request)
      const from = request.body?.up_to ? all.findIndex((item) => item.id === request.body?.up_to) : 0
      if (!this.headers['X-Impersonation']) for (const item of all.slice(from)) this.read.set(item.id, '2026-12-22T09:00:00Z')
      return ok({ data: { unread: this.unread(request) } })
    })

    const chosen = (request: FakeRequest): NotificationPreferences => {
      const words = data.preferences(languageOf(request))
      const kept = this.preferences[request.headers['x-workspace-id']!] ?? words
      return { ...kept, groups: kept.groups.map((group, index) => ({ ...words.groups[index]!, push: group.push, email: group.email })) }
    }
    this.on('GET', '/notification-preferences', (request) => ok({ data: chosen(request) }))
    this.on('PUT', '/notification-preferences', (request) => {
      const before = chosen(request)
      const body = (request.body ?? {}) as PreferencesChange
      const now = {
        ...before,
        groups: before.groups.map((group) => ({ ...group, ...body.groups?.find(({ key }) => key === group.key) })),
        days_before: body.days_before ?? before.days_before,
        digests: { ...before.digests, ...body.digests },
      }
      this.preferences[request.headers['x-workspace-id']!] = now
      return ok({ data: now })
    })

    const mine = (answer: (id: string) => FakeResponse) => (_request: FakeRequest, [id]: string[]) => (this.myDevices().some((device) => device.id === id) ? answer(id!) : fail(404, 'not_found'))
    this.on('GET', '/push-config', () => ok({ data: this.config }))
    this.on('GET', '/push-devices', () => ok({ data: this.myDevices() }))
    this.on('POST', '/push-devices', () => {
      // One address for each session.
      if (!this.config.web) return fail(409, 'push_unavailable')
      const device = { ...data.thisComputer, id: `01jpush${String(++this.added).padStart(19, '0')}` }
      this.devices[this.user!.id] = [device, ...this.myDevices().filter((one) => !one.is_current)]
      return ok({ data: device })
    })
    this.on('DELETE', '/push-devices/*', mine((id) => {
      this.devices[this.user!.id] = this.myDevices().filter((device) => device.id !== id)
      return noContent()
    }))
    this.on('POST', '/push-devices/*/test', mine(() => ({ status: 202 })))
  }

  myDevices(): PushDevice[] {
    return this.devices[this.user!.id] ?? []
  }

  /** Something new, which nobody has read. */
  add(id: string, title: string, workspace = shell.ids.personal): void {
    const before = this.told[workspace]!
    this.told[workspace] = (language) => [data.notification(id, title, { created_at: '2026-12-22T08:30:00Z', read_at: null }), ...before(language)]
  }

  private list(request: FakeRequest): AppNotification[] {
    const all = this.told[request.headers['x-workspace-id']!]?.(languageOf(request)) ?? []
    return all.map((item) => ({ ...item, read_at: item.read_at ?? this.read.get(item.id) ?? null }))
  }

  private unread(request: FakeRequest): number {
    return this.list(request).filter((item) => !item.read_at).length
  }
}
