import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { mockNuxtImport } from '@nuxt/test-utils/runtime'
import { describe, expect, it, vi } from 'vitest'
import { FakeApi, fail } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import { withClaude } from './support/claude-api'
import { CLAUDE_TEXT_VERSION, useRouter } from '#imports'

isolateTests()

const { hardReload } = vi.hoisted(() => ({ hardReload: vi.fn() }))
mockNuxtImport('hardReload', () => hardReload)

it('has the words of the version the API asks for', () => {
  const config = readFileSync(join(import.meta.dirname, '../../../../api/app/Modules/Ai/config/ai.php'), 'utf8')
  expect(config).toContain(`'consent_version' => ${CLAUDE_TEXT_VERSION},`)
})

describe('Claude in the settings', () => {
  it('is not there without a key on the server', async () => {
    const api = new FakeApi()
    withClaude(api, { is_available: false })
    const view = await open('/en/app/settings', api)
    expect(view.wrapper.html()).not.toContain('/en/app/settings/claude')
  })

  it('shows what was agreed to, and takes it back after a question', async () => {
    const api = new FakeApi()
    withClaude(api, { has_agreed: true, agreed_at: '2026-12-31T12:00:00Z' })
    const view = await open('/en/app/settings/claude', api)
    expect(view.wrapper.html()).toContain('/en/app/settings/claude')
    expect(view.get('claude-agreed').text()).toContain('31 Dec 2026')

    await view.get('claude-stop').trigger('click')
    expect(api.calls('DELETE', '/me/ai/consent')).toHaveLength(0)
    await view.get('confirm').trigger('click')
    await settle()
    expect(api.calls('DELETE', '/me/ai/consent')).toHaveLength(1)
    expect(view.find('claude-agreed').exists()).toBe(false)

    await view.get('agree').trigger('click')
    await settle()
    expect(api.calls('PUT', '/me/ai/consent')[0]!.body).toEqual({ version: CLAUDE_TEXT_VERSION })
    expect(view.find('claude-agreed').exists()).toBe(true)
  })

  it('asks again who agreed to an older text', async () => {
    const api = new FakeApi()
    withClaude(api, { agreed_before: true })
    const view = await open('/app/settings/claude', api)
    expect(view.get('consent-again').text()).toContain('محادثاتك ما زالت موجودة')
    expect(view.wrapper.text()).not.toContain('لم توافق بعد')
    await view.get('agree').trigger('click')
    await settle()
    expect(view.find('claude-agreed').exists()).toBe(true)
  })

  it('lets who agreed to an older text delete their chats instead', async () => {
    const api = new FakeApi()
    withClaude(api, { agreed_before: true })
    const view = await open('/en/app/settings/claude', api)
    expect(view.get('consent-again').text()).toContain('Your chats are still here')
    await view.get('claude-stop').trigger('click')
    await view.get('confirm').trigger('click')
    await settle()
    expect(api.calls('DELETE', '/me/ai/consent')).toHaveLength(1)
    expect(view.find('consent-again').exists()).toBe(false)
    expect(view.find('claude-stop').exists()).toBe(false)
    expect(view.wrapper.text()).toContain('You have not agreed')
  })

  it('does not let anybody agree to a newer text than the one on the page', async () => {
    const api = new FakeApi()
    const state = withClaude(api)
    const view = await open('/en/app/settings/claude', api)
    // It came while the page was open.
    state.consent.version += 1
    api.on('PUT', '/me/ai/consent', fail(409, 'ai_consent_outdated', { version: state.consent.version }))
    await view.get('agree').trigger('click')
    await settle()
    expect(view.find('agree').exists()).toBe(false)
    expect(view.get('consent-old-page').text()).toContain('newer text')
    await view.get('consent-reload').trigger('click')
    expect(hardReload).toHaveBeenCalledOnce()
  })

  it('says why an agreement was not saved', async () => {
    const api = new FakeApi()
    withClaude(api)
    api.on('PUT', '/me/ai/consent', fail(503, 'ai_unavailable'))
    const view = await open('/ar/app/settings/claude'.replace('/ar', ''), api)
    await view.get('agree').trigger('click')
    await settle()
    expect(view.find('consent-error').exists()).toBe(true)
  })

  it('says that Claude rests, asks again next time, and still takes the agreement back', async () => {
    const api = new FakeApi()
    const state = withClaude(api, { has_agreed: true, agreed_at: '2026-12-31T12:00:00Z', is_paused: true })
    const view = await open('/en/app/settings/claude', api)
    expect(view.get('claude-paused').text()).toContain('Claude is resting for now')
    expect(view.find('claude-stop').exists()).toBe(true)
    state.consent = { ...state.consent, is_paused: false }
    await useRouter().push('/en/app/settings/profile')
    await useRouter().push('/en/app/settings/claude')
    await settle()
    expect(view.find('claude-paused').exists()).toBe(false)
  })
})
