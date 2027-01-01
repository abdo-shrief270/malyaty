import { mockNuxtImport } from '@nuxt/test-utils/runtime'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { usePush, usePushReset, useSession } from '#imports'
import * as shell from '../../../tests/fixtures/data'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, settle } from '../../../tests/support/nuxt'
import { go, loseAnswers, onFixtureDay, openPage } from '../../transactions/tests/support/view'
import * as data from './fixtures/notifications'
import { FakeBrowser } from './support/browser'
import { NotificationsApi } from './support/notifications-api'

// Push in the browser: what is offered when, what the API is told, and that nobody gets what is somebody else's.
const { hardNavigate } = vi.hoisted(() => ({ hardNavigate: vi.fn() }))
mockNuxtImport('hardNavigate', () => hardNavigate)

isolateTests()
let browser: FakeBrowser
let agent = ''
beforeEach(() => {
  onFixtureDay()
  usePushReset()('user')
  browser = new FakeBrowser()
  agent = navigator.userAgent
})
afterEach(() => {
  browser.leave()
  setAgent(agent)
  vi.restoreAllMocks()
})
const setAgent = (value: string): void => void Object.defineProperty(navigator, 'userAgent', { configurable: true, value })

const list = '/en/app/notifications'
const registered = (api: NotificationsApi) => api.calls('POST', '/push-devices').map(({ body }) => body)
const removed = (api: NotificationsApi) => api.requests.filter(({ method, path }) => method === 'DELETE' && path.startsWith('/push-devices/')).map(({ path }) => path.split('/').at(-1))
const mark = () => JSON.parse(window.localStorage.getItem('notifications:push') ?? 'null') as Record<string, unknown> | null
/** This browser as an earlier visit left it: on, for the user of the fixtures. */
function wasOn(api: NotificationsApi, changes: Record<string, unknown> = {}) {
  const current = browser.subscribed()
  api.devices[shell.ids.user] = [data.thisComputer, data.phone]
  window.localStorage.setItem('notifications:push', JSON.stringify({ user: shell.ids.user, device: data.ids.computer, endpoint: current.endpoint, language: 'en', ...changes }))
  return current
}

describe('the offer', () => {
  it('asks the browser only after a tap, and tells the API where it is', async () => {
    const api = new NotificationsApi()
    const view = await openPage(list, api)
    expect(view.text('push-offer')).toContain('Amounts are never shown on a locked screen')
    expect(browser.asked + browser.subscribes).toBe(0)
    await view.press('push-on')
    expect(browser.asked).toBe(1)
    expect(registered(api)).toEqual([{ kind: 'web', endpoint: 'https://push.example/1', keys: { p256dh: 'p256dh-key', auth: 'auth-key' }, language: 'en' }])
    expect(view.has('push-offer')).toBe(false)
    expect(view.toasts()).toContain('Reminders come to this device now.')
  })

  it('stays away once it was closed', async () => {
    const view = await openPage('/app/notifications', new NotificationsApi())
    expect(view.text('push-offer')).toContain('استقبل التذكيرات على هذا الجهاز')
    await view.press('push-dismiss')
    expect(view.has('push-offer')).toBe(false)
    await go('/app/accounts')
    await go('/app/notifications')
    expect(view.has('push-offer')).toBe(false)
  })

  it('says how to allow it when the browser says no, and no more at the next visit', async () => {
    browser.answer = 'denied'
    const api = new NotificationsApi()
    const view = await openPage(list, api)
    await view.press('push-on')
    expect(view.text('push-offer')).toContain('Open the settings beside the address')
    expect(view.has('push-on')).toBe(false)
    expect(registered(api)).toEqual([])
    await go('/en/app/accounts')
    await go(list)
    expect(view.has('push-offer')).toBe(false)
  })

  it('stays when the question was only closed', async () => {
    browser.answer = 'default'
    const view = await openPage(list, new NotificationsApi())
    await view.press('push-on')
    expect(view.has('push-on')).toBe(true)
    expect(browser.current).toBeNull()
  })

  it.each([
    ['the server has no keys', (api: NotificationsApi) => (api.config = data.nothingSetUp)],
    ['the server does not say', (api: NotificationsApi) => api.on('GET', '/push-config', fail(503, 'server_error'))],
    ['the browser cannot do it', () => vi.stubGlobal('PushManager', undefined) && Reflect.deleteProperty(window, 'PushManager')],
  ])('is not made when %s', async (_name, change) => {
    const api = new NotificationsApi()
    change(api)
    const view = await openPage(list, api)
    expect(view.has('push-offer')).toBe(false)
  })

  it('leads to installing the app on an iPhone', async () => {
    setAgent('Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15')
    const view = await openPage(list, new NotificationsApi())
    expect(view.text('push-offer')).toContain('only in the installed app')
    await view.press('push-on')
    expect(browser.asked).toBe(0)
    expect(view.wrapper.get('dialog[open]').text()).toContain('Add it to your home screen')
  })

  it('leaves nothing behind in the browser when the API does not take it', async () => {
    const api = new NotificationsApi()
    const view = await openPage(list, api)
    api.on('POST', '/push-devices', fail(409, 'push_unavailable'))
    await view.press('push-on')
    expect(browser.current).toBeNull()
    expect(mark()).toBeNull()
    expect(view.toasts()).toContain('not available right now')
    expect(view.has('push-offer')).toBe(false)
  })

  it('says it when the browser fails', async () => {
    browser.failure = new Error('push service')
    const view = await openPage(list, new NotificationsApi())
    await view.press('push-on')
    expect(view.toasts()).toContain('The browser did not let us turn it on.')
    expect(view.has('push-on')).toBe(true)
  })
})

describe('at the start', () => {
  it('tells the API nothing when nothing changed', async () => {
    const api = new NotificationsApi()
    const current = wasOn(api)
    const view = await openPage(list, api)
    expect(view.has('push-offer')).toBe(false)
    expect(registered(api)).toEqual([])
    expect(browser.current).toBe(current)
  })

  it('asks nothing at all where it was never turned on', async () => {
    const api = new NotificationsApi()
    await openPage('/en/app/accounts', api)
    expect(api.requests.filter(({ path }) => path.startsWith('/push'))).toEqual([])
  })

  it.each([
    ['the address', { endpoint: 'https://push.example/before' }, 'en'],
    ['the language', { language: 'ar' }, 'en'],
    ['the session', { renew: true }, 'en'],
  ])('tells the API again when %s changed', async (_name, before, language) => {
    const api = new NotificationsApi()
    const { endpoint } = wasOn(api, before)
    await openPage('/en/app/accounts', api)
    expect(registered(api)).toMatchObject([{ endpoint, language }])
    expect(mark()).toMatchObject({ endpoint, language, user: shell.ids.user })
    expect(mark()).not.toHaveProperty('renew')
  })

  it('takes a new address when the browser lost its own, or the key of the server is another one', async () => {
    const api = new NotificationsApi()
    const old = wasOn(api)
    api.config = { web: { public_key: `B${'xy12'.repeat(21)}Ag` }, fcm: null }
    await openPage('/en/app/accounts', api)
    expect(old.unsubscribe).toHaveBeenCalled()
    expect(registered(api)).toMatchObject([{ endpoint: 'https://push.example/2' }])
  })

  it('tells the API a new address although it has dropped the old one', async () => {
    const api = new NotificationsApi()
    wasOn(api, { endpoint: 'https://push.example/before' })
    api.devices[shell.ids.user] = [data.phone]
    await openPage('/en/app/accounts', api)
    expect(browser.current).not.toBeNull()
    expect(registered(api)).toHaveLength(1)
  })

  it('ends it here when it was removed on another device', async () => {
    const api = new NotificationsApi()
    wasOn(api)
    api.devices[shell.ids.user] = [data.phone]
    const view = await openPage(list, api)
    expect(browser.current).toBeNull()
    expect(registered(api)).toEqual([])
    expect(view.has('push-on')).toBe(true)
  })

  it('ends it when the browser does not allow it any more', async () => {
    const api = new NotificationsApi()
    wasOn(api)
    browser.permission = 'denied'
    browser.current = null
    await openPage('/en/app/accounts', api)
    expect(mark()).toBeNull()
    expect(removed(api)).toEqual([data.ids.computer])
  })

  it('never leaves the push of one person to the next one', async () => {
    const api = new NotificationsApi()
    api.user = { ...shell.user, id: shell.ids.sara, name: 'Sara Nabil' }
    const current = wasOn(api)
    const view = await openPage(list, api)
    expect(current.unsubscribe).toHaveBeenCalled()
    expect(browser.current).toBeNull()
    expect(mark()).toBeNull()
    expect(registered(api)).toEqual([])
    // It is offered to them as to anybody.
    expect(view.has('push-on')).toBe(true)
  })

  it('leaves it alone while support acts as the user', async () => {
    const api = new NotificationsApi()
    api.headers = { 'X-Impersonation': 'active', 'X-Impersonation-Expires-At': '2026-12-22T10:00:00Z' }
    const current = wasOn(api, { user: shell.ids.sara })
    await openPage(list, api)
    expect(browser.current).toBe(current)
    expect(registered(api)).toEqual([])
  })
})

describe('signing out', () => {
  it('ends it in the browser before the session ends', async () => {
    const api = new NotificationsApi()
    const current = wasOn(api)
    await openPage('/en/app/accounts', api)
    let hadPush: boolean | null = null
    api.on('POST', '/auth/logout', () => {
      hadPush = browser.current !== null
      api.user = null
      return { status: 204 }
    })
    await useSession().logout()
    expect(current.unsubscribe).toHaveBeenCalled()
    expect(hadPush).toBe(false)
    expect(mark()).toBeNull()
  })

  it('puts it back when signing out fails', async () => {
    const api = new NotificationsApi()
    wasOn(api)
    await openPage('/en/app/accounts', api)
    api.on('POST', '/auth/logout', fail(500, 'server_error'))
    await expect(useSession().logout()).rejects.toBeTruthy()
    await settle()
    expect(browser.current).not.toBeNull()
    expect(registered(api)).toMatchObject([{ endpoint: browser.current!.endpoint }])
    expect(mark()).toMatchObject({ endpoint: browser.current!.endpoint })
  })

  it('does not keep what is still being turned on', async () => {
    const api = new NotificationsApi()
    const view = await openPage(list, api)
    let release: () => void = () => undefined
    const answer = globalThis.fetch
    vi.stubGlobal('fetch', async (...args: Parameters<typeof fetch>) => {
      const response = await answer(...args)
      if (String(args[0]).endsWith('/push-devices') && args[1]?.method === 'POST') await new Promise<void>((resolve) => (release = resolve))
      return response
    })
    await view.press('push-on')
    expect(browser.current).not.toBeNull()
    await useSession().logout()
    release()
    await settle()
    expect(browser.current).toBeNull()
    expect(mark()).toBeNull()
  })

  it('remembers whose it was when the session ends by itself', async () => {
    const api = new NotificationsApi()
    wasOn(api)
    await openPage('/en/app/accounts', api)
    useSession().clear()
    expect(mark()).toMatchObject({ user: shell.ids.user, renew: true })
  })
})

describe('the devices', () => {
  const settings = '/en/app/settings/notifications'
  const device = (view: Awaited<ReturnType<typeof openPage>>, id: string) => view.wrapper.get(`[data-push-device="${id}"]`)

  it('sends a try, and says so when there were enough', async () => {
    const api = new NotificationsApi()
    wasOn(api)
    const view = await openPage(settings, api)
    expect(device(view, data.ids.computer).text()).toContain('This computer')
    await view.click(device(view, data.ids.phone).get('[data-testid="push-test"]').element)
    expect(api.calls('POST', `/push-devices/${data.ids.phone}/test`)).toHaveLength(1)
    expect(view.toasts()).toContain('On its way.')
    api.on('POST', '/push-devices/*/test', fail(429, 'rate_limited', { retry_after: 2400 }))
    await view.click(device(view, data.ids.phone).get('[data-testid="push-test"]').element)
    expect(view.toasts()).toContain('Try again in an hour.')
  })

  it.each([
    ['', 'Reminders stop here when your sign-in ends. Tick “Keep me signed in” next time.'],
    ['ar', 'تتوقف التذكيرات هنا عندما ينتهي تسجيل دخولك. اختر «أبقني مسجّلًا» في المرة القادمة.'],
  ])('says it where push is on only while they are signed in %s', async (language, sentence) => {
    const api = new NotificationsApi()
    wasOn(api, language ? { language } : {})
    api.devices[shell.ids.user] = [{ ...data.thisComputer, is_lasting: false }, { ...data.phone, kind: 'web', is_lasting: false }]
    const view = await openPage(language ? '/app/settings/notifications' : settings, api)
    expect(device(view, data.ids.computer).text()).toContain(sentence)
    expect(device(view, data.ids.phone).text()).not.toContain(sentence)
  })

  it('says it when it is turned on, too', async () => {
    const api = new NotificationsApi()
    api.on('POST', '/push-devices', () => ok({ data: { ...data.thisComputer, is_lasting: false } }))
    const view = await openPage(settings, api)
    await view.press('push-on')
    expect(view.toasts()).toContain('Reminders come to this device now. Reminders stop here when your sign-in ends.')
  })

  it('removes another one, and this one in the browser too', async () => {
    const api = new NotificationsApi()
    wasOn(api)
    const view = await openPage(settings, api)
    await view.click(device(view, data.ids.phone).get('[data-testid="push-remove"]').element)
    expect(browser.current).not.toBeNull()
    await view.click(device(view, data.ids.computer).get('[data-testid="push-remove"]').element)
    expect(browser.current).toBeNull()
    expect(removed(api)).toEqual([data.ids.phone, data.ids.computer])
    expect(view.wrapper.findAll('[data-push-device]')).toHaveLength(0)
    expect(view.text('this-device')).toContain('Turn on')
    expect(document.activeElement).not.toBe(document.body)
  })

  it('takes one that is gone already as removed, and asks again when the answer got lost', async () => {
    const api = new NotificationsApi()
    const view = await openPage(settings, api)
    const lost = loseAnswers('DELETE', `/push-devices/${data.ids.phone}`)
    await view.click(device(view, data.ids.phone).get('[data-testid="push-remove"]').element)
    lost.stop()
    expect(view.toasts()).toContain('We could not reach the service.')
    expect(view.wrapper.findAll('[data-push-device]')).toHaveLength(0)
  })

  it('turns it on here and puts it into the list', async () => {
    const view = await openPage(settings, new NotificationsApi())
    await view.press('push-on')
    expect(view.wrapper.findAll('[data-push-device]')).toHaveLength(2)
    expect(view.has('this-device')).toBe(false)
  })

  it('has one row for this device when the API knows more than the browser', async () => {
    const api = new NotificationsApi()
    api.devices[shell.ids.user] = [data.thisComputer, data.phone]
    const view = await openPage(settings, api)
    expect(view.wrapper.findAll('[data-push-device]')).toHaveLength(1)
    expect(view.has('this-device')).toBe(true)
  })

  it.each([
    ['how to allow it', () => (browser.permission = 'denied'), 'allow notifications, then come back'],
    ['that this browser cannot', () => Reflect.deleteProperty(window, 'PushManager'), 'This browser cannot show reminders.'],
  ])('says %s', async (_name, change, text) => {
    change()
    const view = await openPage(settings, new NotificationsApi())
    expect(view.text('this-device')).toContain(text)
    expect(view.has('push-on')).toBe(false)
  })

  it('says nothing about it when it is not set up', async () => {
    const api = new NotificationsApi()
    api.config = data.nothingSetUp
    api.devices = {}
    const view = await openPage(settings, api)
    expect(view.has('push-devices')).toBe(false)
    expect(view.text('preference-groups')).not.toContain('Device')
    expect(usePush().status.value).toBe('none')
  })
})
