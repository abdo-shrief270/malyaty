import { describe, expect, it } from 'vitest'
import { useRouter } from '#imports'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import { RIGHT_CODE } from '../../admin/tests/support/admin-api'
import { click, dialog, holdBack, plain, type View } from '../../admin/tests/support/view'
import * as data from './fixtures/feedback'
import { AdminFeedbackApi } from './support/feedback-api'

isolateTests()

const pathOf = (id: string) => `/en/admin/feedback/${id}`
const apiOf = (id: string) => `/admin/feedback/${id}`
const rows = (view: View) => view.get('messages').findAll('[data-feedback-id]').length
const area = (view: View, name: string) => view.wrapper.get(`textarea[name="${name}"]`)
const valueOf = (view: View, name: string) => (area(view, name).element as HTMLTextAreaElement).value
async function choose(view: View, status: string): Promise<void> {
  await view.wrapper.get(`[data-choice="${status}"]`).trigger('click')
  await settle()
}
async function submit(view: View, form: string): Promise<void> {
  await view.get(form).trigger('submit')
  await settle()
}

describe('the messages in the panel', () => {
  it('lists them with how many there are of each status', async () => {
    const view = await open('/en/admin/feedback', new AdminFeedbackApi())
    expect(rows(view)).toBe(5)
    expect(view.wrapper.findAll('[data-chip]').map((chip) => chip.text())).toEqual(['New 3', 'Planned 7', 'Done 19', 'Not now 5', 'All'])
    expect(view.get('messages').text()).toContain('Deleted account')
    expect(view.wrapper.get(`[data-feedback-id="${data.ids.pdf}"] a`).attributes('href')).toBe(pathOf(data.ids.pdf))
    // Only an idea can be voted for.
    expect(view.wrapper.findAll('[data-testid="votes"]')).toHaveLength(2)
  })

  it('keeps its filters in the address, and drops what the API would refuse', async () => {
    const api = new AdminFeedbackApi()
    const view = await open('/en/admin/feedback?status=lost&kind=bug', api)
    expect(Object.fromEntries(api.calls('GET', '/admin/feedback')[0]!.query)).toEqual({ 'filter[kind]': 'bug', limit: '25' })
    await view.wrapper.get('[data-chip="done"]').trigger('click')
    await settle()
    expect(view.path()).toBe('/en/admin/feedback?status=done&kind=bug')
    expect(rows(view)).toBe(1)
    await view.wrapper.get('[data-chip="declined"]').trigger('click')
    await settle()
    await click(view, 'clear-filters')
    expect(view.path()).toBe('/en/admin/feedback')
    await view.wrapper.get('select[name="sort"]').setValue('-votes')
    await settle()
    expect(api.calls('GET', '/admin/feedback').at(-1)!.query.get('sort')).toBe('-votes')
  })

  it('shows what one user wrote, from an address, and leads back to all', async () => {
    const api = new AdminFeedbackApi()
    const omar = data.messages[0]!.user!
    const view = await open(`/en/admin/feedback?user_id=${omar.id}`, api)
    expect(api.calls('GET', '/admin/feedback')[0]!.query.get('filter[user_id]')).toBe(omar.id)
    expect(rows(view)).toBe(1)
    expect(plain(view.get('one-sender').text())).toContain('Only messages from Omar Hassan')
    expect(view.wrapper.get('[data-chip="new"]').text()).toBe('New 1')
    // A status that leaves nothing does not forget whose they are.
    await view.wrapper.get('[data-chip="done"]').trigger('click')
    await settle()
    expect(plain(view.get('one-sender').text())).toContain('Omar Hassan')
    await click(view, 'all-senders')
    expect(view.path()).toBe('/en/admin/feedback?status=done')
    expect(view.find('one-sender').exists()).toBe(false)
    expect(view.wrapper.get('[data-chip="new"]').text()).toBe('New 3')
  })

  it('does not ask for a user that cannot be one', async () => {
    const api = new AdminFeedbackApi()
    const view = await open('/en/admin/feedback?user_id=somebody', api)
    expect(api.calls('GET', '/admin/feedback')[0]!.query.has('filter[user_id]')).toBe(false)
    expect(view.find('one-sender').exists()).toBe(false)
  })

  it('works without the numbers', async () => {
    const view = await open('/en/admin/feedback', new AdminFeedbackApi().read('/admin/feedback/summary', () => fail(500, 'server_error')))
    expect(view.wrapper.get('[data-chip="new"]').text()).toBe('New')
    expect(rows(view)).toBe(5)
  })
})

it('keeps a title in the other language at the start of its row', async () => {
  const api = new AdminFeedbackApi()
  api.messages = [{ ...data.messages[0]!, title: 'الفاتورة لا تفتح' }]
  const link = (await open('/en/admin/feedback', api)).get('messages').get('a')
  // It turns in itself, not the line it is on.
  expect(link.get('bdi').text()).toBe('الفاتورة لا تفتح')
  expect(link.attributes('dir')).toBeUndefined()
})

describe('one message', () => {
  it('counts the new ones in the navigation again when the status changed', async () => {
    const api = new AdminFeedbackApi()
    const view = await open(pathOf(data.ids.pdf), api)
    const badge = () => view.wrapper.get('a[href="/en/admin/feedback"][data-nav-key="feedback"]').text()
    expect(badge()).toContain('3')
    api.summary = { ...data.summary, waiting: 2 }
    await choose(view, 'planned')
    expect(badge()).toContain('2')
  })

  it('counts there what waits for us, which an answer ends as well', async () => {
    const api = new AdminFeedbackApi()
    // One more is new, and was answered.
    api.summary = { ...data.summary, counts: { ...data.summary.counts, new: 4 } }
    const view = await open(pathOf(data.ids.pdf), api)
    const badge = () => view.wrapper.get('[data-nav-key="feedback"]').text()
    expect(badge()).toContain('3')
    api.summary = { ...api.summary, waiting: 2 }
    await area(view, 'answer').setValue('Try again')
    await submit(view, 'answer-form')
    expect(badge()).toContain('2')
  })

  it('shows what was written as text, and from where', async () => {
    const view = await open(pathOf(data.ids.pdf), new AdminFeedbackApi())
    const body = view.get('message-body')
    expect(body.text()).toContain('<b>nothing</b>')
    expect(body.find('a, b').exists()).toBe(false)
    const sender = view.get('sender').text()
    for (const part of ['Omar Hassan', '/app/invoices/:id', 'iPhone', 'English', 'Not given']) expect(sender).toContain(part)
    // A problem is nobody else's to see.
    expect(view.find('public').exists()).toBe(false)
  })

  it('changes the status with the second factor', async () => {
    const api = new AdminFeedbackApi()
    api.recent = false
    const view = await open(pathOf(data.ids.budget), api)
    await choose(view, 'planned')
    expect(plain(view.get('second-factor-about').text())).toBe('Change the status of Share a budget with my wife')
    await view.get('second-factor-form').get('input').setValue(RIGHT_CODE)
    await submit(view, 'second-factor-form')
    expect(api.calls('PATCH', apiOf(data.ids.budget)).at(-1)!.body).toEqual({ status: 'planned' })
    expect(view.wrapper.get('[data-choice="planned"]').attributes('aria-pressed')).toBe('true')
    expect(view.get('toasts').text()).toContain('Saved.')
  })

  it('shows an idea to others and hides it', async () => {
    const api = new AdminFeedbackApi()
    const view = await open(pathOf(data.ids.budget), api)
    const toggle = () => view.get('public').get('button')
    expect(toggle().attributes('aria-checked')).toBe('true')
    await toggle().trigger('click')
    await settle()
    expect(api.calls('PATCH', apiOf(data.ids.budget))[0]!.body).toEqual({ is_public: false })
    expect(toggle().attributes('aria-checked')).toBe('false')
    api.write('PATCH', '/admin/feedback/*', fail(422, 'validation_failed'))
    await toggle().trigger('click')
    await settle()
    expect(toggle().attributes('aria-checked')).toBe('false')
    expect(view.find('public-error').exists()).toBe(true)
  })

  it('answers, and keeps a note that is being typed', async () => {
    const api = new AdminFeedbackApi()
    const view = await open(pathOf(data.ids.budget), api)
    await submit(view, 'answer-form')
    expect(view.get('answer-form').text()).toContain('This is needed.')
    await area(view, 'note').setValue('Half a note')
    await area(view, 'answer').setValue(' We are building it. ')
    await submit(view, 'answer-form')
    expect(api.calls('POST', `${apiOf(data.ids.budget)}/answer`)[0]!.body).toEqual({ answer: 'We are building it.' })
    expect(view.get('toasts').text()).toContain('on its way by email')
    expect(view.get('answer-form').text()).toContain('Last answered 31 Dec 2026')
    expect(view.find('not-emailed').exists()).toBe(false)
    expect(valueOf(view, 'note')).toBe('Half a note')

    await area(view, 'note').setValue(' ')
    await submit(view, 'note-form')
    expect(api.calls('PATCH', apiOf(data.ids.budget))[0]!.body).toEqual({ admin_note: null })
  })

  it('keeps what is typed while an answer or a note is sent', async () => {
    const view = await open(pathOf(data.ids.dates), new AdminFeedbackApi())
    await area(view, 'answer').setValue('It is in the app.')
    let letThrough = holdBack('POST', `${apiOf(data.ids.dates)}/answer`)
    await submit(view, 'answer-form')
    await area(view, 'answer').setValue('It is in the app. Update it first.')
    await letThrough()
    expect(valueOf(view, 'answer')).toBe('It is in the app. Update it first.')
    expect(view.get('send-answer').attributes('disabled')).toBeUndefined()

    await area(view, 'note').setValue('Told him')
    letThrough = holdBack('PATCH', apiOf(data.ids.dates))
    await submit(view, 'note-form')
    await area(view, 'note').setValue('')
    await letThrough()
    expect(valueOf(view, 'note')).toBe('')
  })

  it('does not offer to send the same answer again', async () => {
    const api = new AdminFeedbackApi()
    const view = await open(pathOf(data.ids.dates), api)
    const rests = () => view.get('send-answer').attributes('disabled') !== undefined
    expect(rests()).toBe(true)
    await area(view, 'answer').setValue('In the app now.')
    expect(rests()).toBe(false)
    ;(view.get('send-answer').element as HTMLElement).focus()
    await submit(view, 'answer-form')
    expect(rests()).toBe(true)
    // The button had the focus.
    expect(document.activeElement?.getAttribute('data-testid')).toBe('answer-form')
    await submit(view, 'answer-form')
    expect(api.calls('POST', `${apiOf(data.ids.dates)}/answer`)).toHaveLength(1)
  })

  it('says when nobody was written to, and then it can be sent again', async () => {
    const api = new AdminFeedbackApi()
    api.emailed = false
    const view = await open(pathOf(data.ids.pdf), api)
    await area(view, 'answer').setValue('Try again')
    await submit(view, 'answer-form')
    expect(view.get('not-emailed').text()).toContain('no email was sent')
    for (const reason of ['suspended', 'deleted', 'not confirmed']) expect(view.get('not-emailed').text()).toContain(reason)
    expect(view.get('toasts').text()).not.toContain('by email')
    api.emailed = true
    await submit(view, 'answer-form')
    expect(api.calls('POST', `${apiOf(data.ids.pdf)}/answer`)).toHaveLength(2)
    expect(view.find('not-emailed').exists()).toBe(false)
    expect(view.get('send-answer').attributes('disabled')).toBeDefined()
  })

  it('still says so after the page was loaded again, and takes the same answer', async () => {
    const api = new AdminFeedbackApi()
    api.messages = api.messages.map((item) => (item.id === data.ids.dates ? { ...item, answer_emailed: false } : item))
    const view = await open(pathOf(data.ids.dates), api)
    expect(view.get('not-emailed').text()).toContain('no email was sent')
    expect(view.get('answer-form').text()).toContain('Last answered 25 Dec 2026')
    expect(view.get('answer-form').text()).not.toContain('by email')
    expect(view.get('answer-form').text()).not.toContain('emailed too')
    expect(view.get('send-answer').attributes('disabled')).toBeUndefined()
    await submit(view, 'answer-form')
    expect(api.calls('POST', `${apiOf(data.ids.dates)}/answer`)[0]!.body).toEqual({ answer: 'Fixed, thank you for telling us.' })
    expect(view.find('not-emailed').exists()).toBe(false)
    expect(view.get('answer-form').text()).toContain('emailed too')
    expect(view.get('send-answer').attributes('disabled')).toBeDefined()
  })

  it('offers no answer to somebody who is gone', async () => {
    const view = await open(pathOf(data.ids.bank), new AdminFeedbackApi())
    expect(view.find('nobody-to-answer').exists()).toBe(true)
    expect(view.find('answer-form').exists()).toBe(false)
  })

  it('looks what is there after an answer that got lost, and does not send it twice by itself', async () => {
    const api = new AdminFeedbackApi()
    const view = await open(pathOf(data.ids.pdf), api)
    api.write('POST', '/admin/feedback/*/answer', () => {
      api.messages = api.messages.map((item) => (item.id === data.ids.pdf ? { ...item, answer: 'Try again', answered_at: '2026-12-31T18:00:00Z' } : item))
      return fail(504, 'server_error')
    })
    await area(view, 'answer').setValue('Try again')
    await submit(view, 'answer-form')
    expect(view.get('answer-error').text()).toContain('Check the time of the last answer')
    expect(view.get('answer-form').text()).toContain('Last answered 31 Dec 2026')
    expect(api.calls('POST', `${apiOf(data.ids.pdf)}/answer`)).toHaveLength(1)
  })

  it('asks before typed words go away', async () => {
    const view = await open(pathOf(data.ids.pdf), new AdminFeedbackApi())
    await area(view, 'answer').setValue('Half an ans')
    void useRouter().push('/en/admin/users')
    await settle()
    expect(view.path()).toBe(pathOf(data.ids.pdf))
    expect(dialog(view).text()).toContain('Leave without saving?')
  })

  it('says so when it is not there', async () => {
    const view = await open(pathOf('nothing'), new AdminFeedbackApi())
    expect(view.get('missing').text()).toContain('There is no message at this address.')
  })

  it('opens for nobody else', async () => {
    const api = new AdminFeedbackApi()
    api.on('GET', '/admin/session', fail(403, 'admin_forbidden'))
    const view = await open('/en/admin/feedback', api)
    expect(view.find('admin-forbidden').exists()).toBe(true)
    expect(api.calls('GET', '/admin/feedback')).toHaveLength(0)
  })
})
