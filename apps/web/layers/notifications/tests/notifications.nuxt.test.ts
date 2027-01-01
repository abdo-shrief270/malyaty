import { mockNuxtImport } from '@nuxt/test-utils/runtime'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useNotificationCountReset, useRouter, useWorkspaces } from '#imports'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import * as scheduled from '../../scheduled/tests/fixtures/scheduled'
import { arrive, go, holdAnswers, loseAnswers, onFixtureDay, openPage, toShop } from '../../transactions/tests/support/view'
import * as data from './fixtures/notifications'
import { NotificationsApi } from './support/notifications-api'

// The bell, the list, and the page a tap on a push leads to.
const { hardNavigate } = vi.hoisted(() => ({ hardNavigate: vi.fn() }))
mockNuxtImport('hardNavigate', () => hardNavigate)

isolateTests()
beforeEach(onFixtureDay)
// The minute between two questions outlives a test.
beforeEach(() => useNotificationCountReset()())
let visibility: DocumentVisibilityState = 'visible'
beforeEach(() => {
  visibility = 'visible'
  vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => visibility)
})
afterEach(() => vi.restoreAllMocks())

const { ids } = data
type View = Awaited<ReturnType<typeof openPage>>
const row = (view: View, id: string) => view.wrapper.get(`[data-notification-id="${id}"]`)
const words = (view: View, id: string) => row(view, id).text().replace(/\u00a0/g, ' ').replace(/\s+/g, ' ')
const inGroup = (view: View, key: string) => view.get(`notifications-${key}`).findAll('[data-notification-id]').map((item) => item.attributes('data-notification-id'))
const tap = (view: View, id: string) => view.click(row(view, id).get('[data-testid="notification-open"]').element)
const bell = (view: View) => (view.has('bell-count') ? view.text('bell-count') : null)
const summaries = (api: NotificationsApi) => api.calls('GET', '/notifications/summary').length
async function show(state: DocumentVisibilityState): Promise<void> {
  visibility = state
  document.dispatchEvent(new Event('visibilitychange'))
  await settle()
}
const later = (seconds: number) => vi.setSystemTime(Date.now() + seconds * 1000)

describe('the bell', () => {
  it('is on every page with the number, and says it', async () => {
    const view = await openPage('/en/app/accounts', new NotificationsApi())
    expect(bell(view)).toBe('2')
    expect(view.get('bell').attributes()).toMatchObject({ 'aria-label': 'Notifications, not read: 2', href: '/en/app/notifications' })
  })

  it('stops counting at 99, and shows no number for nothing', async () => {
    const api = new NotificationsApi()
    api.on('GET', '/notifications/summary', { body: { data: { unread: 100 } } })
    const view = await openPage('/app', api)
    expect(bell(view)).toBe('99+')
    expect(view.get('bell').attributes('aria-label')).toBe('الإشعارات، غير المقروء: 100')
    await toShop()
    api.on('GET', '/notifications/summary', { body: { data: { unread: 0 } } })
    await useWorkspaces().open(shell.ids.personal)
    await settle()
    expect(bell(view)).toBeNull()
  })

  it('asks when the app comes to the front, once a minute at most, and never in the background', async () => {
    const api = new NotificationsApi()
    const view = await openPage('/en/app/accounts', api)
    expect(summaries(api)).toBe(1)
    await show('hidden')
    await show('visible')
    expect(summaries(api)).toBe(1)
    await show('hidden')
    later(61)
    api.add('01jnote0000000000000000099', 'New')
    await settle()
    expect(summaries(api)).toBe(1)
    await show('visible')
    expect(summaries(api)).toBe(2)
    expect(bell(view)).toBe('3')
  })

  it('asks again by itself after a minute while the app is open', async () => {
    const api = new NotificationsApi()
    const timers = vi.spyOn(globalThis, 'setTimeout')
    await openPage('/en/app/accounts', api)
    const minute = timers.mock.calls.filter(([, wait]) => wait! > 59_000 && wait! <= 60_000)
    expect(minute).toHaveLength(1)
    await (minute[0]![0] as () => Promise<void>)()
    expect(summaries(api)).toBe(2)
  })

  it('counts for the open workspace, also when the answer of the one before is late', async () => {
    const api = new NotificationsApi()
    const view = await openPage('/en/app/accounts', api)
    const held = holdAnswers('GET', '/notifications/summary')
    later(61)
    await show('visible')
    held.stop()
    await toShop()
    expect(bell(view)).toBeNull()
    await held.release()
    expect(bell(view)).toBeNull()
    expect(api.calls('GET', '/notifications/summary').at(-1)!.headers['x-workspace-id']).toBe(shell.ids.shop)
  })

  it('is not there without a workspace', async () => {
    const api = new NotificationsApi()
    api.workspaces = []
    const view = await openPage('/en/app/settings/profile', api)
    expect(view.has('bell')).toBe(false)
    expect(view.wrapper.find('[data-settings-key="notifications"]').exists()).toBe(false)
    expect(summaries(api)).toBe(0)
  })
})

describe('the list', () => {
  it('has today and earlier, with the amount and when', async () => {
    const view = await openPage('/en/app/notifications', new NotificationsApi())
    expect(inGroup(view, 'today')).toEqual([ids.rent, ids.invoice])
    expect(inGroup(view, 'earlier')).toEqual([ids.internet, ids.mona, ids.salary, ids.fridge, ids.gone])
    expect(words(view, ids.rent)).toMatch(/Not read: ?Rent is due today.*EGP ?6,500 ?09:00/)
    expect(words(view, ids.internet)).toMatch(/^Internet is due tomorrow.*Yesterday$/)
    expect(words(view, ids.salary)).toContain('+25,000')
    expect(words(view, ids.fridge)).toContain('18 Dec')
    // The amount goes through the component that hides them.
    expect(row(view, ids.rent).find('[data-testid="money"]').exists()).toBe(true)
  })

  it('is in Arabic, as the API says it', async () => {
    const view = await openPage('/app/notifications', new NotificationsApi())
    expect(words(view, ids.rent)).toMatch(/غير مقروء: ?الإيجار مستحق اليوم/)
    expect(words(view, ids.mona)).toContain('أمس')
    expect(view.get('read-all').text()).toBe('تعليم الكل كمقروء')
  })

  it('marks one as read with a tap and opens what it is about', async () => {
    const api = new NotificationsApi()
    const view = await openPage('/en/app/notifications', api)
    const link = row(view, ids.rent).get('a')
    expect(link.attributes('href')).toBe(`/en/app/scheduled/${scheduled.ids.rent}`)
    await tap(view, ids.rent)
    expect(api.calls('POST', `/notifications/${ids.rent}/read`)).toHaveLength(1)
    expect(row(view, ids.rent).attributes('data-unread')).toBe('false')
    expect(bell(view)).toBe('1')
    // One that was read already is only opened.
    await tap(view, ids.internet)
    expect(api.calls('POST', `/notifications/${ids.internet}/read`)).toHaveLength(0)
  })

  it('keeps the number right when the page is left before the answer', async () => {
    const view = await openPage('/en/app/notifications', new NotificationsApi())
    const held = holdAnswers('POST', `/notifications/${ids.rent}/read`)
    await tap(view, ids.rent)
    await go('/en/app/accounts')
    expect(bell(view)).toBe('2')
    await held.release()
    expect(bell(view)).toBe('1')
  })

  it.each([['/en/app', 'en'], ['/app', 'ar']] as const)('opens the plan of the month a limit belongs to, under %s', async (prefix, language) => {
    const api = new NotificationsApi()
    const notice = data.budgetNotice(language, '2026-11')
    api.told[shell.ids.personal] = () => [notice]
    const view = await openPage(`${prefix}/notifications`, api)
    expect(words(view, notice.id)).toContain(notice.title)
    expect(row(view, notice.id).find('svg.lucide-gauge').exists()).toBe(true)
    expect(row(view, notice.id).get('a').attributes('href')).toBe(`${prefix}/budgets?month=2026-11`)
    await tap(view, notice.id)
    expect(api.calls('POST', `/notifications/${notice.id}/read`)).toHaveLength(1)
  })

  it('only marks one of a kind it does not know, and one without anything to open', async () => {
    const api = new NotificationsApi()
    const strange = data.notification('01jnote0000000000000000050', 'Budget is used up', { type: 'budget.over', icon: 'sparkles', tone: 'strange' as 'neutral', target: { kind: 'budget', id: ids.rent }, created_at: '2026-12-22T07:00:00Z', read_at: null })
    const gone = { ...data.notifications().at(-1)!, read_at: null }
    api.told[shell.ids.personal] = () => [strange, gone]
    const view = await openPage('/en/app/notifications', api)
    expect(row(view, strange.id).find('svg').exists()).toBe(true)
    for (const { id } of [strange, gone]) {
      expect(row(view, id).find('a').exists()).toBe(false)
      await tap(view, id)
      expect(row(view, id).find('button').exists()).toBe(false)
    }
    expect(words(view, gone.id)).toContain('This is not available any more')
    expect(bell(view)).toBeNull()
    expect(view.path()).toBe('/en/app/notifications')
  })

  it('marks all up to the newest one on screen', async () => {
    const api = new NotificationsApi()
    const view = await openPage('/en/app/notifications', api)
    api.add('01jnote0000000000000000099', 'Came meanwhile')
    await view.press('read-all')
    expect(api.calls('POST', '/notifications/read-all').map(({ body }) => body)).toEqual([{ up_to: ids.rent }])
    // The new one is not read, so it is shown at once.
    expect(inGroup(view, 'today')).toEqual(['01jnote0000000000000000099', ids.rent, ids.invoice])
    expect(view.wrapper.findAll('[data-unread="true"]')).toHaveLength(1)
    expect(bell(view)).toBe('1')
    await view.press('read-all')
    expect(view.has('read-all')).toBe(false)
    expect(document.activeElement).not.toBe(document.body)
  })

  it('says so when marking all fails', async () => {
    const api = new NotificationsApi()
    const view = await openPage('/en/app/notifications', api)
    api.on('POST', '/notifications/read-all', fail(429, 'rate_limited'))
    await view.press('read-all')
    expect(view.toasts()).toContain('Too many attempts')
    expect(view.wrapper.findAll('[data-unread="true"]')).toHaveLength(2)
  })

  it('asks again when the answer got lost', async () => {
    const view = await openPage('/en/app/notifications', new NotificationsApi())
    const lost = loseAnswers('POST', '/notifications/read-all')
    await view.press('read-all')
    lost.stop()
    expect(view.toasts()).toContain('We got no answer')
    expect(view.wrapper.findAll('[data-unread="true"]')).toHaveLength(0)
  })

  it('marks nothing while support looks', async () => {
    const api = new NotificationsApi()
    api.headers = { 'X-Impersonation': 'active', 'X-Impersonation-Expires-At': '2026-12-22T10:00:00Z' }
    const view = await openPage('/en/app/notifications', api)
    await tap(view, ids.rent)
    await view.press('read-all')
    expect(view.wrapper.findAll('[data-unread="true"]')).toHaveLength(2)
    expect(bell(view)).toBe('2')
    expect(view.has('push-offer')).toBe(false)
  })

  it('shows what came while it was open, without losing the pages below', async () => {
    const api = new NotificationsApi()
    api.size = 3
    const view = await openPage('/en/app/notifications', api)
    await view.press('load-more')
    expect(view.wrapper.findAll('[data-notification-id]')).toHaveLength(6)
    await show('hidden')
    later(61)
    api.add('01jnote0000000000000000099', 'Just now')
    await show('visible')
    expect(view.wrapper.findAll('[data-notification-id]')).toHaveLength(7)
    expect(inGroup(view, 'today')[0]).toBe('01jnote0000000000000000099')
  })

  it('has its empty state', async () => {
    const api = new NotificationsApi()
    api.told[shell.ids.personal] = () => []
    const view = await openPage('/en/app/notifications', api)
    expect(view.text('empty-state')).toContain('Nothing yet.')
    expect(view.has('read-all')).toBe(false)
  })

  it('can be tried again', async () => {
    const down = new NotificationsApi()
    const works = down.told
    down.on('GET', '/notifications', fail(503, 'server_error'))
    const other = await openPage('/app/notifications', down)
    expect(other.has('error-state')).toBe(true)
    down.on('GET', '/notifications', { body: { data: works[shell.ids.personal]!('ar'), meta: { next_cursor: null, unread: 2 } } })
    await other.retry()
    expect(inGroup(other, 'today')).toHaveLength(2)
  })
})

describe('the page a push leads to', () => {
  const target = { kind: 'scheduled_item', id: scheduled.ids.rent }
  const at = (query: Record<string, string>) => `/en/app/notifications/open?${new URLSearchParams(query)}`

  it('opens what it is about and marks it as read, in place of itself', async () => {
    const api = new NotificationsApi()
    const view = await openPage(at({ workspace: shell.ids.personal, notification: ids.rent, ...target }), api)
    await arrive(`/en/app/scheduled/${target.id}`)
    expect(api.calls('POST', `/notifications/${ids.rent}/read`)).toHaveLength(1)
    expect(bell(view)).toBe('1')
  })

  it('opens the plan of a month', async () => {
    await openPage(at({ workspace: shell.ids.personal, notification: ids.budget, kind: 'budget_month', id: '2026-11' }), new NotificationsApi())
    await arrive('/en/app/budgets?month=2026-11')
  })

  it('goes to the workspace first, with the month of a plan too', async () => {
    const view = await openPage('/en/app/accounts', new NotificationsApi())
    await useRouter().push(at({ workspace: shell.ids.shop, kind: 'budget_month', id: '2026-11' }))
    await arrive('/en/app/budgets?month=2026-11')
    expect(view.text('current-workspace')).toBe('Al Noor Shop')
  })

  it('goes to the workspace first, and asks for nothing in the wrong one', async () => {
    const api = new NotificationsApi()
    const view = await openPage('/en/app/accounts', api)
    const replaced = vi.spyOn(useRouter(), 'replace')
    await useRouter().push(at({ workspace: shell.ids.shop, notification: ids.rent, ...target }))
    await arrive(`/en/app/scheduled/${target.id}`)
    expect(replaced).toHaveBeenCalled()
    expect(view.text('current-workspace')).toBe('Al Noor Shop')
    for (const path of [`/notifications/${ids.rent}/read`, `/scheduled-items/${target.id}`]) {
      const calls = [...api.calls('POST', path), ...api.calls('GET', path)]
      expect(calls.map((call) => call.headers['x-workspace-id'])).toEqual([shell.ids.shop])
    }
  })

  it('stays out of a workspace somebody is not in, and says so', async () => {
    const api = new NotificationsApi()
    const view = await openPage(at({ workspace: ids.gone, notification: ids.rent, ...target }), api)
    await arrive('/en/app/notifications')
    expect(view.toasts()).toContain('a workspace you are not in any more')
    expect(view.text('current-workspace')).toBe('Home')
    expect(api.calls('POST', `/notifications/${ids.rent}/read`)).toHaveLength(0)
  })

  it.each([{}, { workspace: shell.ids.personal }, { workspace: shell.ids.personal, kind: 'https://evil.example', id: '../..' }])('leads to the list for %j', async (query) => {
    await openPage(at(query as Record<string, string>), new NotificationsApi())
    await arrive('/en/app/notifications')
  })
})
