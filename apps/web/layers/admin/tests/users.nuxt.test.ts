import { mockNuxtImport } from '@nuxt/test-utils/runtime'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useRouter } from '#imports'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import { noActivity } from '../../analytics/tests/fixtures/analytics'
import * as admin from './fixtures/admin'
import { AdminApi, RIGHT_CODE } from './support/admin-api'
import { click, confirm, dialog, holdBack, plain, type View } from './support/view'

const { hardNavigate } = vi.hoisted(() => ({ hardNavigate: vi.fn() }))
mockNuxtImport('hardNavigate', () => hardNavigate)

isolateTests()
beforeEach(() => hardNavigate.mockReset())

const saraPath = `/en/admin/users/${admin.ids.sara}`
const saraApi = `/admin/users/${admin.ids.sara}`
const toasts = (view: View) => plain(view.get('toasts').text())

describe('the list of users', () => {
  it('shows every user with the state in words', async () => {
    const view = await open('/en/admin/users', new AdminApi())
    const text = view.get('users').text()
    for (const part of ['Sara Nabil', 'karim.adel@example.com', 'Suspended', 'Super-admin', 'Email not confirmed']) expect(text).toContain(part)
    expect(view.get('users').get(`[data-user-id="${admin.ids.sara}"]`).attributes('href')).toBe(saraPath)
  })

  it('takes search, filters and order from the address, and drops values the API would refuse', async () => {
    const api = new AdminApi()
    await open('/en/admin/users?search=sara&suspended=false&verified=maybe&sort=-name', api)
    expect(Object.fromEntries(api.calls('GET', '/admin/users').at(-1)!.query)).toEqual({ search: 'sara', 'filter[suspended]': 'false', sort: '-name', limit: '25' })
  })

  it('writes a filter into the address, loads again, and clears', async () => {
    const api = new AdminApi()
    const view = await open('/en/admin/users', api)
    await view.wrapper.get('select[name="suspended"]').setValue('true')
    await view.wrapper.get('select[name="verified"]').setValue('true')
    await settle()
    expect(view.path()).toBe('/en/admin/users?suspended=true&verified=true')
    expect(view.get('empty-state').text()).toContain('Nothing matches these filters.')
    await click(view, 'clear-filters')
    expect(view.path()).toBe('/en/admin/users')
    expect(view.find('users').exists()).toBe(true)
  })

  it('searches on Enter without waiting', async () => {
    const api = new AdminApi()
    const view = await open('/en/admin/users', api)
    await view.wrapper.get('input[name="search"]').setValue('karim')
    await view.wrapper.get('form[role="search"]').trigger('submit')
    await settle()
    expect(api.calls('GET', '/admin/users').at(-1)?.query.get('search')).toBe('karim')
    expect(view.get('users').text()).not.toContain('Sara')
  })

  it('loads more', async () => {
    const api = new AdminApi().read('/admin/users', ({ query }) => (query.get('cursor') ? ok({ data: [admin.karim], meta: { next_cursor: null } }) : ok({ data: [admin.sara], meta: { next_cursor: 'c2' } })))
    const view = await open('/en/admin/users', api)
    await click(view, 'load-more')
    expect(view.get('users').text()).toContain('karim.adel@example.com')
    expect(view.find('load-more').exists()).toBe(false)
  })

  it('says when it cannot load, and tries again', async () => {
    const api = new AdminApi().on('GET', '/admin/users', fail(500, 'server_error'))
    const view = await open('/en/admin/users', api)
    api.on('GET', '/admin/users', ok({ data: [admin.sara], meta: { next_cursor: null } }))
    await view.get('error-state').get('button').trigger('click')
    await settle()
    expect(view.get('users').text()).toContain('sara@example.com')
  })
})

describe('the support note', () => {
  const field = (view: View) => view.get('support-note').get('textarea')
  const save = async (view: View) => {
    await view.get('support-note').get('form').trigger('submit')
    await settle()
  }

  it('shows what admins keep, who wrote it and when, and saves another', async () => {
    const api = new AdminApi()
    const view = await open(saraPath, api)
    expect((field(view).element as HTMLTextAreaElement).value).toBe('Asked for a logo on the invoice.')
    expect(plain(view.get('note-by').text())).toContain(admin.session.user.name)
    expect(view.get('save-note').attributes('disabled')).toBeDefined()
    await field(view).setValue(' Mostly here for invoices. ')
    await save(view)
    expect(api.calls('PUT', `${saraApi}/note`)[0]?.body).toEqual({ note: 'Mostly here for invoices.' })
    expect((field(view).element as HTMLTextAreaElement).value).toBe('Mostly here for invoices.')
    expect(toasts(view)).toContain('Note saved.')
  })

  it('takes nothing away that was typed while it was saved', async () => {
    const view = await open(saraPath, new AdminApi())
    await field(view).setValue('Mostly here')
    const letThrough = holdBack('PUT', `${saraApi}/note`)
    await save(view)
    // What was there before, typed again on purpose.
    await field(view).setValue('Asked for a logo on the invoice.')
    await letThrough()
    expect((field(view).element as HTMLTextAreaElement).value).toBe('Asked for a logo on the invoice.')
    expect(view.get('save-note').attributes('disabled')).toBeUndefined()
  })

  it('removes it when it is saved empty', async () => {
    const api = new AdminApi()
    const view = await open(saraPath, api)
    await field(view).setValue('  ')
    await save(view)
    expect(api.calls('PUT', `${saraApi}/note`)[0]?.body).toEqual({ note: null })
    expect(view.find('note-by').exists()).toBe(false)
    expect(toasts(view)).toContain('Note removed.')
  })

  it('keeps what is typed when the answer got lost or another change came back', async () => {
    const api = new AdminApi().write('PUT', `${saraApi}/note`, { status: 502 }).write('POST', `${saraApi}/sign-out`, () => ok({ data: { ...admin.sara, devices: [] }, meta: { devices: 2 } }))
    const view = await open(saraPath, api)
    await field(view).setValue('Half a sent')
    await save(view)
    expect(view.get('note-error').text()).toContain('may have been saved')
    await click(view, 'sign-out-everywhere')
    await confirm(view)
    expect((field(view).element as HTMLTextAreaElement).value).toBe('Half a sent')
    void useRouter().push('/en/admin/users')
    await settle()
    expect(dialog(view).text()).toContain('Leave without saving?')
  })
})

describe('what a user does', () => {
  it('counts what they wrote to us, and leads to it', async () => {
    const api = new AdminApi().read('/admin/feedback/summary', ({ query }) => ok({ data: { counts: query.has('filter[user_id]') ? { new: 1, planned: 0, done: 1, declined: 0 } : admin.feedbackSummary.counts, newest_new: null } }))
    const view = await open(saraPath, api)
    expect(api.calls('GET', '/admin/feedback/summary').some((call) => call.query.get('filter[user_id]') === admin.ids.sara)).toBe(true)
    expect(view.get('messages-tile').text()).toMatch(/2$/)
    expect(view.get('messages-tile').get('a').attributes('href')).toBe(`/en/admin/feedback?user_id=${admin.ids.sara}`)
  })

  it('leads nowhere when they wrote nothing, and has no such figure without the section', async () => {
    const none = new AdminApi().read('/admin/feedback/summary', () => ok({ data: { counts: { new: 0, planned: 0, done: 0, declined: 0 }, newest_new: null } }))
    let view = await open(saraPath, none)
    expect(view.get('messages-tile').text()).toMatch(/0$/)
    expect(view.get('messages-tile').find('a').exists()).toBe(false)
    view.wrapper.unmount()
    view = await open(saraPath, new AdminApi().read('/admin/session', () => ok({ data: { ...admin.session, sections: ['users'] } })))
    expect(view.find('messages-tile').exists()).toBe(false)
  })

  it('says when they were here, how far they got and how much they asked Claude', async () => {
    vi.useFakeTimers({ now: new Date('2026-12-31T18:00:00Z'), toFake: ['Date'] })
    const view = await open(saraPath, new AdminApi())
    const figures = plain(view.get('figures').text())
    expect(figures).toMatch(/^Last heretoday, /)
    expect(figures).toContain('Claude this month212 requests')
    expect(figures).toContain('$3.10')
    expect(view.get('days-used').text()).toContain('Here on 23 of the last 30 days')
    expect(view.get('days-used').findAll('[data-used="true"]')).toHaveLength(23)
    expect(view.get('days-used').get('[role="img"]').attributes('aria-label')).toMatch(/^Used the app on: 2 Dec, 3 Dec, 5 Dec,.* and 31 Dec$/)
    expect(view.get('first-steps').get('[data-step="signed_up"]').text()).toMatch(/^Signed up22 Nov, /)
    expect(view.get('first-steps').get('[data-step="first_transaction"]').text()).toBe('First transactionNot yet')
    expect(view.get('write').attributes('href')).toBe('mailto:sara@example.com')
    expect(plain(view.get('write').text())).toBe('Write to Sara')
  })

  it('writes to the address as it is, whatever is in it', async () => {
    const api = new AdminApi()
    api.users = api.users.map((user) => (user.id === admin.ids.sara ? { ...user, email: 'sara?bcc=all&100%@example.com' } : user))
    const view = await open(saraPath, api)
    expect(view.get('write').attributes('href')).toBe('mailto:sara%3Fbcc%3Dall%26100%25@example.com')
  })

  it('has words for somebody who was never here', async () => {
    const view = await open(saraPath, new AdminApi().read('/admin/users/*/activity', () => ok({ data: noActivity })))
    expect(view.get('figures').text()).toContain('Last hereNot yet')
    expect(view.get('days-used').get('[role="img"]').attributes('aria-label')).toBe('Did not use the app on any of these days')
  })

  it('stays whole when one of these cannot be asked, and asks again', async () => {
    const api = new AdminApi().read('/admin/users/*/activity', () => fail(500, 'server_error'))
    const view = await open(saraPath, api)
    expect(view.get('facts').text()).toContain('sara@example.com')
    expect(view.find('days-used').exists()).toBe(false)
    api.read('/admin/users/*/activity', () => ok({ data: noActivity }))
    await view.get('tile-error').get('button').trigger('click')
    await settle()
    expect(view.find('days-used').exists()).toBe(true)
  })

  it('asks only for the sections the panel has', async () => {
    const api = new AdminApi().on('GET', '/admin/session', ok({ data: { ...admin.session, sections: ['users'] } }))
    const view = await open(saraPath, api)
    expect(plain(view.get('figures').text())).toBe('Joined1 Dec 2026')
    expect(api.requests.map((request) => request.path).filter((path) => /activity|\/ai|feedback/.test(path))).toEqual([])
  })
})

describe('one user', () => {
  it('shows the facts, workspaces and devices', async () => {
    const view = await open(saraPath, new AdminApi())
    const facts = view.get('facts').text()
    for (const part of ['sara@example.com', 'Confirmed on 1 Dec 2026', '+201001234567', 'Africa/Cairo', admin.ids.sara]) expect(facts).toContain(part)
    expect(view.get('user-workspaces').text()).toContain('Closed')
    expect(view.get('user-devices').text()).toContain('Pixel 9')
  })

  it('says so when there is no such user', async () => {
    const view = await open('/en/admin/users/nobody', new AdminApi())
    expect(view.get('missing').text()).toContain('There is no user at this address.')
    expect(view.find('error-state').exists()).toBe(false)
  })

  it('suspends with a reason and restores', async () => {
    const api = new AdminApi()
    const view = await open(saraPath, api)
    await click(view, 'suspend')
    expect(plain(dialog(view).text())).toContain('Suspend Sara Nabil?')
    expect(dialog(view).get('[data-testid="confirm"]').attributes('disabled')).toBeDefined()
    await dialog(view).get('textarea').setValue('  Chargeback fraud ')
    await confirm(view)
    expect(api.calls('POST', `${saraApi}/suspend`)[0]?.body).toEqual({ reason: 'Chargeback fraud' })
    expect(view.find('suspended-notice').exists()).toBe(true)
    expect(view.find('impersonate').exists()).toBe(false)

    await click(view, 'restore')
    await confirm(view)
    expect(view.find('suspended-notice').exists()).toBe(false)
    expect(toasts(view)).toContain('Sara Nabil can sign in again.')
  })

  it('says when somebody deleted their own account, and until when it can come back', async () => {
    const deleted = { ...admin.karim, purge_after: '2027-01-19T12:00:00Z' }
    const view = await open(`/en/admin/users/${deleted.id}`, new AdminApi().read('/admin/users/*', () => ok({ data: deleted })))
    const notice = plain(view.get('suspended-notice').text())
    expect(notice).toContain('This person deleted their account')
    expect(notice).toContain('2027')
  })

  it('explains a refusal in the dialog', async () => {
    const api = new AdminApi().write('POST', '/admin/users/*/suspend', fail(409, 'user_already_suspended'))
    const view = await open(saraPath, api)
    await click(view, 'suspend')
    await dialog(view).get('textarea').setValue('Fraud')
    await confirm(view)
    expect(dialog(view).text()).toContain('This user is suspended already.')
  })

  it('signs a device out, and everything', async () => {
    const api = new AdminApi()
    const view = await open(saraPath, api)
    await click(view, `revoke-${admin.ids.phone}`)
    expect(plain(dialog(view).text())).toContain('Sara Nabil will need the password to sign in again on Pixel 9.')
    await confirm(view)
    expect(api.calls('DELETE', `${saraApi}/devices/${admin.ids.phone}`)).toHaveLength(1)
    expect(view.get('user-devices').text()).not.toContain('Pixel 9')
    await click(view, 'sign-out-everywhere')
    await confirm(view)
    expect(toasts(view)).toContain('Sara Nabil is signed out everywhere. Devices: 2.')
    expect(view.find('user-devices').exists()).toBe(false)
  })

  it('offers neither suspension nor sign-in for a super-admin, and warns about the own account', async () => {
    const view = await open(`/en/admin/users/${admin.superAdmin.id}`, new AdminApi())
    expect(view.find('suspend').exists()).toBe(false)
    expect(view.find('impersonate').exists()).toBe(false)
    expect(view.get('super-admin-note').text()).toContain('from the console')
    await click(view, 'sign-out-everywhere')
    expect(dialog(view).text()).toContain('This is your own account')
  })

  it('leaves the panel when the admin signed their own account out', async () => {
    const api = new AdminApi()
    const view = await open(`/en/admin/users/${admin.superAdmin.id}`, api)
    api.write('POST', '/admin/users/*/sign-out', () => {
      api.user = null
      return ok({ data: { ...admin.superAdmin, devices: [] }, meta: { devices: 1 } })
    })
    await click(view, 'sign-out-everywhere')
    await confirm(view)
    expect(hardNavigate).toHaveBeenCalledWith('/en/auth/sign-in')
    expect(view.get('toasts').text()).toBe('')
  })
})

describe('the second factor', () => {
  async function asked() {
    const api = new AdminApi()
    api.recent = false
    const view = await open(saraPath, api)
    await click(view, 'sign-out-everywhere')
    await confirm(view)
    expect(dialog(view).text()).toContain('Confirm it is you')
    return { api, view }
  }
  const answer = async (view: View, code: string) => {
    await view.get('second-factor-form').get('input').setValue(code)
    await view.get('second-factor-form').trigger('submit')
    await settle()
  }
  const sent = (api: AdminApi) => api.calls('POST', `${saraApi}/sign-out`).length

  it('is asked for, proved without a challenge, and the change is sent once more', async () => {
    const { api, view } = await asked()
    expect(sent(api)).toBe(1)
    await answer(view, ` ${RIGHT_CODE} `)
    expect(api.calls('POST', '/auth/2fa/challenge')[0]?.body).toEqual({ code: RIGHT_CODE })
    expect(sent(api)).toBe(2)
    expect(view.wrapper.findAll('dialog[open]')).toHaveLength(0)
    expect(toasts(view)).toContain('Sara Nabil is signed out everywhere.')
  })

  it('stays open on a wrong code, says why, and takes the next one', async () => {
    const { api, view } = await asked()
    await answer(view, '000000')
    expect(view.get('second-factor-error').text()).toBe('That code is not right, or it was already used. Check it, or wait for the next one.')
    expect(sent(api)).toBe(1)
    await answer(view, RIGHT_CODE)
    expect(sent(api)).toBe(2)
  })

  it('says what the code is for, and gives the change up when the page is left', async () => {
    const { api, view } = await asked()
    expect(plain(view.get('second-factor-about').text())).toBe('Sign Sara Nabil out everywhere?')
    await useRouter().push('/en/admin/users')
    await settle()
    expect(view.wrapper.findAll('dialog[open]')).toHaveLength(0)
    expect(sent(api)).toBe(1)
    expect(api.calls('POST', '/auth/2fa/challenge')).toHaveLength(0)
  })

  it('keeps the confirmation open while the change is running, so its outcome is always seen', async () => {
    const { api, view } = await asked()
    api.write('POST', '/admin/users/*/sign-out', fail(500, 'server_error'))
    const confirmation = view.wrapper.findAll('dialog[open]').find((item) => item.find('[data-testid="confirm"]').exists())!
    const element = confirmation.element as HTMLDialogElement
    expect(confirmation.get('[data-testid="cancel"]').attributes('disabled')).toBeDefined()
    const escape = new Event('cancel', { cancelable: true })
    element.dispatchEvent(escape)
    expect(escape.defaultPrevented).toBe(true)
    await confirmation.trigger('click')
    expect(element.open).toBe(true)
    await answer(view, RIGHT_CODE)
    expect(element.open).toBe(true)
    expect(confirmation.get('[role="alert"]').text()).not.toBe('')
    expect(confirmation.get('[data-testid="cancel"]').attributes('disabled')).toBeUndefined()
  })

  it('takes a recovery code', async () => {
    const { api, view } = await asked()
    await click(view, 'second-factor-toggle')
    api.on('POST', '/auth/2fa/challenge', () => {
      api.recent = true
      return ok({ data: {} })
    })
    await answer(view, 'abcd-efgh')
    expect(api.calls('POST', '/auth/2fa/challenge')[0]?.body).toEqual({ recovery_code: 'abcd-efgh' })
    expect(sent(api)).toBe(2)
  })

  it('changes nothing when it is cancelled, and can be asked again', async () => {
    const { api, view } = await asked()
    await click(view, 'second-factor-cancel')
    expect(sent(api)).toBe(1)
    expect(dialog(view).text()).toContain('Nothing was changed, because no code was entered.')
    await confirm(view)
    await answer(view, RIGHT_CODE)
    expect(sent(api)).toBe(3)
    expect(toasts(view)).toContain('Sara Nabil is signed out everywhere.')
  })

  it('repeats the change once only', async () => {
    const { api, view } = await asked()
    api.on('POST', '/auth/2fa/challenge', ok({ data: {} }))
    await answer(view, RIGHT_CODE)
    expect(sent(api)).toBe(2)
    expect(dialog(view).text()).toContain('The code was not accepted in time.')
  })
})

describe('signing in as a user', () => {
  it('needs a reason of 10 characters, explains itself, and opens the app with a full page load', async () => {
    const api = new AdminApi()
    const view = await open(saraPath, api)
    await click(view, 'impersonate')
    expect(plain(dialog(view).text())).toContain('Sign in as Sara Nabil?')
    expect(dialog(view).text()).toContain('30 minutes at most')
    expect(dialog(view).text()).toContain('recorded')
    const button = () => dialog(view).get('[data-testid="confirm"]').attributes('disabled')
    await dialog(view).get('textarea').setValue('Ticket 1  ')
    expect(button()).toBeDefined()
    await dialog(view).get('textarea').setValue('x'.repeat(501))
    expect(button()).toBeDefined()
    await dialog(view).get('textarea').setValue('Ticket 1482: cannot find an invoice')
    await confirm(view)
    expect(api.calls('POST', '/admin/impersonations')[0]?.body).toEqual({ user_id: admin.ids.sara, reason: 'Ticket 1482: cannot find an invoice' })
    expect(hardNavigate).toHaveBeenCalledExactlyOnceWith('/en/app')
  })

  it('stays in Arabic for an Arabic panel', async () => {
    const view = await open(`/admin/users/${admin.ids.sara}`, new AdminApi())
    await click(view, 'impersonate')
    await dialog(view).get('textarea').setValue('لا تجد الفاتورة رقم 12')
    await confirm(view)
    expect(hardNavigate).toHaveBeenCalledWith('/app')
  })

  it('explains a refusal and stays', async () => {
    const api = new AdminApi().write('POST', '/admin/impersonations', fail(422, 'cannot_impersonate_super_admin'))
    const view = await open(saraPath, api)
    await click(view, 'impersonate')
    await dialog(view).get('textarea').setValue('Ticket 1482, invoice')
    await confirm(view)
    expect(dialog(view).text()).toContain('You cannot sign in as a super-admin.')
    expect(hardNavigate).not.toHaveBeenCalled()
  })
})
