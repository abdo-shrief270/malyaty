import { describe, expect, it } from 'vitest'
import { useRouter } from '#imports'
import { FakeApi, fail } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import { withClaude } from './support/claude-api'

isolateTests()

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
    expect(api.calls('PUT', '/me/ai/consent')[0]!.body).toEqual({ version: 1 })
    expect(view.find('claude-agreed').exists()).toBe(true)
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
