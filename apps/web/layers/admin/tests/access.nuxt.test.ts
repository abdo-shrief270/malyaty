import { mockNuxtImport } from '@nuxt/test-utils/runtime'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useRouter } from '#imports'
import { FakeApi, fail, ok } from '../../../tests/support/fake-api'
import { addPage, isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as admin from './fixtures/admin'
import { AdminApi, notAdmin } from './support/admin-api'
import { click } from './support/view'

// Who gets into the panel. The API decides (GET /admin/session); the layout shows nothing of the panel before.

const { hardNavigate } = vi.hoisted(() => ({ hardNavigate: vi.fn() }))
mockNuxtImport('hardNavigate', () => hardNavigate)

isolateTests()
beforeEach(() => hardNavigate.mockReset())

const adminCalls = (api: FakeApi) => api.requests.filter((request) => request.path.startsWith('/admin/')).map((request) => request.path)

describe('the door', () => {
  it('sends a guest to sign in and back', async () => {
    const api = new FakeApi(null)
    const view = await open('/en/admin/users?search=sara', api)
    expect(view.path()).toBe('/en/auth/sign-in?redirect=/en/admin/users?search=sara')
    expect(adminCalls(api)).toEqual([])
  })

  it.each(['/en/admin', '/en/admin/users', '/en/admin/plans/new'])('tells somebody else no more than "no access" at %s', async (path) => {
    const api = notAdmin()
    const view = await open(path, api)
    expect(view.find('admin-forbidden').text()).toBe('No accessThis page is not available for your account.Open the app')
    expect(view.find('admin-nav').exists()).toBe(false)
    expect(view.wrapper.text()).not.toMatch(/admin/i)
    // No page of the panel ran: only the question itself was asked.
    expect(adminCalls(api)).toEqual(['/admin/session'])
  })

  it('leads a super-admin without two-factor to the security page, and asks again', async () => {
    const api = new AdminApi().on('GET', '/admin/session', fail(403, 'admin_two_factor_setup_required'))
    const view = await open('/en/admin', api)
    expect(view.get('admin-two_factor_setup').text()).toContain('Turn on two-step sign-in first')
    expect(view.get('to-security').attributes('href')).toBe('/en/app/settings/security')
    api.on('GET', '/admin/session', ok({ data: admin.session }))
    await view.get('admin-two_factor_setup').get('button').trigger('click')
    await settle()
    expect(view.find('admin-nav').exists()).toBe(true)
  })

  it('stays closed while the session acts as a user, with the banner to end it', async () => {
    const api = new AdminApi()
    api.headers = { 'X-Impersonation': 'active', 'X-Impersonation-Expires-At': '2099-01-01T00:00:00Z' }
    const view = await open('/en/admin', api)
    expect(view.find('admin-impersonating').exists()).toBe(true)
    await click(view, 'impersonation-end')
    expect(api.calls('DELETE', '/impersonation')).toHaveLength(1)
    expect(hardNavigate).toHaveBeenCalledWith('/en/admin')
  })

  it('offers to try again when the API fails', async () => {
    const api = new AdminApi().on('GET', '/admin/session', fail(500, 'server_error'))
    const view = await open('/en/admin', api)
    expect(view.find('admin-nav').exists()).toBe(false)
    api.on('GET', '/admin/session', ok({ data: admin.session }))
    await view.get('error-state').get('button').trigger('click')
    await settle()
    expect(view.find('admin-nav').exists()).toBe(true)
  })
})

describe('inside the panel', () => {
  it('links the sections the API lists, in Arabic without a prefix', async () => {
    const api = new AdminApi().on('GET', '/admin/session', ok({ data: { ...admin.session, sections: ['plans', 'users', 'something_new'] } }))
    const view = await open('/admin', api)
    expect(view.get('admin-nav').findAll('a').map((link) => [link.text(), link.attributes('href')])).toEqual([
      ['نظرة عامة', '/admin'],
      ['المستخدمون', '/admin/users'],
      ['الباقات', '/admin/plans'],
    ])
    // The overview asks only for what may be seen.
    expect(adminCalls(api)).not.toContain('/admin/audit-log')
    await useRouter().push('/admin/audit-log')
    await settle()
    expect(view.find('admin-forbidden').exists()).toBe(true)
  })

  it('closes when the super-admin is revoked meanwhile', async () => {
    const api = new AdminApi()
    const view = await open('/en/admin', api)
    api.on('GET', '/admin/users', fail(403, 'admin_forbidden'))
    await useRouter().push('/en/admin/users')
    await settle()
    expect(view.find('admin-forbidden').exists()).toBe(true)
    expect(view.find('admin-nav').exists()).toBe(false)
  })

  const sections = ['growth', 'feedback', 'users', 'workspaces', 'plans', 'modules', 'ai', 'announcements', 'system', 'audit_log'] as const
  const everything = () => new AdminApi().on('GET', '/admin/session', ok({ data: { ...admin.session, sections } }))
  const groupsOf = (view: Awaited<ReturnType<typeof open>>) => [...view.get('admin-nav').element.children].map((group) => [...group.querySelectorAll('a')].map((link) => link.dataset.navKey))

  it('leaves out a section whose page is not in this build', async () => {
    const built = sections.filter((key) => useRouter().resolve(`/admin/${key.replace('_', '-')}`).matched.length > 0)
    expect(built).toEqual(expect.arrayContaining(['growth', 'users', 'workspaces', 'plans', 'modules', 'audit_log']))
    expect(groupsOf(await open('/en/admin', everything())).flat()).toEqual(['overview', ...built])
  })

  it('groups the sections', async () => {
    for (const path of ['feedback', 'ai', 'announcements', 'system']) addPage(`/admin/${path}`)
    expect(groupsOf(await open('/en/admin', everything()))).toEqual([['overview', 'growth', 'feedback'], ['users', 'workspaces', 'plans', 'modules'], ['ai', 'announcements', 'system', 'audit_log']])
  })

  it('counts the new messages beside their entry, and again after leaving their pages', async () => {
    addPage('/admin/feedback')
    const api = new AdminApi()
    const view = await open('/en/admin/plans', api)
    const entry = () => view.get('admin-nav').get('[data-nav-key="feedback"]').text()
    expect(entry()).toBe('Messages3')
    api.read('/admin/feedback/summary', () => ok({ data: { ...admin.feedbackSummary, counts: { ...admin.feedbackSummary.counts, new: 0 } } }))
    for (const path of ['/en/admin/feedback', '/en/admin/plans']) {
      await useRouter().push(path)
      await settle()
    }
    expect(entry()).toBe('Messages')
  })

  it('shows the empty features page', async () => {
    const view = await open('/en/admin/modules', new AdminApi())
    expect(view.get('empty-state').text()).toContain('There are no features yet.')
  })

  it('is nowhere in the app itself', async () => {
    const view = await open('/en/app', new AdminApi())
    expect(view.wrapper.html()).not.toMatch(/\/admin|admin panel/i)
  })
})
