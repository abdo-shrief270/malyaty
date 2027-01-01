import { describe, expect, it, vi } from 'vitest'
import { useClaude, useRouter } from '#imports'
import { ids as workspaces } from '../../../tests/fixtures/data'
import { type FakeApi, fail } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as data from './fixtures/assistant'
import { AssistantApi } from './support/assistant-api'

isolateTests()

const path = '/en/app/assistant'
type View = Awaited<ReturnType<typeof open>>
async function say(view: View, text: string): Promise<void> {
  await view.get('claude-text').setValue(text)
  await view.get('claude-box').trigger('submit')
  await settle()
}
const appears = (view: View, testId: string) => vi.waitFor(() => expect(view.find(testId).exists()).toBe(true), 4000)
const flat = (text: string) => text.replace(/\s+/g, ' ').trim()
const writes = (api: FakeApi) => api.requests.filter((request) => request.method !== 'GET').map((request) => `${request.method} ${request.path}`)

describe('the agreement', () => {
  it('comes before anything is sent, and sends what was written after it', async () => {
    const api = new AssistantApi({})
    const view = await open('/en/app', api)
    // The box on the home page opens the chat with its words.
    await view.get('claude-text').setValue('I paid 500 for internet')
    await view.get('claude-box').trigger('submit')
    await vi.waitFor(() => expect(view.path()).toBe(path))
    await appears(view, 'claude-consent')
    expect(view.get('claude-bubble').text()).toBe('I paid 500 for internet')
    expect(writes(api)).toEqual([])

    await view.get('agree').trigger('click')
    await settle()
    expect(writes(api)).toEqual(['PUT /me/ai/consent', 'POST /assistant/conversations'])
    await appears(view, 'card')
  })

  it('leads home whoever does not agree', async () => {
    const view = await open(path, new AssistantApi({}))
    await view.get('refuse').trigger('click')
    await vi.waitFor(() => expect(view.path()).toBe('/en/app'))
  })
})

describe('the chat', () => {
  it('shows what would be saved, saves it on the tap, and folds the card', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    expect(view.wrapper.get('[data-nav-key="assistant"]').text()).toBe('Claude')
    await view.get('starter-spent').trigger('click')
    await settle()
    expect(api.calls('POST', '/assistant/conversations')[0]!.body).toEqual({ text: 'I paid 500 for internet' })
    expect(view.find('claude-thinking').exists()).toBe(true)
    await appears(view, 'card')
    expect(flat(view.get('card').text())).toContain('ExpenseEGP500')
    expect(flat(view.get('card').text())).toContain('31 Dec 2026')
    expect(view.path()).toContain('?chat=')
    expect(view.get('claude-text').attributes('placeholder')).toBe('Or say what to change')
    expect(writes(api)).toHaveLength(1)

    await view.get('card-confirm').trigger('click')
    await settle()
    expect(writes(api).at(-1)).toBe(`POST /assistant/actions/${data.ids.expense}/confirm`)
    expect(view.find('card').exists()).toBe(false)
    expect(flat(view.get('card-done').text())).toMatch(/^Saved · Internet/)
    expect(view.get('card-open').attributes('href')).toBe(`/en/app/transactions/${data.ids.transaction}`)
  })

  it('shows what a change replaces', async () => {
    const view = await open(path, new AssistantApi())
    await say(view, 'make it 600')
    await appears(view, 'card')
    const text = flat(view.get('card').text())
    expect(text).toContain('Before:')
    expect(view.get('card').findAll('s').map((item) => flat(item.text()))).toEqual(['EGP500', 'Home'])
    expect(text).toContain('Nothing')
    expect(text).toContain('More than one currency')
  })

  it('keeps what somebody decides to keep', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    await say(view, 'Remove the taxi')
    await appears(view, 'card')
    expect(view.get('card').text()).toContain('marked as cancelled')
    expect(view.get('card-confirm').text()).toBe('Remove')
    await view.get('card-dismiss').trigger('click')
    await settle()
    expect(writes(api).at(-1)).toBe(`POST /assistant/actions/${data.ids.removal}/dismiss`)
    expect(flat(view.get('card-dismissed').text())).toMatch(/^Kept · Taxi/)
  })

  it('answers with a figure and what to ask next, and shows markup as text', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    await say(view, 'How much for food?')
    await appears(view, 'figure')
    expect(view.get('answer').text()).toContain('<b>restaurants</b>')
    expect(view.get('answer').find('b').exists()).toBe(false)
    expect(flat(view.get('figure').text())).toContain('Groceries11 purchases')
    await view.get('suggestions').get('button').trigger('click')
    await settle()
    expect(api.requests.findLast((request) => request.method === 'POST')).toMatchObject({ path: expect.stringMatching(/\/messages$/), body: { text: 'Show the restaurants' } })
  })

  it('shows a card that changed meanwhile again, and why one was refused', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    await say(view, 'I paid 500')
    await appears(view, 'card')
    api.on('POST', '/assistant/actions/*/confirm', () => {
      api.decide(data.ids.expense, 'proposed', { amount: data.egp(70_000) })
      return fail(409, 'assistant_action_changed', {}, 'This changed. Look at it again.')
    })
    await view.get('card-confirm').trigger('click')
    await settle()
    expect(view.get('card-note').text()).toBe('This changed. Look at it again.')
    expect(flat(view.get('card-amount').text())).toBe('EGP700')

    api.on('POST', '/assistant/actions/*/confirm', () => {
      api.decide(data.ids.expense, 'failed', {}, 'The account is closed.')
      return fail(409, 'assistant_action_failed', {}, 'The account is closed.')
    })
    await view.get('card-confirm').trigger('click')
    await settle()
    expect(view.get('card-failed').text()).toContain('The account is closed.')
  })

  it('says so when the month is used up, and leads to the form', async () => {
    const api = new AssistantApi()
    api.on('POST', '/assistant/conversations', fail(429, 'quota_exceeded', { metric: 'ai_credits', resets_on: '2027-01-01' }))
    const view = await open(path, api)
    await say(view, 'Add 200 for groceries')
    expect(view.get('limit').text()).toContain('1 Jan 2027')
    expect(view.get('limit').get('a').attributes('href')).toBe('/en/app/transactions/new')
    expect(view.find('claude-box').exists()).toBe(false)
  })

  it('gives the words back when they were not sent, and asks again after an answer that failed', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    const works = api.handle.bind(api)
    api.handle = (method, ...rest) => (method === 'POST' ? { status: 503, body: { error: { code: 'ai_unavailable', message: 'Not now.', details: {} } }, headers: {} } : works(method, ...rest))
    await say(view, 'please fail')
    expect(view.get('send-error').text()).toBe('Not now.')
    expect((view.get('claude-text').element as HTMLTextAreaElement).value).toBe('please fail')

    api.handle = works
    await say(view, 'please fail')
    await appears(view, 'answer-failed')
    await view.get('answer-failed').get('button').trigger('click')
    await settle()
    expect(view.wrapper.findAll('[data-testid="claude-bubble"]')).toHaveLength(2)
  })
})

describe('while Claude is stopped for everybody', () => {
  const agreed = { has_agreed: true, agreed_at: '2026-12-31T12:00:00Z' }

  it('says so in place of the box at home', async () => {
    const view = await open('/en/app', new AssistantApi({ is_paused: true }))
    expect(view.find('claude-paused').exists()).toBe(true)
    expect(view.find('claude-box').exists()).toBe(false)
  })

  it('says so in place of the box in the chat, and what was said can be read', async () => {
    const view = await open(`${path}?chat=${data.ids.older}`, new AssistantApi({ ...agreed, is_paused: true }))
    expect(view.get('answer').text()).toBe('Delta owes you 9,000.')
    expect(view.get('claude-paused').get('a').attributes('href')).toBe('/en/app/transactions/new')
    for (const none of ['claude-box', 'new-chat', 'claude-consent']) expect(view.find(none).exists()).toBe(false)
    expect(view.get('claude-paused').findAll('button')).toHaveLength(0)
  })

  it('keeps the words of a question that was not sent any more', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    api.on('POST', '/assistant/conversations', fail(503, 'ai_paused'))
    await say(view, 'I paid 500 for internet')
    expect(view.get('claude-paused').get('[data-testid="claude-bubble"]').text()).toBe('I paid 500 for internet')
    expect(view.get('claude-paused').text()).toContain('This was not sent.')
    expect(view.find('send-error').exists()).toBe(false)
    expect(view.find('assistant-empty').exists()).toBe(false)
  })

  /** Somebody goes to another page. */
  const leave = async () => {
    void useRouter().push('/en/app/settings/profile')
    await settle()
  }
  const isAsked = (view: View) => view.wrapper.findAll('dialog[open]').some((dialog) => dialog.text().includes('Leave without saving?'))

  it('asks before the words of such a question go away', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    api.on('POST', '/assistant/conversations', fail(503, 'ai_paused'))
    await say(view, 'I paid 500 for internet')
    await leave()
    expect(isAsked(view)).toBe(true)
    expect(view.path()).toBe(path)
    await view.wrapper.get('dialog[open] [data-testid="confirm"]').trigger('click')
    await vi.waitFor(() => expect(view.path()).toBe('/en/app/settings/profile'))
  })

  it('keeps what was written before the agreement as well', async () => {
    const view = await open(path, new AssistantApi({}))
    await useRouter().push('/en/app')
    await settle()
    await view.get('claude-text').setValue('I paid 500 for internet')
    await view.get('claude-box').trigger('submit')
    await appears(view, 'claude-consent')
    useClaude().pause()
    await settle()
    expect(view.get('claude-paused').get('[data-testid="claude-bubble"]').text()).toBe('I paid 500 for internet')
    await leave()
    expect(isAsked(view)).toBe(true)
  })

  it('keeps the words typed at home when it stops, and asks before they go away', async () => {
    const view = await open('/en/app', new AssistantApi())
    await view.get('claude-text').setValue('I paid 500')
    useClaude().pause()
    await settle()
    expect(view.get('claude-paused').text()).toContain('I paid 500')
    expect(view.get('claude-paused').text()).toContain('This was not sent.')
    await leave()
    expect(isAsked(view)).toBe(true)
  })

  it('stays with its words when the whole chat is paused as a feature', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    const before = api.capabilities[workspaces.personal]!
    api.capabilities[workspaces.personal] = { ...before, modules: { ...before.modules, assistant: { state: 'unavailable', reason: 'paused', message: 'We are fixing the chat.' } }, permissions: before.permissions.filter((key) => key !== 'assistant.view') }
    api.on('POST', '/assistant/conversations', fail(503, 'module_paused', { module: 'assistant' }))
    await say(view, 'I paid 500 for internet')
    expect(view.get('paused-notice').text()).toContain('What you typed is still here')
    expect((view.get('claude-text').element as HTMLTextAreaElement).value).toBe('I paid 500 for internet')
    await leave()
    expect(isAsked(view)).toBe(true)
  })

  it('offers no other try after an answer that it stopped', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    api.on('GET', '/me/ai', () => ({ status: 200, body: { data: { is_available: true, is_paused: true, ...agreed, version: 1 } } }))
    await say(view, 'please pause')
    await appears(view, 'answer-failed')
    await settle()
    expect(view.get('answer-failed').text()).toContain('Claude was resting')
    expect(view.get('answer-failed').find('button').exists()).toBe(false)
    expect(view.find('claude-paused').exists()).toBe(true)
  })
})

describe('earlier chats', () => {
  it('opens one, and deletes one after a question', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    await view.get('earlier-chats').trigger('click')
    await settle()
    await view.get('open-chat').trigger('click')
    await settle()
    expect(view.path()).toBe(`${path}?chat=${data.ids.older}`)
    expect(view.get('answer').text()).toBe('Delta owes you 9,000.')

    await view.get('earlier-chats').trigger('click')
    await settle()
    await view.get('delete-chat').trigger('click')
    expect(api.chats).toHaveLength(1)
    await view.get('delete-chat-yes').trigger('click')
    await settle()
    expect(api.chats).toHaveLength(0)
    expect(view.path()).toBe(path)
    expect(view.find('assistant-empty').exists()).toBe(true)
  })

  it('opens the chat of an address, or says that it is not there', async () => {
    const view = await open(`${path}?chat=${data.ids.older}`, new AssistantApi())
    expect(view.get('answer').text()).toBe('Delta owes you 9,000.')
    const other = await open(`${path}?chat=${data.id(99)}`, new AssistantApi())
    expect(other.find('error-state').exists()).toBe(true)
  })
})
