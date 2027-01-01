import { mockNuxtImport } from '@nuxt/test-utils/runtime'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { resolveIcon, useCapabilities, useClaude, useRouter } from '#imports'
import { ids as workspaces, impersonation } from '../../../tests/fixtures/data'
import { type FakeApi, fail, noContent } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import { withClaude } from '../../ai/tests/support/claude-api'
import * as data from './fixtures/assistant'
import { AssistantApi } from './support/assistant-api'

isolateTests()

// There is no canvas here: what a photo is made into is for the browser test.
const { shrink } = vi.hoisted(() => ({ shrink: vi.fn() }))
mockNuxtImport('shrinkPhoto', () => shrink)
let urls = 0
beforeEach(() => {
  shrink.mockReset().mockImplementation(async () => new File(['small'], 'photo.jpg', { type: 'image/jpeg' }))
  vi.spyOn(URL, 'createObjectURL').mockImplementation(() => `blob:test/${++urls}`)
  vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => undefined)
})
afterEach(() => vi.restoreAllMocks())

const path = '/en/app/assistant'
type View = Awaited<ReturnType<typeof open>>
async function say(view: View, text: string): Promise<void> {
  await view.get('claude-text').setValue(text)
  await view.get('claude-box').trigger('submit')
  await settle()
}
const appears = (view: View, testId: string) => vi.waitFor(() => expect(view.find(testId).exists()).toBe(true), 4000)
async function choose(view: View): Promise<void> {
  const input = view.get('claude-photo-input')
  Object.defineProperty(input.element, 'files', { value: [new File(['large'], 'IMG_1.jpg', { type: 'image/jpeg' })], configurable: true })
  await input.trigger('change')
  await settle()
}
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
    expect(view.get('claude-consent').text()).toContain('budgets, goals, what is owed and what repeats, loans between people and shared costs, credit cards and instalments, what you own, your car and its costs')
    expect(view.get('claude-consent').text()).toContain('What your zakat comes to goes only when you ask about it.')
    expect(view.find('consent-again').exists()).toBe(false)
    expect(writes(api)).toEqual([])

    await view.get('agree').trigger('click')
    await settle()
    expect(writes(api)).toEqual(['PUT /me/ai/consent', 'POST /assistant/conversations'])
    await appears(view, 'card')
  })

  it('is asked for again when its words are new, and the chat is there afterwards', async () => {
    const api = new AssistantApi({ agreed_before: true })
    const view = await open(`${path}?chat=${data.ids.older}`, api)
    expect(view.get('consent-again').text()).toContain('Your chats are still here')
    expect(view.find('answer').exists()).toBe(false)
    await view.get('agree').trigger('click')
    await settle()
    expect(view.get('answer').text()).toBe('Delta owes you 9,000.')
    expect(writes(api)).toEqual(['PUT /me/ai/consent'])
  })

  it('leads home whoever does not agree', async () => {
    const view = await open(path, new AssistantApi({}))
    await view.get('refuse').trigger('click')
    await vi.waitFor(() => expect(view.path()).toBe('/en/app'))
  })
})

describe('while an admin acts as the user', () => {
  const acting = (agreed: boolean) => {
    const api = new AssistantApi(agreed ? undefined : {})
    api.headers = { 'X-Impersonation': 'active', 'X-Impersonation-Expires-At': impersonation.expires_at }
    return api
  }

  it.each([['did not agree', false], ['agreed', true]])('says why nothing can be written for somebody who %s', async (_who, agreed) => {
    const api = acting(agreed)
    const view = await open(path, api)
    expect(view.get('claude-support').text()).toContain('in this person’s name')
    for (const none of ['claude-consent', 'agree', 'claude-box', 'earlier-chats', 'new-chat', 'assistant-empty']) expect(view.find(none).exists()).toBe(false)
    expect(api.requests.map((request) => request.path).filter((name) => name.startsWith('/assistant'))).toEqual([])
  })

  it('offers no box at home', async () => {
    const view = await open('/en/app', acting(true))
    expect(view.find('claude-support').exists()).toBe(true)
    expect(view.find('claude-box').exists()).toBe(false)
  })

  it.each([['did not agree', false], ['agreed', true]])('neither agrees in the settings nor takes it back for somebody who %s', async (_who, agreed) => {
    const view = await open('/en/app/settings/claude', acting(agreed))
    expect(view.find(agreed ? 'claude-agreed' : 'claude-support').exists()).toBe(true)
    for (const none of ['agree', 'claude-stop']) expect(view.find(none).exists()).toBe(false)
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
    expect(api.requests.findLast((request) => request.method === 'POST')).toMatchObject({ path: `/assistant/actions/${data.ids.expense}/confirm`, body: { revision: 1 } })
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

  it('tells us about a bad answer, and says first what goes along', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    await say(view, 'How much for food?')
    await appears(view, 'report')
    expect(view.find('report-form').exists()).toBe(false)
    await view.get('report').trigger('click')
    await settle()
    expect(view.get('report-form').text()).toContain('We get what Claude wrote here')
    await view.get('report-form').get('[data-choice="wrong"]').trigger('click')
    await view.get('report-form').get('textarea').setValue(' It was 900. ')
    api.on('POST', '/assistant/reports', () => fail(429, 'rate_limited'))
    await view.get('report-form').trigger('submit')
    await settle()
    expect(view.get('report-form').text()).toContain('as many messages as one day allows')
    api.on('POST', '/assistant/reports', () => noContent())
    await view.get('report-form').trigger('submit')
    await settle()
    const answer = api.chats[0]!.messages.at(-1)!
    expect(api.requests.at(-1)).toMatchObject({ path: expect.stringMatching(/\/assistant\/reports$/), body: { message_id: answer.id, reason: 'wrong', note: 'It was 900.' } })
    expect(view.get('reported').text()).toBe('Reported. Thank you.')
    expect(view.find('report').exists()).toBe(false)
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

    // Approved is the card that is seen now.
    const [first, second] = [1, 2].map((revision) => ({ revision }))
    api.on('POST', '/assistant/actions/*/confirm', () => {
      api.decide(data.ids.expense, 'failed', {}, 'The account is closed.')
      return fail(409, 'assistant_action_failed', {}, 'The account is closed.')
    })
    await view.get('card-confirm').trigger('click')
    await settle()
    expect(view.get('card-failed').text()).toContain('The account is closed.')
    expect(api.requests.filter((request) => request.path.endsWith('/confirm')).map((request) => request.body)).toEqual([first, second])
  })

  it('does not let anybody approve a card that changed and could not be loaded', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    await say(view, 'I paid 500')
    await appears(view, 'card')
    api.decide(data.ids.expense, 'proposed', { amount: data.egp(70_000) })
    const works = api.handle.bind(api)
    api.handle = (method, ...rest) => (method === 'GET' ? { status: 503, body: { error: { code: 'service_unavailable', message: 'Not now.', details: {} } }, headers: {} } : works(method, ...rest))
    await view.get('card-confirm').trigger('click')
    await settle()
    expect(flat(view.get('card-amount').text())).toBe('EGP500')
    expect(view.get('card-confirm').attributes('disabled')).toBeDefined()

    api.handle = works
    await view.get('answer-lost').get('button').trigger('click')
    await settle()
    expect(flat(view.get('card-amount').text())).toBe('EGP700')
    await view.get('card-confirm').trigger('click')
    await settle()
    expect(view.find('card-done').exists()).toBe(true)
  })

  it('says on the button and afterwards what the card does', async () => {
    const view = await open(path, new AssistantApi())
    await say(view, 'email it')
    await appears(view, 'card')
    expect(view.get('card-confirm').text()).toBe('Send')
    await view.get('card-confirm').trigger('click')
    await settle()
    expect(flat(view.get('card-done').text())).toMatch(/^Sent · INV-7/)
  })

  it('names the features a card switched on', async () => {
    const api = new AssistantApi()
    const rows = [{ label: 'Feature', type: 'feature' as const, value: 'multi_currency', was: null }]
    const on = { ...data.action(data.id(71), { title: 'Switch on', done: 'Switched on', rows }, 'done') }
    api.chats = [{ ...data.older, messages: [data.message({ content: 'Done.', actions: [on] })] }]
    const view = await open(`${path}?chat=${data.ids.older}`, api)
    expect(flat(view.get('card-done').text())).toBe('Switched on · More than one currency')
  })

  it('keeps what is in the box when a suggestion is tapped', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    await say(view, 'How much for food?')
    await appears(view, 'suggestions')
    await view.get('claude-text').setValue('and I also paid')
    await choose(view)
    await view.get('suggestions').get('button').trigger('click')
    await settle()
    expect(api.requests.findLast((request) => request.method === 'POST')!.body).toEqual({ text: 'Show the restaurants' })
    expect((view.get('claude-text').element as HTMLTextAreaElement).value).toBe('and I also paid')
    expect(view.find('claude-photo-preview').exists()).toBe(true)
  })

  it('has the accounts asked for again after a card, also when the member went on to another page before it was saved', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    // The list is there from another page.
    await useRouter().push('/en/app/transactions/new')
    await settle()
    await useRouter().push(path)
    await settle()
    await say(view, 'I paid 500')
    await appears(view, 'card')
    // The answer to the tap is on its way for a while.
    const answers = globalThis.fetch
    let arrive = (): void => undefined
    const travels = new Promise<void>((resolve) => (arrive = resolve))
    vi.stubGlobal('fetch', async (input: string, init?: RequestInit) => {
      const answer = await answers(input, init)
      if (String(input).endsWith('/confirm')) await travels
      return answer
    })
    await view.get('card-confirm').trigger('click')
    await useRouter().push('/en/app/transactions/new')
    await settle()
    const asked = () => ['/accounts', '/categories', '/me/capabilities'].map((of) => api.calls('GET', of).length)
    const before = asked()
    arrive()
    await settle()
    for (const [index, count] of asked().entries()) expect(count).toBeGreaterThan(before[index]!)
    // Behind what is on the page, which does not go away.
    expect(view.path()).toBe('/en/app/transactions/new')
    expect(view.wrapper.find('form').exists()).toBe(true)
  })

  it.each([
    ['/en/app/budgets', '/budgets/status'],
    [`/en/app/goals/${data.id(80)}`, `/goals/${data.id(80)}`],
    [`/en/app/people/loans/${data.id(80)}`, `/loans/${data.id(80)}`],
    [`/en/app/shared-expenses/${data.id(80)}`, `/shared-expenses/${data.id(80)}`],
  ])('has %s ask the API again when a member comes back to it from a card', async (page, route) => {
    const api = new AssistantApi()
    for (const capabilities of Object.values(api.capabilities)) capabilities.permissions = [...capabilities.permissions, 'budgets.view', 'goals.view', 'dues.view', 'people_ledger.view', 'shared_expenses.view']
    const view = await open(page, api)
    expect(api.calls('GET', route)).toHaveLength(1)
    await useRouter().push(path)
    await settle()
    await say(view, 'I paid 500')
    await appears(view, 'card')
    await view.get('card-confirm').trigger('click')
    await settle()
    await useRouter().push(page)
    await settle()
    expect(api.calls('GET', route)).toHaveLength(2)
  })

  it('asks about the budget where there is one', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    const starters = () => view.get('assistant-empty').findAll('button').map((button) => button.text())
    const food = 'How much did I spend on food this month?'
    const budget = 'How is my budget going this month?'
    expect(starters()).toHaveLength(4)
    expect(starters()).toContain(food)

    const change = async (mode: 'none' | 'envelope', state: 'enabled' | 'available') => {
      for (const [id, before] of Object.entries(api.capabilities)) {
        api.capabilities[id] = { ...before, permissions: [...before.permissions, 'budgets.view'], modules: { ...before.modules, budgets: { state } }, workspace: { ...before.workspace, budget_mode: mode } }
      }
      await useCapabilities().refresh({ fresh: true })
      await settle()
    }
    // On, and nothing planned yet; then planned; then switched off.
    await change('none', 'enabled')
    expect(starters()).toContain(food)
    await change('envelope', 'enabled')
    expect(starters()).toHaveLength(4)
    expect(starters()).toContain(budget)
    expect(starters()).not.toContain(food)
    await change('envelope', 'available')
    expect(starters()).toContain(food)
  })

  it('asks what can be spent where the app looks ahead', async () => {
    const api = new AssistantApi()
    for (const [id, before] of Object.entries(api.capabilities)) api.capabilities[id] = { ...before, permissions: [...before.permissions, 'forecast.view'], modules: { ...before.modules, forecast: { state: 'enabled' } } }
    const view = await open(path, api)
    expect(view.get('assistant-empty').findAll('button')).toHaveLength(4)
    await view.get('starter-left').trigger('click')
    await settle()
    expect(api.calls('POST', '/assistant/conversations')[0]!.body).toEqual({ text: 'How much can I spend until my next income?' })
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

  it('keeps the photo of such a question as well, with its words', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    await choose(view)
    api.on('POST', '/assistant/conversations', fail(503, 'ai_paused'))
    await say(view, 'photo of the shop')
    const bubble = view.get('claude-paused').get('[data-testid="claude-bubble"]')
    expect(bubble.text()).toContain('photo of the shop')
    expect(bubble.find('img').exists()).toBe(true)
    expect(view.get('claude-paused').text()).toContain('This was not sent.')
    await leave()
    expect(isAsked(view)).toBe(true)
  })

  it('keeps a photo without a word, at home and in the chat', async () => {
    const api = new AssistantApi()
    let view = await open('/en/app', api)
    await choose(view)
    useClaude().pause()
    await settle()
    expect(view.get('claude-paused').find('img').exists()).toBe(true)
    expect(view.get('claude-paused').text()).toContain('This was not sent.')
    view.wrapper.unmount()
    view = await open(path, new AssistantApi().on('POST', '/assistant/conversations', fail(503, 'ai_paused')) as AssistantApi)
    await choose(view)
    await view.get('claude-box').trigger('submit')
    await settle()
    expect(view.get('claude-paused').find('img').exists()).toBe(true)
    expect(view.get('claude-paused').text()).toContain('This was not sent.')
  })

  it('offers no look at the month, and still shows the one that is there', async () => {
    const api = new AssistantApi({ ...agreed, is_paused: true })
    let view = await open('/en/app', api)
    expect(view.get('insight').text()).toContain('Claude is resting for now')
    expect(view.find('insight-ask').exists()).toBe(false)
    view.wrapper.unmount()
    api.insight = data.insight
    view = await open('/en/app', api)
    expect(view.find('insight-headline').exists()).toBe(true)
    expect(view.get('insight').text()).toContain('Claude is resting for now')
    expect(view.find('insight-ask').exists()).toBe(false)
  })

  it('says so when it stopped after the page came', async () => {
    const view = await open('/en/app', new AssistantApi().on('POST', '/assistant/insights', fail(503, 'ai_paused')))
    await view.get('insight-ask').trigger('click')
    await settle()
    expect(view.get('insight').text()).toContain('Claude is resting for now')
    expect(view.find('insight-error').exists()).toBe(false)
    expect(view.find('insight-ask').exists()).toBe(false)
    // The box of the same page knows it too.
    expect(view.find('claude-box').exists()).toBe(false)
  })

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

describe('a photo', () => {
  it('goes along with the words, and is shown without loading it again', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    await choose(view)
    expect(view.find('claude-photo-preview').exists()).toBe(true)
    await say(view, 'photo of the shop')
    expect(view.find('claude-photo-preview').exists()).toBe(false)
    const [sent] = api.calls('POST', '/assistant/conversations')
    expect(sent!.body).toEqual({ text: 'photo of the shop', photo: { type: 'image/jpeg', size: 5 } })
    expect(sent!.headers['idempotency-key']).toBeTruthy()
    expect(sent!.headers).not.toHaveProperty('content-type')
    await appears(view, 'card')
    expect(view.get('claude-bubble').find('img').exists()).toBe(true)
    expect(api.requests.some((request) => request.path.endsWith('/photo'))).toBe(false)
  })

  it('stays on the page when a card is saved, like the one chosen for the next message', async () => {
    const view = await open(path, new AssistantApi())
    await choose(view)
    await say(view, 'photo of the shop')
    await appears(view, 'card')
    await choose(view)
    await view.get('card-confirm').trigger('click')
    await settle()
    expect(view.find('card-done').exists()).toBe(true)
    expect(view.get('claude-bubble').find('img').exists()).toBe(true)
    expect(view.find('claude-photo-preview').exists()).toBe(true)
    expect(view.find('claude-photo-remove').exists()).toBe(true)
  })

  it('needs no words, and can be taken out again', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    await choose(view)
    await view.get('claude-photo-remove').trigger('click')
    expect(view.find('claude-photo-preview').exists()).toBe(false)
    await view.get('claude-box').trigger('submit')
    expect(writes(api)).toEqual([])
    await choose(view)
    await view.get('claude-box').trigger('submit')
    await settle()
    expect(api.calls('POST', '/assistant/conversations')[0]!.body).toEqual({ photo: { type: 'image/jpeg', size: 5 } })
  })

  it('says so when the browser cannot read it, and why the API refused it', async () => {
    const api = new AssistantApi()
    const view = await open(path, api)
    shrink.mockRejectedValueOnce(new Error('HEIC'))
    await choose(view)
    expect(view.get('claude-photo-error').text()).toContain('HEIC')
    expect(view.find('claude-photo-preview').exists()).toBe(false)

    const keys = () => api.calls('POST', '/assistant/conversations').map((request) => request.headers['idempotency-key'])
    api.on('POST', '/assistant/conversations', fail(422, 'validation_failed', { fields: { photo: ['This photo cannot be read.'] } }))
    await choose(view)
    expect(view.find('claude-photo-error').exists()).toBe(false)
    for (let i = 0; i < 2; i++) {
      await view.get('claude-box').trigger('submit')
      await settle()
      expect(view.get('send-error').text()).toBe('This photo cannot be read.')
      expect(view.find('claude-photo-preview').exists()).toBe(true)
    }
    // Another photo is another message, the same one is not.
    await choose(view)
    await new Promise((resolve) => setTimeout(resolve, 2))
    shrink.mockImplementationOnce(async () => new File(['another'], 'photo.jpg'))
    await choose(view)
    await view.get('claude-box').trigger('submit')
    await settle()
    expect(keys()[1]).toBe(keys()[0])
    expect(keys()[2]).not.toBe(keys()[0])
  })

  it('waits for the agreement with its words', async () => {
    const api = new AssistantApi({})
    const view = await open('/en/app', api)
    await choose(view)
    await view.get('claude-box').trigger('submit')
    await vi.waitFor(() => expect(view.path()).toBe(path))
    await appears(view, 'claude-consent')
    expect(view.get('claude-bubble').find('img').exists()).toBe(true)
    expect(writes(api)).toEqual([])
    await view.get('agree').trigger('click')
    await settle()
    expect(api.calls('POST', '/assistant/conversations')[0]!.body).toHaveProperty('photo')
  })

  it('is loaded in an earlier chat, where it may be gone, and is sent again after an answer that failed', async () => {
    const api = new AssistantApi()
    const photo = data.said('', true)
    api.chats = [{ ...data.older, messages: [photo, data.message({ status: 'failed', error: 'unavailable' })] }]
    const view = await open(`${path}?chat=${data.ids.older}`, api)
    expect(view.find('photo').exists()).toBe(true)
    await view.get('answer-failed').get('button').trigger('click')
    await settle()
    expect(api.calls('POST', `/assistant/conversations/${data.ids.older}/messages`)[0]!.body).toHaveProperty('photo')
    expect(api.calls('GET', `/assistant/messages/${photo.id}/photo`)).toHaveLength(1)
    view.wrapper.unmount()
    expect(URL.revokeObjectURL).toHaveBeenCalledTimes(vi.mocked(URL.createObjectURL).mock.calls.length)

    api.on('GET', '/assistant/messages/*/photo', fail(404, 'not_found'))
    const later = await open(`${path}?chat=${data.ids.older}`, api)
    expect(later.get('photo-missing').text()).toBe('This photo is not kept any more.')
  })
})

describe('the month', () => {
  const answered = async (view: View) => appears(view, 'insight-headline')

  it('is written about for a tap, and again', async () => {
    const api = new AssistantApi()
    const view = await open('/en/app', api)
    expect(view.get('insight').text()).toContain('December, seen by Claude')
    expect(view.get('insight-ask').text()).toMatch(/^Ask Claude how December (is going|went)$/)
    expect(writes(api)).toEqual([])

    await view.get('insight-ask').trigger('click')
    await settle()
    expect(api.calls('POST', '/assistant/insights')[0]!.body).toEqual({ month: '2026-12' })
    expect(view.get('insight').text()).toContain('Claude is looking at December')
    await answered(view)
    expect(view.get('insight-headline').text()).toContain('<b>so far</b>')
    const points = view.get('insight-points').findAll('li').map((item) => flat(item.text()))
    expect(points).toHaveLength(3)
    expect(points[1]).toMatch(/^Keep an eye on: ?Restaurants are up ?EGP ?1,260/)
    await view.get('report').trigger('click')
    await settle()
    await view.get('report-form').trigger('submit')
    await settle()
    expect(api.calls('POST', '/assistant/reports')[0]!.body).toEqual({ month: '2026-12', reason: 'offensive', note: null })
    expect(view.find('reported').exists()).toBe(true)

    await view.get('insight-ask').trigger('click')
    await settle()
    expect(api.calls('POST', '/assistant/insights')).toHaveLength(2)
  })

  it('asks for the agreement first', async () => {
    const api = new AssistantApi({})
    const view = await open('/en/app', api)
    await view.get('insight-ask').trigger('click')
    expect(writes(api)).toEqual([])
    await view.get('agree').trigger('click')
    await settle()
    expect(writes(api)).toEqual(['PUT /me/ai/consent', 'POST /assistant/insights'])
    await answered(view)
  })

  it.each([
    ['nothing was recorded', fail(409, 'insight_no_data', {}, 'Nothing was recorded in December.'), 'insight-error', 'Nothing was recorded in December.'],
    ['the messages are used up', fail(429, 'quota_exceeded', { metric: 'ai_credits', resets_on: '2027-01-01' }), 'insight-limit', '1 Jan 2027'],
    ['the agreement was taken back', fail(403, 'ai_consent_required'), 'claude-consent', 'Claude reads what you send'],
  ])('says so when %s', async (_when, answer, testId, words) => {
    const view = await open('/en/app', new AssistantApi().on('POST', '/assistant/insights', answer))
    await view.get('insight-ask').trigger('click')
    await settle()
    expect(view.get(testId).text()).toContain(words)
  })

  it('can fail, and be asked for again', async () => {
    const api = new AssistantApi()
    api.insight = { ...data.noInsight, status: 'failed', error: 'unavailable' }
    const view = await open('/en/app', api)
    expect(view.get('insight-failed').text()).toContain('did not count')
    await view.get('insight-ask').trigger('click')
    await answered(view)
  })

  it('says so when Claude stopped before it was written', async () => {
    const api = new AssistantApi()
    const view = await open('/en/app', api)
    await view.get('insight-ask').trigger('click')
    await settle()
    api.insight = { ...data.noInsight, status: 'failed', error: 'paused' }
    withClaude(api, { has_agreed: true, agreed_at: '2026-12-31T12:00:00Z', is_paused: true })
    await appears(view, 'insight-failed')
    await settle()
    expect(view.get('insight-failed').text()).toBe('No answer: Claude was resting. It did not count as a message.')
    expect(view.find('insight-paused').exists()).toBe(true)
    expect(view.find('insight-ask').exists()).toBe(false)
  })
})

describe('a card of a newer API', () => {
  it('has an icon for every one the cards of today name', () => {
    const names = 'arrow-down-left arrow-left-right arrow-up-right briefcase calendar-clock clock file-text flag hand-coins layout-grid mail pencil plus scale send settings skip-forward trash-2 user-plus wallet x chart-pie mail-open target handshake split archive piggy-bank credit-card landmark users-round trending-up flask-conical gem coins house car fuel wrench bell heart-handshake package droplet id-card receipt calendar-days percent gift'
    expect(names.split(' ').filter((name) => !resolveIcon(name))).toEqual([])
    // Also when this is the only layer: those of the others may be gone.
    const own = ['../app/plugins/assistant.ts', '../../ai/app/plugins/ai.ts', '../../../app/plugins/shell.ts'].map((file) => readFileSync(join(import.meta.dirname, file), 'utf8')).join('\n')
    expect(names.split(' ').filter((name) => !new RegExp(`(?<![\\w-])'?${name}'?: [A-Z]`).test(own))).toEqual([])
  })

  it('links to what this app has a page for, and never breaks the chat', async () => {
    const day = { label: 'Date', type: 'date' as const, value: '2026-12-02', was: null }
    const strange = { label: 'Mood', type: 'mood', value: 7, was: { happy: true } } as unknown as typeof day
    const links = {
      project: '/en/app/projects/ID', invoice: '/en/app/invoices/ID', time_entry: '/en/app/time?week=2026-12-02',
      budget: '/en/app/budgets', goal: '/en/app/goals/ID', loan: '/en/app/people/loans/ID', shared_expense: '/en/app/shared-expenses/ID',
      card: '/en/app/cards/ID', scenario: '/en/app/ahead', holding: '/en/app/worth/ID', zakat: '/en/app/zakat', cost_center: '/en/app/assets/ID', spaceship: null,
    }
    const cards = Object.keys(links).map((type, n) => ({ ...data.action(data.id(60 + n), { rows: [day], link: { type: type as 'project', id: 'ID' } }, 'done') }))
    const api = new AssistantApi()
    api.chats = [{ ...data.older, messages: [data.message({ content: 'Done.', actions: [...cards, data.action(data.id(80), { icon: 'rocket', rows: [strange] })] })] }]
    const view = await open(`${path}?chat=${data.ids.older}`, api)
    const found = view.wrapper.findAll('[data-testid="card-done"]').map((item) => item.find('a').exists() ? item.get('a').attributes('href') : null)
    expect(found).toEqual(Object.values(links))
    // Each is the address of a page, and not only of the one that holds them all.
    for (const link of Object.values(links)) if (link) expect(useRouter().resolve(link).matched.at(-1)?.components?.default, link).toBeTruthy()
    expect(view.get('card').text()).toContain('7')
    expect(view.get('card').find('svg').exists()).toBe(true)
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
