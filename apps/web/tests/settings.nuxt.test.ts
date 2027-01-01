import { mockNuxtImport } from '@nuxt/test-utils/runtime'
import { describe, expect, it, vi } from 'vitest'
import * as data from './fixtures/data'
import { useState } from '#imports'
import { FakeApi, fail, noContent, ok } from './support/fake-api'
import { addMessages, isolateTests, open, settle } from './support/nuxt'

// The settings pages. Controls follow the permission keys of the capabilities, and refusals are explained.

const { hardReload, hardNavigate, startDownload } = vi.hoisted(() => ({ hardReload: vi.fn(), hardNavigate: vi.fn(), startDownload: vi.fn() }))
mockNuxtImport('hardReload', () => hardReload)
mockNuxtImport('hardNavigate', () => hardNavigate)
mockNuxtImport('startDownload', () => startDownload)

isolateTests()

type View = Awaited<ReturnType<typeof open>>

const asViewer = () => {
  const api = new FakeApi()
  api.capabilities[data.ids.personal] = data.viewerCapabilities
  return api
}
const click = async (view: View, testId: string) => {
  await view.get(testId).trigger('click')
  await settle()
}
/** The dialog that is open; the others of the page are in the document as well, closed. */
const confirmOpen = async (view: View) => {
  await view.wrapper.get('dialog[open] [data-testid="confirm"]').trigger('click')
  await settle()
}
const sections = (view: View) => view.get('settings-nav').findAll('[data-settings-key]').map((item) => item.attributes('data-settings-key'))

describe('settings navigation', () => {
  it('shows the sections the permissions allow', async () => {
    expect(sections(await open('/en/app/settings/profile', new FakeApi()))).toEqual(['profile', 'security', 'devices', 'notifications', 'data', 'feedback', 'workspace', 'members', 'roles', 'features', 'usage', 'activity'])
  })

  it('leaves the activity log out for a viewer, and explains it on a direct visit', async () => {
    const api = asViewer()
    const view = await open('/en/app/settings/activity', api)
    expect(sections(view)).not.toContain('activity')
    expect(view.find('no-access').exists()).toBe(true)
    expect(api.calls('GET', '/activity')).toHaveLength(0)
  })
})

describe('members', () => {
  const path = '/en/app/settings/members'

  it('lists members and open invitations with their status', async () => {
    const view = await open(path, new FakeApi())
    const text = view.get('members').text()
    for (const part of ['Sara Nabil', 'sara@example.com', 'mona@example.com', 'Invited', 'Suspended', 'You']) expect(text).toContain(part)
  })

  it('gives a viewer the list without controls', async () => {
    const api = asViewer()
    api.on('GET', '/members', ok({ data: data.members.map((item) => ({ ...item, is_me: false })), meta: { next_cursor: null } }))
    const view = await open(path, api)
    expect(view.find('members').exists()).toBe(true)
    expect(view.find('invite-member').exists()).toBe(false)
    expect(view.get('members').findAll('button, select')).toHaveLength(0)
  })

  it('invites, and shows the reason in the form when it is refused', async () => {
    const api = new FakeApi().on('POST', '/members/invite', fail(403, 'cannot_grant_more', { permissions: ['tenancy.manage'] }))
    const view = await open(path, api)
    await click(view, 'invite-member')
    const form = view.get('invite-form')
    // The owner role is not given with an invitation.
    expect(form.findAll('option').map((option) => option.text())).toEqual(['Choose a role', 'Admin', 'Member', 'Viewer', 'Accountant'])
    await form.get('input[name="email"]').setValue('new@example.com')
    await form.trigger('submit')
    await settle()
    expect(view.get('invite-error').text()).toContain('You do not hold: Workspace and members: Manage.')

    api.on('POST', '/members/invite', { status: 201, body: { data: data.members[0] } })
    await form.trigger('submit')
    await settle()
    expect(api.calls('POST', '/members/invite').at(-1)?.body).toEqual({ email: 'new@example.com', role_id: data.ids.roleMember })
    expect(view.get('toasts').text()).toContain('Invitation sent to new@example.com.')
  })

  it('changes a role, and puts the select back when it is refused', async () => {
    const api = new FakeApi().on('PATCH', '/members/*', fail(403, 'cannot_grant_more', { permissions: ['entitlements.manage'] }))
    const view = await open(path, api)
    const select = () => view.get('members').get(`select[data-testid], [data-testid="member-role-${data.ids.sara}"] select`)
    await select().setValue(data.ids.roleAdmin)
    await settle()
    expect(view.get(`member-error-${data.ids.sara}`).text()).toContain('Features and plan: Manage')
    expect((select().element as HTMLSelectElement).value).toBe(data.ids.roleMember)

    api.on('PATCH', '/members/*', ok({ data: { ...data.members[2], role: data.admin } }))
    await select().setValue(data.ids.roleAdmin)
    await settle()
    expect(api.calls('PATCH', `/members/${data.ids.sara}`).at(-1)?.body).toEqual({ role_id: data.ids.roleAdmin })
    expect(view.find(`member-error-${data.ids.sara}`).exists()).toBe(false)
  })

  it('asks before handing the workspace over', async () => {
    const api = new FakeApi().on('PATCH', '/members/*', ok({ data: { ...data.members[2], role: data.owner } }))
    const view = await open(path, api)
    await view.get('members').get(`[data-testid="member-role-${data.ids.sara}"] select`).setValue(data.ids.roleOwner)
    await settle()
    expect(api.calls('PATCH', `/members/${data.ids.sara}`)).toHaveLength(0)
    expect(view.wrapper.get('dialog[open]').text()).toContain('Hand the workspace over to Sara Nabil?')
    await confirmOpen(view)
    expect(api.calls('PATCH', `/members/${data.ids.sara}`)[0]?.body).toEqual({ role_id: data.ids.roleOwner })
  })

  it('suspends, and removes after a question', async () => {
    const api = new FakeApi().on('PATCH', '/members/*', ok({ data: { ...data.members[2], status: 'suspended' } })).on('DELETE', '/members/*', noContent())
    const view = await open(path, api)
    await click(view, `member-suspend-${data.ids.sara}`)
    expect(view.find(`member-restore-${data.ids.sara}`).exists()).toBe(true)
    await click(view, `member-remove-${data.ids.invited}`)
    expect(view.wrapper.get('dialog[open]').text()).toContain('Withdraw the invitation to mona@example.com?')
    await confirmOpen(view)
    expect(view.get('members').text()).not.toContain('mona@example.com')
  })

  it('loads the next page with the cursor and starts over when the filter changes', async () => {
    const [invited, ...others] = data.members
    const api = new FakeApi().on('GET', '/members', ({ query }) =>
      query.get('cursor') ? ok({ data: others, meta: { next_cursor: null } }) : ok({ data: [invited], meta: { next_cursor: 'c-2' } }),
    )
    const view = await open(path, api)
    await click(view, 'load-more')
    expect(view.get('members').text()).toContain('Sara Nabil')
    expect(view.find('load-more').exists()).toBe(false)

    await view.wrapper.get('select[name="status"]').setValue('active')
    await settle()
    const last = api.calls('GET', '/members').at(-1)
    expect(last?.query.get('filter[status]')).toBe('active')
    expect(last?.query.get('cursor')).toBeNull()
  })

  it('has its empty and error states', async () => {
    const api = new FakeApi().on('GET', '/members', fail(500, 'server_error'))
    const view = await open(path, api)
    expect(view.find('error-state').exists()).toBe(true)
    api.on('GET', '/members', ok({ data: [], meta: { next_cursor: null } }))
    await view.get('error-state').get('button').trigger('click')
    await settle()
    expect(view.find('empty-state').exists()).toBe(true)
  })
})

describe('roles', () => {
  it('lists the roles; only custom ones can be edited or deleted', async () => {
    const view = await open('/en/app/settings/roles', new FakeApi().on('DELETE', '/roles/*', fail(409, 'role_in_use', {}, 'Somebody still holds this role.')))
    expect(view.get(`role-open-${data.ids.roleAdmin}`).text()).toBe('View')
    expect(view.find(`role-delete-${data.ids.roleAdmin}`).exists()).toBe(false)
    expect(view.get(`role-open-${data.ids.roleAccountant}`).text()).toBe('Edit')
    await click(view, `role-delete-${data.ids.roleAccountant}`)
    await confirmOpen(view)
    expect(view.wrapper.get('dialog[open]').text()).toContain('Somebody still holds this role.')
  })

  it('creates a role from the permission keys, without the ones that cannot be given', async () => {
    const api = new FakeApi().on('POST', '/roles', { status: 201, body: { data: data.roles[4] } })
    // An admin who does not hold `entitlements.manage`.
    api.capabilities[data.ids.personal] = { ...data.emptyCapabilities, role: 'custom', permissions: ['tenancy.view', 'tenancy.manage', 'entitlements.view'] }
    const view = await open('/en/app/settings/roles/new', api)
    const form = view.get('role-form')
    const box = (key: string) => form.get(`input[name="${key}"]`)
    expect(box('tenancy.delete').attributes('disabled')).toBeDefined()
    expect(box('entitlements.manage').attributes('disabled')).toBeDefined()
    expect(form.text()).toContain('Owner only')
    expect(form.text()).toContain('You do not hold this yourself')
    await form.get('input[name="name"]').setValue('Bookkeeper')
    await box('tenancy.view').setValue(true)
    await box('entitlements.view').setValue(true)
    await form.trigger('submit')
    await vi.waitFor(() => expect(view.path()).toBe('/en/app/settings/roles'))
    expect(api.calls('POST', '/roles')[0]?.body).toEqual({ name: 'Bookkeeper', permissions: ['entitlements.view', 'tenancy.view'] })
  })

  it('names each thing a module has permissions for, so two "View" are told apart', async () => {
    const extra = (['contacts.view', 'dues.view'] as const).map((key) => ({ key, module: 'contacts', action: 'view' as const, owner_only: false }))
    const api = new FakeApi().on('GET', '/permissions', { status: 200, body: { data: [...data.permissions, ...extra] } })
    const view = await open('/en/app/settings/roles/new', api)
    const group = (area: string) => view.wrapper.get(`[data-permission-area="${area}"]`)
    expect(group('contacts').get('legend').text()).toBe('Contacts')
    expect(group('dues').get('legend').text()).toBe('Money owed')
    expect(group('dues').findAll('input').map((box) => box.attributes('name'))).toEqual(['dues.view'])
  })

  it('explains cannot_grant_more with the names of the permissions', async () => {
    const api = new FakeApi().on('PATCH', '/roles/*', fail(403, 'cannot_grant_more', { permissions: ['tenancy.manage', 'entitlements.manage'] }))
    const view = await open(`/en/app/settings/roles/${data.ids.roleAccountant}`, api)
    await view.get('role-form').trigger('submit')
    await settle()
    expect(view.get('form-error').text()).toContain('You do not hold: Workspace and members: Manage and Features and plan: Manage.')
  })

  it('shows a system role read-only', async () => {
    const view = await open(`/en/app/settings/roles/${data.ids.roleAdmin}`, new FakeApi())
    expect(view.find('role-system').exists()).toBe(true)
    expect(view.find('submit').exists()).toBe(false)
    expect(view.get('role-form').findAll('input[type="checkbox"]').every((box) => box.attributes('disabled') !== undefined)).toBe(true)
  })
})

describe('features', () => {
  const path = '/en/app/settings/features'

  it('names what a feature needs, without what is there for everybody', async () => {
    const api = new FakeApi().on('GET', '/modules', ok({ data: data.modules.map((module) => (module.key === 'goals' ? { ...module, requires: ['tenancy', 'ai', 'budgets'] } : module)) }))
    expect((await open(path, api)).get('features').get('[data-module="goals"]').text()).toContain('Needs: Budgets')
  })
  const toggle = async (view: View, kind: 'switch' | 'hide', key: string) => {
    await view.get(`module-${kind}-${key}`).get('button').trigger('click')
    await settle()
  }

  it('shows the state of every module and a switch only where one works', async () => {
    const view = await open(path, new FakeApi())
    const states = Object.fromEntries(view.get('features').findAll('[data-module]').map((row) => [row.attributes('data-module'), row.get('[data-testid^="module-state"]').text()]))
    expect(states).toEqual({
      fx_ledger: 'Always on',
      budgets: 'On',
      goals: 'On',
      projects: 'Off',
      custody: 'Not for this type of workspace',
      assistant: 'Not in your plan',
    })
    expect(view.get('features').findAll('[data-testid^="module-switch"]').map((item) => item.attributes('data-testid'))).toEqual(['module-switch-budgets', 'module-switch-goals', 'module-switch-projects'])
    expect(view.find('module-hide-projects').exists()).toBe(false)
  })

  it('says what we tell people about a feature that is paused, without a switch', async () => {
    const api = new FakeApi().on('GET', '/modules', ok({ data: [data.pausedModule] }))
    const row = (await open(path, api)).get('features').get('[data-module="budgets"]')
    expect(row.text()).toContain('Paused for now')
    expect(row.text()).toContain('We are fixing budgets. Your records are safe.')
    expect(row.find('button').exists()).toBe(false)
  })

  it('says it to a member who cannot manage too', async () => {
    const api = asViewer()
    api.capabilities[data.ids.personal] = { ...data.viewerCapabilities, permissions: [], modules: data.pausedCapabilities.modules }
    const row = (await open(path, api)).get('features').get('[data-module="fx_ledger"]')
    expect(row.text()).toContain('Paused for now')
    expect(row.text()).toContain('We are fixing the list. Your records are safe.')
    expect(row.find('button').exists()).toBe(false)
  })

  it('switches a module on, names what came with it and rebuilds the navigation', async () => {
    const on = data.modules.map((item) => (item.key === 'projects' ? { ...item, state: 'enabled' as const, enabled: true } : item))
    const api = new FakeApi().on('PATCH', '/modules/*', ok({ data: on, meta: { changed: ['budgets', 'projects'] } }))
    const view = await open(path, api)
    const before = api.calls('GET', '/me/capabilities').length
    await toggle(view, 'switch', 'projects')
    expect(api.calls('PATCH', '/modules/projects')[0]?.body).toEqual({ enabled: true })
    expect(view.get('module-state-projects').text()).toBe('On')
    expect(view.get('toasts').text()).toContain('Clients and projects is on. Also turned on: Budgets.')
    expect(api.calls('GET', '/me/capabilities').length).toBe(before + 1)
  })

  it('explains module_required and module_unavailable, and the switch stays where it was', async () => {
    const api = new FakeApi().on('PATCH', '/modules/budgets', fail(409, 'module_required', { dependants: ['goals'] }))
    api.on('PATCH', '/modules/projects', fail(422, 'module_unavailable', { module: 'projects', reason: 'plan' }))
    const view = await open(path, api)
    await toggle(view, 'switch', 'budgets')
    expect(view.get('module-error-budgets').text()).toBe('Still needed by: Goals. Switch those off first.')
    expect(view.get('module-switch-budgets').get('[role="switch"]').attributes('aria-checked')).toBe('true')
    await toggle(view, 'switch', 'projects')
    expect(view.get('module-error-projects').text()).toBe('Your plan does not include this feature.')
  })

  it('hides a module for the member alone and keeps the rest of their arrangement', async () => {
    const api = new FakeApi()
    const view = await open(path, api)
    await toggle(view, 'hide', 'goals')
    expect(api.calls('PUT', '/me/ui-prefs')[0]?.body).toEqual({ ...data.uiPrefs, hidden_modules: ['zakat', 'goals'] })
  })

  it('writes the arrangement back to the workspace it was read from, whichever is open by then', async () => {
    const api = new FakeApi()
    const view = await open(path, api)
    api.on('GET', '/me/ui-prefs', () => {
      useState('workspaces:current').value = data.ids.shop
      return ok({ data: data.uiPrefs })
    })
    await toggle(view, 'hide', 'goals')
    expect(api.calls('PUT', '/me/ui-prefs')[0]?.headers['x-workspace-id']).toBe(data.ids.personal)
  })

  it('lets a member who cannot manage hide modules, from the capabilities alone', async () => {
    addMessages({ ar: { modules: { fx_ledger: { name: 'الدفتر' } } }, en: { modules: { fx_ledger: { name: 'Ledger' } } } })
    const api = asViewer()
    api.capabilities[data.ids.personal] = { ...data.viewerCapabilities, permissions: [] }
    const view = await open(path, api)
    expect(api.calls('GET', '/modules')).toHaveLength(0)
    expect(view.get('module-state-fx_ledger').text()).toBe('On')
    expect(view.get('module-state-fx_projects').text()).toBe('Off')
    expect(view.get('features').findAll('[data-testid^="module-switch"]')).toHaveLength(0)
    expect(view.find('module-hide-fx_ledger').exists()).toBe(true)
    expect(view.find('module-hide-fx_projects').exists()).toBe(false)
  })
})

describe('usage, activity and the workspace', () => {
  it('shows usage against the plan', async () => {
    const view = await open('/en/app/settings/usage', new FakeApi())
    const row = (metric: string) => view.get('usage').get(`[data-metric="${metric}"]`).text()
    expect(row('ai_credits')).toContain('Limit reached')
    expect(row('ai_credits')).toContain('1 Jan 2027')
    expect(row('storage_bytes')).toMatch(/150\s?MB/)
    expect(row('members')).toContain('no limit')
  })

  it('shows who did what', async () => {
    const view = await open('/en/app/settings/activity', new FakeApi())
    expect(view.get('activity').text()).toContain('Invited a member')
    expect(view.get('activity').text()).toContain('The system')
    expect(view.find('via-support').exists()).toBe(false)
  })

  it.each([
    ['/en/app/settings/activity', 'by support'],
    ['/app/settings/activity', 'عن طريق الدعم'],
  ])('marks what support did as the user: %s', async (path, label) => {
    const [first, second] = data.activity
    const api = new FakeApi().on('GET', '/activity', ok({ data: [{ ...first, via_support: true }, { ...second, via_support: false }], meta: { next_cursor: null } }))
    const view = await open(path, api)
    const labels = view.get('activity').findAll('[data-testid="via-support"]')
    expect(labels.map((item) => item.text())).toEqual([label])
  })

  it('does not call a member who paid from a private account the system', async () => {
    const api = new FakeApi().on('GET', '/activity', ok({ data: [{ ...data.activity[1], action: 'due.payment_added', subject_type: 'due' }], meta: { next_cursor: null } }))
    const text = (await open('/en/app/settings/activity', api)).get('activity').text()
    expect(text).toContain('A member, not named')
    expect(text).not.toContain('The system')
  })

  it('saves the workspace and shows the new name in the switcher', async () => {
    const api = new FakeApi().on('PATCH', '/workspaces/*', ({ body }) => ok({ data: { ...data.personal, ...body } }))
    const view = await open('/en/app/settings/workspace', api)
    await view.get('workspace-settings-form').get('input[name="name"]').setValue('Family')
    await view.get('workspace-settings-form').trigger('submit')
    await settle()
    expect(view.get('current-workspace').text()).toBe('Family')
  })

  it('closes the workspace only after its name and, when asked, a second factor', async () => {
    const api = new FakeApi().on('DELETE', '/workspaces/*', fail(403, 'two_factor_required')).on('POST', '/auth/2fa/challenge', noContent())
    const view = await open('/en/app/settings/workspace', api)
    await click(view, 'delete-workspace')
    const dialog = () => view.wrapper.get('dialog[open]')
    expect(dialog().get('[data-testid="confirm"]').attributes('disabled')).toBeDefined()
    await dialog().get('input[name="confirm_name"]').setValue('Home')
    await confirmOpen(view)
    api.on('DELETE', '/workspaces/*', noContent())
    await dialog().get('input[name="code"]').setValue('123456')
    await confirmOpen(view)
    expect(api.calls('POST', '/auth/2fa/challenge')[0]?.body).toEqual({ code: '123456' })
    await vi.waitFor(() => expect(view.path()).toBe('/en/app'))
    expect(view.get('current-workspace').text()).toBe('Al Noor Shop')
  })
})

describe('the account', () => {
  it('saves nothing into the account of somebody who signed in from another tab', async () => {
    const api = new FakeApi()
    const view = await open('/en/app/settings/profile', api)
    api.user = { ...data.user, id: data.ids.sara, name: 'Sara Nabil' }
    await view.get('profile-form').trigger('submit')
    await settle()
    expect(api.calls('PATCH', '/me')).toHaveLength(0)
    expect(view.get('form-error').text()).toContain('nothing was saved')
    expect(hardReload).toHaveBeenCalled()
  })

  it('changes no password there either', async () => {
    const api = new FakeApi()
    const view = await open('/en/app/settings/security', api)
    api.user = { ...data.user, id: data.ids.sara, name: 'Sara Nabil' }
    const form = view.get('password-form')
    for (const name of ['current_password', 'password', 'password_confirmation']) await form.get(`input[name="${name}"]`).setValue('new-password')
    await form.trigger('submit')
    await click(view, 'two-factor-enable')
    expect(api.requests.filter((request) => request.method !== 'GET')).toEqual([])
  })

  it('saves the profile and moves to the chosen language', async () => {
    const api = new FakeApi({ ...data.user, locale: 'en' })
    const view = await open('/en/app/settings/profile', api)
    await view.get('profile-form').get('select[name="locale"]').setValue('ar')
    await view.get('profile-form').trigger('submit')
    await vi.waitFor(() => expect(view.path()).toBe('/app/settings/profile'))
    expect(api.calls('PATCH', '/me')[0]?.body).toMatchObject({ locale: 'ar', name: data.user.name, phone: null })
  })

  it('changes the password with the current one', async () => {
    const api = new FakeApi()
    const view = await open('/en/app/settings/security', api)
    const form = view.get('password-form')
    await form.get('input[name="current_password"]').setValue('old-password')
    await form.get('input[name="password"]').setValue('new-password')
    await form.get('input[name="password_confirmation"]').setValue('new-password')
    await form.trigger('submit')
    await settle()
    expect(api.calls('PATCH', '/me')[0]?.body).toEqual({ password: 'new-password', current_password: 'old-password' })
  })

  it('switches two-step sign-in on and shows the recovery codes once', async () => {
    const api = new FakeApi()
      .on('POST', '/auth/2fa/enable', ok({ data: { secret: 'JBSWY3DPEHPK3PXP', otpauth_url: 'otpauth://totp/x?secret=JBSWY3DPEHPK3PXP' } }))
      .on('POST', '/auth/2fa/confirm', ok({ data: { recovery_codes: ['aaaa-1111', 'bbbb-2222'] } }))
    const view = await open('/en/app/settings/security', api)
    await click(view, 'two-factor-enable')
    expect(view.find('qr-code').exists()).toBe(true)
    expect(view.get('two-factor-secret').text()).toBe('JBSWY3DPEHPK3PXP')
    await view.get('two-factor-setup').get('input[name="code"]').setValue('123456')
    await view.get('two-factor-setup').trigger('submit')
    await settle()
    expect(view.get('recovery-codes').text()).toContain('aaaa-1111')
    await click(view, 'recovery-done')
    expect(view.find('recovery-codes').exists()).toBe(false)
    expect(view.wrapper.html()).not.toContain('aaaa-1111')
    expect(view.get('two-factor-status').text()).toBe('On')
  })

  it('switches it off with a code', async () => {
    const api = new FakeApi({ ...data.user, two_factor_enabled: true }).on('POST', '/auth/2fa/disable', noContent())
    const view = await open('/en/app/settings/security', api)
    await click(view, 'two-factor-disable')
    await view.wrapper.get('dialog[open] input[name="code"]').setValue('١٢٣ ٤٥٦')
    await confirmOpen(view)
    expect(api.calls('POST', '/auth/2fa/disable')[0]?.body).toEqual({ code: '123456' })
    expect(view.get('two-factor-status').text()).toBe('Off')
  })

  it('signs another device out, never this one', async () => {
    const api = new FakeApi().on('DELETE', '/me/devices/*', noContent())
    const view = await open('/en/app/settings/devices', api)
    expect(view.find(`revoke-${data.ids.thisDevice}`).exists()).toBe(false)
    await click(view, `revoke-${data.ids.phone}`)
    await confirmOpen(view)
    expect(api.calls('DELETE', `/me/devices/${data.ids.phone}`)).toHaveLength(1)
  })
})

describe('your data', () => {
  const path = '/en/app/settings/data'
  const copy = (change: Partial<typeof data.dataExport> = {}) => ok({ data: { ...data.dataExport, ...change } })

  it('prepares a copy, waits for it and downloads it', async () => {
    const api = new FakeApi().on('POST', '/me/data-export', { status: 202, body: copy({ status: 'queued', size: null, ready_at: null, expires_at: null }).body })
    api.on('POST', '/me/data-export/link', ok({ data: { url: 'https://api.test/data-exports/1/download?signature=x', expires_at: '2027-01-10T12:05:00Z' } }))
    const view = await open(path, api)
    expect(view.find('download-copy').exists()).toBe(false)

    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    await view.get('prepare-copy').trigger('click')
    await vi.waitFor(() => expect(view.find('copy-preparing').exists()).toBe(true))
    expect(view.find('prepare-copy').exists()).toBe(false)
    // Still not ready, one lost answer, then there.
    api.on('GET', '/me/data-export', copy({ status: 'queued' }))
    await vi.advanceTimersByTimeAsync(5000)
    api.on('GET', '/me/data-export', fail(503, 'service_unavailable'))
    await vi.advanceTimersByTimeAsync(5000)
    expect(view.find('copy-preparing').exists()).toBe(true)
    api.on('GET', '/me/data-export', copy())
    await vi.advanceTimersByTimeAsync(5000)
    vi.useRealTimers()
    await settle()
    expect(view.get('copy-ready').text()).toContain('1.5 MB')

    await click(view, 'download-copy')
    expect(startDownload).toHaveBeenCalledWith('https://api.test/data-exports/1/download?signature=x')
  })

  it('stops asking when the page is left', async () => {
    const api = new FakeApi().on('POST', '/me/data-export', { status: 202, body: copy({ status: 'queued' }).body })
    const view = await open(path, api)
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    await view.get('prepare-copy').trigger('click')
    await vi.waitFor(() => expect(view.find('copy-preparing').exists()).toBe(true))
    const before = api.calls('GET', '/me/data-export').length
    view.wrapper.unmount()
    await vi.advanceTimersByTimeAsync(20_000)
    expect(api.calls('GET', '/me/data-export')).toHaveLength(before)
  })

  it('says when a copy failed, and offers a new one', async () => {
    const view = await open(path, new FakeApi().on('GET', '/me/data-export', copy({ status: 'failed' })))
    expect(view.find('copy-failed').exists()).toBe(true)
    expect(view.find('prepare-copy').exists()).toBe(true)
  })

  it('says when a copy is no longer there', async () => {
    const later = await open(path, new FakeApi().on('GET', '/me/data-export', copy({ status: 'expired' })))
    expect(later.find('copy-expired').exists()).toBe(true)
    expect(later.find('download-copy').exists()).toBe(false)
  })

  it('asks for the second factor and goes on with what was asked', async () => {
    const api = new FakeApi().on('POST', '/me/data-export', fail(403, 'two_factor_required')).on('POST', '/auth/2fa/challenge', noContent())
    const view = await open(path, api)
    await click(view, 'prepare-copy')
    await view.wrapper.get('dialog[open] input[name="code"]').setValue('123456')
    api.on('POST', '/me/data-export', { status: 202, body: copy({ status: 'queued' }).body })
    await confirmOpen(view)
    expect(api.calls('POST', '/auth/2fa/challenge')[0]?.body).toEqual({ code: '123456' })
    expect(api.calls('POST', '/me/data-export')).toHaveLength(2)
    expect(view.find('copy-preparing').exists()).toBe(true)
  })

  it('says what goes, and deletes the account with the password', async () => {
    const api = new FakeApi().on('DELETE', '/me', fail(422, 'validation_failed', { fields: { password: ['Not right.'] } }))
    const view = await open(path, api)
    expect(view.get('closes').text()).toContain('Home')
    expect(view.get('leaves').text()).toContain('Al Noor Shop')
    expect(view.get('delete-card').text()).toContain('30 days')
    await click(view, 'delete-account')
    expect(view.wrapper.get('dialog[open] [data-testid="confirm"]').attributes('disabled')).toBeDefined()
    await view.wrapper.get('dialog[open] input[name="password"]').setValue('wrong')
    await confirmOpen(view)
    expect(view.wrapper.get('dialog[open]').text()).toContain('Not right.')
    expect(hardNavigate).not.toHaveBeenCalled()

    api.on('DELETE', '/me', noContent())
    await view.wrapper.get('dialog[open] input[name="password"]').setValue('right')
    await confirmOpen(view)
    expect(api.calls('DELETE', '/me').at(-1)?.body).toEqual({ password: 'right' })
    expect(hardNavigate).toHaveBeenCalledWith('/en/auth/sign-in?session=deleted')
  })

  it('does not offer it while other people work in a workspace', async () => {
    const deletion = { ...data.accountDeletion, owned: [{ id: data.ids.personal, name: 'Home', other_members: 2 }] }
    const view = await open(path, new FakeApi().on('GET', '/me/deletion', ok({ data: deletion })))
    expect(view.get('in-the-way').text()).toContain('Home')
    expect(view.find('delete-account').exists()).toBe(false)
  })
})
