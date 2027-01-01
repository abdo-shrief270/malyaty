import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useRouter } from '#imports'
import { emptyCapabilities, ids as workspaces, impersonation } from '../../../tests/fixtures/data'
import { FakeApi, fail } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as data from './fixtures/announcements'
import { withAnnouncements } from './support/announcements-api'

isolateTests()

const CURRENT = '/announcements/current'
const seenOf = (id: string) => `/announcements/${id}/seen`
const closeOf = (id: string) => `/announcements/${id}/close`

/** What the page tells about what is on the screen. */
let onScreen: (() => void)[] = []
let isVisible = true
beforeEach(() => {
  onScreen = []
  isVisible = true
  vi.stubGlobal('IntersectionObserver', class {
    constructor(private readonly tell: (entries: { isIntersecting: boolean }[]) => void) {}
    observe(element: Element) {
      // Links have one of their own, to load a page before it is opened.
      if (!element.closest('[data-testid="announcement"]') || element.matches('a')) return
      onScreen.push(() => this.tell([{ isIntersecting: true }]))
      if (isVisible) this.tell([{ isIntersecting: true }])
    }
    unobserve() {}
    disconnect() {}
  })
})

/** With the invoices on, as a freelancer has them. */
function api(showing = [data.current]) {
  const fake = withAnnouncements(new FakeApi(), showing)
  fake.capabilities[workspaces.personal] = { ...emptyCapabilities, nav: [{ key: 'invoices', route: '/app/invoices', icon: 'file-text' }] }
  return fake
}
const line = (view: Awaited<ReturnType<typeof open>>) => view.get('announcement').text()
async function go(path: string): Promise<void> {
  await useRouter().push(path)
  await settle()
}

/** An hour later, and from now on the answer comes only when it is let through. */
function laterAndLate(): () => Promise<void> {
  const [now, answer] = [Date.now(), globalThis.fetch]
  vi.spyOn(Date, 'now').mockImplementation(() => now + 61 * 60_000)
  let letThrough = (): void => undefined
  const held = new Promise<void>((resolve) => (letThrough = resolve))
  vi.stubGlobal('fetch', async (input: string, init?: RequestInit) => {
    const response = await answer(input, init)
    if (String(input).includes(CURRENT)) await held
    return response
  })
  return async () => {
    letThrough()
    await settle()
  }
}
afterEach(() => void vi.restoreAllMocks())

describe('the line at the top of the app', () => {
  it('shows with the page, in the language of the app, and says once that it was seen', async () => {
    const fake = api()
    const view = await open('/en/app', fake)
    expect(line(view)).toContain(data.current.text.en)
    expect(view.get('announcement').attributes('role')).toBe('status')
    expect(view.get('announcement').classes()).toContain('print:hidden')
    expect(view.get('announcement-open').attributes('href')).toBe('/en/app/invoices')
    await go('/en/app/settings/profile')
    expect(line(view)).toContain(data.current.text.en)
    expect(fake.calls('GET', CURRENT)).toHaveLength(1)
    expect(fake.calls('GET', CURRENT)[0]!.headers['x-workspace-id']).toBeUndefined()
    onScreen.forEach((tell) => tell())
    expect(fake.calls('POST', seenOf(data.ids.invoices))).toHaveLength(1)
  })

  it('has the Arabic text in Arabic', async () => {
    const view = await open('/app', api())
    expect(line(view)).toContain(data.current.text.ar)
    expect(view.get('announcement-open').text()).toBe('شاهدها')
  })

  it('is not seen before it was on the screen', async () => {
    isVisible = false
    const fake = api()
    await open('/en/app', fake)
    expect(fake.calls('POST', seenOf(data.ids.invoices))).toHaveLength(0)
    onScreen.at(-1)!()
    await settle()
    expect(fake.calls('POST', seenOf(data.ids.invoices))).toHaveLength(1)
  })

  it('goes at once when it is closed, stays away, and leaves the focus in the page', async () => {
    const fake = api([data.current, data.plain])
    const view = await open('/en/app', fake)
    const button = view.get('announcement-close')
    expect(button.attributes('aria-label')).toBe('Close')
    ;(button.element as HTMLElement).focus()
    await button.trigger('click')
    expect(line(view)).toBe('')
    await settle()
    expect(fake.calls('POST', closeOf(data.ids.invoices))).toHaveLength(1)
    expect(document.activeElement?.id).toBe('main')
    await go('/en/app/settings/profile')
    expect(line(view)).toBe('')
  })

  it('comes back when closing failed, not when it does not show any more', async () => {
    const fake = api().on('POST', closeOf(data.ids.invoices), fail(500, 'server_error'))
    const view = await open('/en/app', fake)
    await view.get('announcement-close').trigger('click')
    await settle()
    expect(line(view)).toContain(data.current.text.en)
    fake.on('POST', closeOf(data.ids.invoices), fail(404, 'not_found'))
    await view.get('announcement-close').trigger('click')
    await settle()
    expect(line(view)).toBe('')
  })

  it('goes away by itself when it ends, also from under the focus', async () => {
    const view = await open('/en/app', api([{ ...data.current, ends_at: new Date(Date.now() + 3000).toISOString() }]))
    ;(view.get('announcement-close').element as HTMLElement).focus()
    expect(line(view)).toContain(data.current.text.en)
    await vi.waitFor(() => expect(line(view)).toBe(''), 5000)
    await settle()
    expect(document.activeElement?.id).toBe('main')
  })

  it('stays until an end that is months away', async () => {
    const view = await open('/en/app', api([{ ...data.current, ends_at: new Date(Date.now() + 90 * 86_400_000).toISOString() }]))
    await settle()
    expect(line(view)).toContain(data.current.text.en)
  })

  it('does not come up after its end', async () => {
    const view = await open('/en/app', api([{ ...data.current, ends_at: new Date(Date.now() - 1000).toISOString() }]))
    expect(line(view)).toBe('')
  })

  it('says nothing when it cannot be asked, and does not ask at every page', async () => {
    const fake = api().on('GET', CURRENT, fail(500, 'server_error'))
    const view = await open('/en/app', fake)
    expect(line(view)).toBe('')
    expect(view.get('toasts').text()).toBe('')
    await go('/en/app/settings/profile')
    expect(fake.calls('GET', CURRENT)).toHaveLength(1)
  })

  it('asks again after an hour; what comes while the page is in use waits for the next one', async () => {
    const fake = api([])
    const view = await open('/en/app', fake)
    const answer = laterAndLate()
    fake.showing = [data.plain]
    await go('/en/app/settings/profile')
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'a' }))
    await answer()
    expect(fake.calls('GET', CURRENT)).toHaveLength(2)
    expect(line(view)).toBe('')
    // A filter in the address is no other page.
    await go('/en/app/settings/profile?show=all')
    expect(line(view)).toBe('')
    await go('/en/app/settings/security')
    expect(line(view)).toContain(data.plain.text.en)
  })

  it('does not move a field that has the focus', async () => {
    const fake = api([])
    const view = await open('/en/app/settings/profile', fake)
    const answer = laterAndLate()
    fake.showing = [data.plain]
    const field = document.createElement('input')
    document.body.append(field)
    await go('/en/app/settings/security')
    field.focus()
    await answer()
    expect(line(view)).toBe('')
  })

  it('still comes into a page that nobody has touched', async () => {
    const fake = api([])
    const view = await open('/en/app', fake)
    const answer = laterAndLate()
    fake.showing = [data.plain]
    await go('/en/app/settings/security')
    expect(line(view)).toBe('')
    await answer()
    expect(line(view)).toContain(data.plain.text.en)
  })

  it('waits for the next page when the answer comes later than a second after this one was shown', async () => {
    const fake = api([])
    const view = await open('/en/app', fake)
    const answer = laterAndLate()
    fake.showing = [data.plain]
    await go('/en/app/settings/security')
    const now = performance.now.bind(performance)
    vi.spyOn(performance, 'now').mockImplementation(() => now() + 1100)
    await answer()
    expect(line(view)).toBe('')
    await go('/en/app/settings/profile')
    expect(line(view)).toContain(data.plain.text.en)
  })

  it('is seen by a super-admin who acts as the user, without the button and without a word to the API', async () => {
    const fake = api()
    fake.headers = { 'X-Impersonation': 'active', 'X-Impersonation-Expires-At': impersonation.expires_at }
    const view = await open('/en/app', fake)
    expect(view.find('impersonation-banner').exists()).toBe(true)
    expect(line(view)).toContain(data.current.text.en)
    expect(view.find('announcement-close').exists()).toBe(false)
    expect(fake.calls('POST', seenOf(data.ids.invoices))).toHaveLength(0)
  })

  it.each([
    ['this workspace', data.current],
    ['this build', { ...data.current, opens: '/app/nowhere' }],
  ])('leads nowhere when the page is not in %s', async (_where, item) => {
    const fake = api([item])
    fake.capabilities[workspaces.personal] = emptyCapabilities
    const view = await open('/en/app', fake)
    expect(line(view)).toContain(data.current.text.en)
    expect(view.find('announcement-open').exists()).toBe(false)
  })

  it('leads to the features when its page is switched off', async () => {
    const fake = api()
    fake.capabilities[workspaces.personal] = { ...emptyCapabilities, nav_more: [{ key: 'invoices', module: 'invoicing' }] }
    const view = await open('/en/app', fake)
    expect(view.get('announcement-open').attributes('href')).toBe('/en/app/settings/features#module-invoicing')
  })

  it('is not asked for a guest or outside the app', async () => {
    const guest = api()
    guest.user = null
    const view = await open('/en/app', guest)
    expect(view.path()).toContain('/auth/sign-in')
    expect(guest.calls('GET', CURRENT)).toHaveLength(0)
  })
})
