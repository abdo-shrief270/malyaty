import { describe, expect, it, vi } from 'vitest'
import { useRouter } from '#imports'
import { FakeApi, fail } from '../../../tests/support/fake-api'
import { impersonation, user } from '../../../tests/fixtures/data'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import { holdBack } from '../../admin/tests/support/view'
import { appPageName } from '../app/utils/feedback'
import * as data from './fixtures/feedback'
import { withFeedback } from './support/feedback-api'

isolateTests()

const path = '/en/app/settings/feedback'
type View = Awaited<ReturnType<typeof open>>
async function write(view: View, title: string, body = ''): Promise<void> {
  await view.wrapper.get('input[name="title"]').setValue(title)
  await view.wrapper.get('textarea[name="body"]').setValue(body)
  await view.get('feedback-form').trigger('submit')
  await settle()
}
const flat = (text: string) => text.replace(/\s+/g, ' ').trim()
const votes = (view: View) => view.wrapper.findAll('[data-testid="vote"]')

describe('writing to us', () => {
  it('is in the settings menu, and sends what was typed with the page somebody came from, which it shows', async () => {
    const api = withFeedback(new FakeApi())
    const view = await open('/en/app/settings/security', api)
    expect(view.wrapper.get('[data-settings-key="feedback"]').attributes('href')).toBe(path)
    await useRouter().push(path)
    // The page itself is loaded first.
    await vi.waitFor(() => expect(view.find('goes-along').exists()).toBe(true), 4000)
    expect(view.path()).toBe(path)
    expect(view.get('goes-along').text()).toContain('/app/settings/security')
    expect(view.get('goes-along').text()).toContain(api.workspaces.find((item) => item.id === api.calls('GET', '/me/capabilities')[0]!.headers['x-workspace-id'])!.name)

    await view.wrapper.get('[data-choice="bug"]').trigger('click')
    await write(view, '  It is slow ', 'On my phone.')
    expect(api.calls('POST', '/feedback')[0]!.body).toEqual({ kind: 'bug', title: 'It is slow', body: 'On my phone.', page: '/app/settings/security', workspace_id: api.calls('GET', '/me/capabilities')[0]!.headers['x-workspace-id'] })
    expect(view.get('toasts').text()).toContain('Sent, thank you.')
    expect(view.get('mine').text()).toContain('It is slow')
    expect((view.wrapper.get('input[name="title"]').element as HTMLInputElement).value).toBe('')
    // Nothing is left to be asked about.
    await useRouter().push('/en/app/settings/profile')
    expect(view.path()).toBe('/en/app/settings/profile')
  })

  it('promises an email only to an address that is confirmed', async () => {
    const api = withFeedback(new FakeApi({ ...user, email_verified: false }))
    const view = await open(path, api)
    await write(view, 'It is slow')
    expect(view.get('toasts').text()).toContain('When we answer, you read it here.')
    expect(view.get('toasts').text()).not.toContain('by email.')
    expect(view.get('toasts').text()).toContain('Confirm your email address')
  })

  it('names a page without its language, its query and its ids', () => {
    expect(appPageName('/en/app/accounts/01j9zq?tab=1#top')).toBe('/app/accounts/:id')
    expect(appPageName('/app/settings/time-tracking/')).toBe('/app/settings/time-tracking')
  })

  it('says nothing of a page when the email led here', async () => {
    const api = withFeedback(new FakeApi())
    const view = await open(path, api)
    expect(view.get('goes-along').text()).not.toContain('/app')
    await write(view, 'An idea')
    expect(api.calls('POST', '/feedback')[0]!.body).toMatchObject({ kind: 'idea', body: null, page: null })
  })

  it('wants a title first, and says what the API refuses', async () => {
    const api = withFeedback(new FakeApi())
    const view = await open(path, api)
    await write(view, ' ab ')
    expect(api.calls('POST', '/feedback')).toHaveLength(0)
    expect(view.get('feedback-form').text()).toContain('at least three letters')
    api.on('POST', '/feedback', fail(429, 'rate_limited', { retry_after: 40_000 }))
    await write(view, 'abc')
    expect(view.get('form-error').text()).toContain('tomorrow')
    api.on('POST', '/feedback', fail(422, 'validation_failed', { fields: { body: ['Too long.'] } }))
    await write(view, 'abc')
    expect(view.get('feedback-form').text()).toContain('Too long.')
  })

  it('keeps the words when no answer came, and looks whether it arrived', async () => {
    const api = withFeedback(new FakeApi())
    const view = await open(path, api)
    api.on('POST', '/feedback', () => {
      api.mine = [{ ...data.mine[0]!, id: data.id(77), title: 'Lost on the way' }]
      return fail(502, 'server_error')
    })
    await write(view, 'Lost on the way')
    expect(view.get('form-error').text()).toContain('before you send it again')
    expect(view.get('mine').text()).toContain('Lost on the way')
    expect((view.wrapper.get('input[name="title"]').element as HTMLInputElement).value).toBe('Lost on the way')
  })

  it('empties only what was sent', async () => {
    const api = withFeedback(new FakeApi())
    const view = await open(path, api)
    const letThrough = holdBack('POST', '/feedback')
    await write(view, 'It is slow', 'On my phone.')
    await view.wrapper.get('input[name="title"]').setValue('Another thing')
    await letThrough()
    expect((view.wrapper.get('input[name="title"]').element as HTMLInputElement).value).toBe('Another thing')
    expect((view.wrapper.get('textarea[name="body"]').element as HTMLTextAreaElement).value).toBe('')
    expect(view.get('mine').text()).toContain('It is slow')
  })

  it('asks before typed words go away', async () => {
    const view = await open(path, withFeedback(new FakeApi()))
    await view.wrapper.get('input[name="title"]').setValue('Half a tho')
    void useRouter().push('/en/app/settings/profile')
    await settle()
    expect(view.path()).toBe(path)
    expect(view.get('unsaved').attributes('open')).toBeDefined()
  })

  it('offers nothing to support that acts as the person', async () => {
    const api = withFeedback(new FakeApi())
    api.headers = { 'X-Impersonation': 'active', 'X-Impersonation-Expires-At': impersonation.expires_at }
    const view = await open(path, api)
    expect(view.find('feedback-support').exists()).toBe(true)
    for (const none of ['feedback-form', 'vote', 'delete']) expect(view.find(none).exists()).toBe(false)
    expect(view.get('ideas').text()).toContain('Import from my bank file')
  })
})

it('keeps a title in the other language at the start of its row', async () => {
  const api = withFeedback(new FakeApi())
  api.ideas = [{ ...data.ideas[0]!, title: 'ميزانية مشتركة' }]
  api.mine = [{ ...data.mine[0]!, title: 'التواريخ مقطوعة' }]
  const view = await open(path, api)
  for (const [list, title] of [['ideas', 'ميزانية مشتركة'], ['mine', 'التواريخ مقطوعة']] as const) {
    const block = view.get(list).get('li p')
    expect(block.get('bdi').text()).toBe(title)
    expect(block.attributes('dir')).toBeUndefined()
  }
})

describe('ideas of others', () => {
  it('marks one of my own, with its votes and nothing to tap', async () => {
    const api = withFeedback(new FakeApi())
    api.ideas = [{ ...data.ideas[2]!, is_mine: true }, data.ideas[1]!]
    const view = await open(path, api)
    const [mine, other] = view.get('ideas').findAll('[data-idea-id]')
    expect(mine!.text()).toContain('Your idea')
    expect(mine!.find('button[data-testid="vote"]').exists()).toBe(false)
    expect(mine!.get('[data-testid="votes"]').text()).toContain('12')
    expect(other!.text()).not.toContain('Your idea')
    expect(other!.find('[data-testid="vote"]').exists()).toBe(true)
  })

  it('takes a vote and takes it back, where the idea is', async () => {
    const api = withFeedback(new FakeApi())
    const view = await open(path, api)
    expect(votes(view).map((button) => button.attributes('aria-pressed'))).toEqual(['true', 'false', 'false'])
    await votes(view)[1]!.trigger('click')
    await settle()
    expect(api.calls('POST', `/feedback/${data.ids.bank}/vote`)).toHaveLength(1)
    expect(votes(view)[1]!.attributes('aria-pressed')).toBe('true')
    expect(votes(view)[1]!.attributes('aria-label')).toBe('I want this too: Import from my bank file. 32')
    await votes(view)[0]!.trigger('click')
    await settle()
    expect(api.calls('DELETE', `/feedback/${data.ids.budget}/vote`)).toHaveLength(1)
    expect(votes(view)[0]!.text()).toBe('41')
  })

  it('takes an idea away that is not shown any more, and asks again after a lost answer', async () => {
    const api = withFeedback(new FakeApi())
    const view = await open(path, api)
    api.ideas = api.ideas.slice(0, 2)
    await votes(view)[2]!.trigger('click')
    await settle()
    expect(view.get('toasts').text()).toContain('not shown any more')
    expect(votes(view)).toHaveLength(2)
    api.on('POST', '/feedback/*/vote', () => {
      api.ideas = api.ideas.map((idea) => ({ ...idea, votes: 99 }))
      return fail(500, 'server_error')
    })
    await votes(view)[1]!.trigger('click')
    await settle()
    expect(votes(view)[1]!.text()).toBe('99')
  })
})

describe('what somebody sent', () => {
  it('shows what became of it and our answer as text', async () => {
    const api = withFeedback(new FakeApi())
    api.mine = [{ ...data.mine[0]!, answer: '<b>Done</b> https://example.com' }]
    const view = await open(path, api)
    expect(flat(view.get('mine').text())).toContain('Done')
    expect(view.get('answer').text()).toContain('<b>Done</b> https://example.com')
    expect(view.get('answer').find('a, b').exists()).toBe(false)
  })

  it('deletes one after a question', async () => {
    const api = withFeedback(new FakeApi())
    const view = await open(path, api)
    await view.get('delete').trigger('click')
    expect(api.calls('DELETE', `/feedback/${data.ids.dates}`)).toHaveLength(0)
    await view.wrapper.get('dialog[open] [data-testid="confirm"]').trigger('click')
    await settle()
    expect(api.calls('DELETE', `/feedback/${data.ids.dates}`)).toHaveLength(1)
    expect(view.get('mine').text()).toContain('Nothing yet.')
  })

  it('speaks Arabic, and says when a list cannot be loaded without losing the form', async () => {
    const api = withFeedback(new FakeApi())
    api.on('GET', '/feedback', fail(500, 'server_error'))
    const view = await open('/app/settings/feedback', api)
    expect(view.get('feedback-form').text()).toContain('احكِ لنا أكثر')
    expect(view.get('ideas').find('[data-testid="error-state"]').exists()).toBe(true)
  })
})
