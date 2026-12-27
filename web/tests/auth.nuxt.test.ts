import { mockNuxtImport } from '@nuxt/test-utils/runtime'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as data from './fixtures/data'
import { FakeApi, challenged, fail, noContent, ok, signedIn } from './support/fake-api'
import { isolateTests, open, settle } from './support/nuxt'

// The screens a guest sees: sign in with the second factor, register, the emailed links, and an invitation.

const { hardNavigate } = vi.hoisted(() => ({ hardNavigate: vi.fn() }))
mockNuxtImport('hardNavigate', () => hardNavigate)

isolateTests()
beforeEach(() => hardNavigate.mockReset())

type View = Awaited<ReturnType<typeof open>>

async function fill(view: View, form: string, values: Record<string, string>): Promise<void> {
  for (const [name, value] of Object.entries(values)) await view.get(form).get(`input[name="${name}"]`).setValue(value)
  await view.get(form).trigger('submit')
  await settle()
}
const arrives = (view: View, path: string) => vi.waitFor(() => expect(view.path()).toBe(path))
const credentials = { email: 'abdo@example.com', password: 'secret-password' }

describe('sign in', () => {
  it('sends a guest from /app to sign in and back to the page they wanted', async () => {
    const api = new FakeApi(null)
    const view = await open('/en/app/settings/profile', api)
    await arrives(view, '/en/auth/sign-in?redirect=/en/app/settings/profile')
    await settle()
    await fill(view, 'sign-in-form', credentials)
    await arrives(view, '/en/app/settings/profile')
    expect(api.calls('POST', '/auth/login')[0]?.body).toEqual({ ...credentials, remember: false })
  })

  it('does not follow a return path to another site', async () => {
    const view = await open(`/en/auth/sign-in?redirect=${encodeURIComponent('/\t/evil.example')}`, new FakeApi(null))
    await fill(view, 'sign-in-form', credentials)
    // Without a usable return path the product opens in the language of the account.
    await arrives(view, '/app')
  })

  it('shows why it was refused, and the messages per field', async () => {
    const api = new FakeApi(null).on('POST', '/auth/login', fail(422, 'invalid_credentials', {}, 'Wrong email or password.'))
    const view = await open('/en/auth/sign-in', api)
    await fill(view, 'sign-in-form', credentials)
    expect(view.get('form-error').text()).toBe('Wrong email or password.')

    api.on('POST', '/auth/login', fail(422, 'validation_failed', { fields: { email: ['The email is required.'] } }))
    await fill(view, 'sign-in-form', { email: '' })
    const email = view.get('sign-in-form').get('input[name="email"]')
    expect(email.attributes('aria-invalid')).toBe('true')
    expect(view.wrapper.get(`#${email.attributes('aria-describedby')}`).text()).toBe('The email is required.')
  })

  it('says that the session ended when that is why they are here', async () => {
    const view = await open('/en/auth/sign-in?redirect=/en/app&session=ended', new FakeApi(null))
    expect(view.get('sign-in-notice').text()).toContain('You were signed out.')
  })

  it('takes a pasted code with a space and Arabic digits', async () => {
    const api = new FakeApi(null).on('POST', '/auth/login', ok({ data: challenged('ch-1') })).on('POST', '/auth/2fa/challenge', fail(422, 'two_factor_invalid'))
    const view = await open('/en/auth/sign-in', api)
    await fill(view, 'sign-in-form', credentials)
    const code = view.get('two-factor-form').get('input[name="code"]')
    // A length limit of 6 would cut "123 456" short.
    expect(code.attributes('maxlength')).toBeUndefined()
    await fill(view, 'two-factor-form', { code: '123 456' })
    await fill(view, 'two-factor-form', { code: '١٢٣٤٥٦' })
    expect(api.calls('POST', '/auth/2fa/challenge').map((call) => call.body?.code)).toEqual(['123456', '123456'])
  })

  it('says how long to wait after too many attempts', async () => {
    const view = await open('/en/auth/sign-in', new FakeApi(null).on('POST', '/auth/login', fail(429, 'rate_limited', { retry_after: 45 })))
    await fill(view, 'sign-in-form', credentials)
    expect(view.get('form-error').text()).toBe('Too many attempts. Try again in 45 seconds.')
  })

  it('asks for the second factor, survives a wrong code, and enters', async () => {
    const api = new FakeApi(null).on('POST', '/auth/login', ok({ data: challenged('ch-1') })).on('POST', '/auth/2fa/challenge', fail(422, 'two_factor_invalid', {}, 'Wrong code.'))
    const view = await open('/en/auth/sign-in?redirect=/en/app', api)
    await fill(view, 'sign-in-form', credentials)
    await fill(view, 'two-factor-form', { code: '000000' })
    expect(view.get('form-error').text()).toBe('Wrong code.')

    api.on('POST', '/auth/2fa/challenge', () => {
      api.user = data.user
      return ok({ data: signedIn(data.user) })
    })
    await fill(view, 'two-factor-form', { code: '123456' })
    await arrives(view, '/en/app')
    expect(api.calls('POST', '/auth/2fa/challenge').at(-1)?.body).toEqual({ code: '123456', challenge: 'ch-1' })
  })

  it('accepts a recovery code, and starts over when the challenge ran out', async () => {
    const api = new FakeApi(null).on('POST', '/auth/login', ok({ data: challenged('ch-1') })).on('POST', '/auth/2fa/challenge', fail(422, 'two_factor_challenge_expired', {}, 'Sign in again.'))
    const view = await open('/en/auth/sign-in', api)
    await fill(view, 'sign-in-form', credentials)
    await view.get('toggle-recovery').trigger('click')
    await fill(view, 'two-factor-form', { recovery_code: 'abcd-efgh' })
    expect(api.calls('POST', '/auth/2fa/challenge')[0]?.body).toEqual({ recovery_code: 'abcd-efgh', challenge: 'ch-1' })
    expect(view.get('sign-in-form').text()).toContain('Sign in again.')
  })

  it('does not show the form to somebody who is signed in', async () => {
    const view = await open('/en/auth/sign-in?redirect=/en/app/settings/devices', new FakeApi())
    await arrives(view, '/en/app/settings/devices')
  })
})

describe('register and the emailed links', () => {
  it('creates the account in the language of the page', async () => {
    const api = new FakeApi(null)
    const zone = Intl.DateTimeFormat.prototype.resolvedOptions
    vi.spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions').mockImplementation(function (this: Intl.DateTimeFormat) {
      return { ...zone.call(this), timeZone: 'Asia/Calcutta' }
    })
    const view = await open('/auth/register', api)
    await fill(view, 'register-form', { name: 'Mona', ...credentials })
    // Nothing is sent before the person agreed.
    expect(api.calls('POST', '/auth/register')).toHaveLength(0)
    expect(view.get('register-form').get('input[name="agree"]').attributes('aria-invalid')).toBe('true')
    await view.get('register-form').get('input[name="agree"]').setValue(true)
    await fill(view, 'register-form', {})
    await arrives(view, '/app')
    expect(api.calls('POST', '/auth/register')[0]?.body).toMatchObject({ name: 'Mona', email: credentials.email, locale: 'ar', timezone: 'Asia/Kolkata', terms_version: LEGAL_VERSION })
    vi.restoreAllMocks()
  })

  it('asks for a reset link', async () => {
    const api = new FakeApi(null)
    const view = await open('/en/auth/forgot-password', api)
    await fill(view, 'forgot-form', { email: credentials.email })
    expect(view.get('forgot-sent').text()).toContain(credentials.email)
  })

  it('sets a new password from the link, and refuses two that differ', async () => {
    const api = new FakeApi(null)
    const view = await open('/en/auth/reset-password?token=t-1&email=abdo%40example.com', api)
    await fill(view, 'reset-form', { password: 'new-password', password_confirmation: 'other' })
    expect(api.calls('POST', '/auth/password/reset')).toHaveLength(0)
    await fill(view, 'reset-form', { password_confirmation: 'new-password' })
    expect(api.calls('POST', '/auth/password/reset')[0]?.body).toEqual({ email: 'abdo@example.com', token: 't-1', password: 'new-password' })
    expect(view.find('reset-done').exists()).toBe(true)
  })

  it.each(['/en/auth/reset-password', '/en/auth/reset-password?token=t-1&email=a%40b.c'])('offers a new link when the reset link does not work: %s', async (path) => {
    const view = await open(path, new FakeApi(null).on('POST', '/auth/password/reset', fail(422, 'reset_link_invalid')))
    if (path.includes('token')) await fill(view, 'reset-form', { password: 'new-password', password_confirmation: 'new-password' })
    expect(view.get('reset-invalid').get('a').attributes('href')).toBe('/en/auth/forgot-password')
  })

  it('confirms the email address for a guest', async () => {
    const api = new FakeApi(null).on('POST', '/auth/email/verify', ok({ data: data.user }))
    const view = await open('/en/auth/verify-email?token=v-1', api)
    expect(api.calls('POST', '/auth/email/verify')[0]?.body).toEqual({ token: 'v-1' })
    expect(view.find('verify-done').exists()).toBe(true)
  })

  it('sends the confirmation link again when it does not work', async () => {
    const api = new FakeApi({ ...data.user, email_verified: false }).on('POST', '/auth/email/verify', fail(422, 'verification_link_invalid'))
    const view = await open('/en/auth/verify-email?token=old', api)
    expect(view.find('verify-invalid').exists()).toBe(true)
    await view.get('resend-verification').trigger('click')
    await settle()
    expect(view.find('verify-resent').exists()).toBe(true)
  })
})

describe('an invitation', () => {
  const joined = { ...data.shop, role: data.member }

  it('shows a guest who invites them to what, and carries the address and the way back', async () => {
    const view = await open('/en/invites/tok-1', new FakeApi(null))
    const preview = view.get('invite-preview').text()
    expect(preview).toContain('Al Noor Shop')
    expect(preview).toContain('Sara Nabil invited you to join as Member.')
    for (const link of ['invite-sign-in', 'invite-register']) {
      const url = new URL(view.get(link).attributes('href') ?? '', 'http://x')
      expect(url.searchParams.get('redirect')).toBe('/en/invites/tok-1')
      expect(url.searchParams.get('email')).toBe('abdo@example.com')
    }
  })

  it('is accepted, and the workspace opens', async () => {
    const api = new FakeApi()
    api.workspaces = [data.personal]
    api.on('POST', '/invites/*/accept', () => {
      api.workspaces = [data.personal, joined]
      return ok({ data: joined })
    })
    const view = await open('/en/invites/tok-1', api)
    await view.get('invite-accept').trigger('click')
    await arrives(view, '/en/app')
    await settle()
    expect(view.get('current-workspace').text()).toBe('Al Noor Shop')
  })

  it('explains an unconfirmed email and sends the link again', async () => {
    const api = new FakeApi({ ...data.user, email_verified: false }).on('POST', '/invites/*/accept', fail(403, 'email_not_verified'))
    const view = await open('/en/invites/tok-1', api)
    await view.get('invite-accept').trigger('click')
    await settle()
    expect(view.get('invite-not-verified').text()).toContain('abdo@example.com')
    await view.get('resend-verification').trigger('click')
    await settle()
    expect(api.calls('POST', '/auth/email/resend')).toHaveLength(1)
  })

  it('explains another address and signs out to change the account', async () => {
    const api = new FakeApi({ ...data.user, email: 'other@example.com' }).on('POST', '/invites/*/accept', fail(403, 'invite_email_mismatch')).on('POST', '/auth/logout', noContent())
    const view = await open('/en/invites/tok-1', api)
    await view.get('invite-accept').trigger('click')
    await settle()
    const text = view.get('invite-mismatch').text()
    expect(text).toContain('abdo@example.com')
    expect(text).toContain('other@example.com')
    await view.get('invite-other-account').trigger('click')
    await settle()
    expect(hardNavigate).toHaveBeenCalledWith('/en/auth/sign-in?redirect=/en/invites/tok-1&email=abdo@example.com')
  })

  it('says when the link does not work any more', async () => {
    const view = await open('/en/invites/old', new FakeApi().on('GET', '/invites/*', fail(404, 'not_found')))
    expect(view.find('invite-gone').exists()).toBe(true)

    const late = await open('/en/invites/tok-1', new FakeApi().on('POST', '/invites/*/accept', fail(422, 'invite_invalid')))
    await late.get('invite-accept').trigger('click')
    await settle()
    expect(late.find('invite-gone').exists()).toBe(true)
  })
})
