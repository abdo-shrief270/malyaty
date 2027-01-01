import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useRouter } from '#imports'
import { fail, ok } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import { RIGHT_CODE } from '../../admin/tests/support/admin-api'
import { click, confirm, dialog, holdBack, type View } from '../../admin/tests/support/view'
import * as data from './fixtures/announcements'
import { AdminAnnouncementsApi } from './support/announcements-api'

isolateTests()
beforeEach(() => void vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-31T15:00:00Z') }))
afterEach(() => void vi.useRealTimers())

const page = '/en/admin/announcements'
const LIST = '/admin/announcements'
const row = (view: View, id: string) => view.wrapper.find(`[data-announcement-id="${id}"]`)
const field = (view: View, name: string) => view.wrapper.get(`[name="${name}"]`)
const valueOf = (view: View, name: string) => (field(view, name).element as HTMLInputElement).value
async function press(view: View, id: string, button: string): Promise<void> {
  await row(view, id).get(`[data-testid="${button}"]`).trigger('click')
  await settle()
}
const isoOf = (local: string) => new Date(local).toISOString()
const flat = (text: string) => text.replace(/[\u2066-\u2069]/g, '').replace(/\s+/g, ' ').trim()

describe('the announcements in the panel', () => {
  it('is in the navigation and lists them with their state, who saw and who closed them', async () => {
    const view = await open(page, new AdminAnnouncementsApi())
    expect(view.wrapper.find('[data-nav-key="announcements"]').attributes('href')).toBe(page)
    expect(view.wrapper.findAll('[data-testid="state"]').map((state) => state.text())).toEqual(['Draft', 'Planned', 'Showing', 'Ended'])
    expect(row(view, data.ids.work).text()).toContain('seen by 388')
    expect(row(view, data.ids.work).text()).toContain('closed by 12')
    expect(flat(row(view, data.ids.planned).text())).toContain('Freelance accounts · 1 Jan 2027')
    // A draft that is there in one language only is called by that.
    expect(row(view, data.ids.draft).text()).toContain('التقارير أسرع الآن')
    // At the start of its row, as the others.
    expect(row(view, data.ids.draft).get('p bdi').text()).toBe('التقارير أسرع الآن')
    expect(row(view, data.ids.draft).find('[dir="auto"]').exists()).toBe(false)
    expect(row(view, data.ids.draft).text()).not.toContain('seen by')
    expect(row(view, data.ids.work).find('[data-testid="end"]').exists()).toBe(true)
    expect(row(view, data.ids.planned).find('[data-testid="end"]').exists()).toBe(false)
    expect(view.get('zone').text()).toContain(Intl.DateTimeFormat().resolvedOptions().timeZone)
  })

  it('shows what is typed as the app will, and publishes it', async () => {
    const api = new AdminAnnouncementsApi()
    const view = await open(page, api)
    expect(view.get('preview').text()).toContain('Your text appears here')
    expect(view.wrapper.findAll('select[name="opens"] option').map((option) => option.text()).slice(0, 2)).toEqual(['Nothing', 'Transactions'])
    await field(view, 'text_ar').setValue('الفواتير جاهزة')
    await field(view, 'text_en').setValue(' Invoices are\nhere ')
    expect(view.get('preview').text()).toContain('Invoices are here')
    expect(view.get('preview').find('[data-testid="announcement-open"]').exists()).toBe(false)
    await field(view, 'opens').setValue('/app/invoices')
    expect(view.get('preview').get('[data-testid="announcement-open"]').element.closest('[inert]')).not.toBeNull()
    await field(view, 'audience').setValue('freelance')
    await field(view, 'starts_at').setValue('2027-01-01T09:00')
    await click(view, 'publish')
    expect(api.calls('POST', LIST)[0]!.body).toEqual({ text_ar: 'الفواتير جاهزة', text_en: 'Invoices are here', audience: 'freelance', opens: '/app/invoices', starts_at: isoOf('2027-01-01T09:00'), ends_at: null, is_published: true })
    expect(view.get('toasts').text()).toContain('shows from the time you chose')
    expect(view.wrapper.findAll('[data-announcement-id]')).toHaveLength(5)
    expect(valueOf(view, 'text_en')).toBe('')
    await useRouter().push('/en/admin/users')
    expect(view.path()).toBe('/en/admin/users')
  })

  it('publishes only both languages in the right order of times, and keeps a draft of one', async () => {
    const api = new AdminAnnouncementsApi()
    const view = await open(page, api)
    await click(view, 'save-draft')
    expect(view.get('announcement-form').text()).toContain('Write it in one language at least.')
    await field(view, 'text_ar').setValue('مرحبًا')
    await field(view, 'starts_at').setValue('2027-01-02T09:00')
    await field(view, 'ends_at').setValue('2027-01-01T09:00')
    await click(view, 'publish')
    expect(view.get('announcement-form').text()).toContain('write it in both languages')
    expect(view.get('announcement-form').text()).toContain('It must end after it starts.')
    expect(document.activeElement?.getAttribute('name')).toBe('text_en')
    await field(view, 'starts_at').setValue('')
    await field(view, 'ends_at').setValue('2026-12-30T09:00')
    await field(view, 'text_en').setValue('Hello')
    await click(view, 'publish')
    expect(view.get('announcement-form').text()).toContain('This time has passed already.')
    expect(api.calls('POST', LIST)).toHaveLength(0)
    await field(view, 'ends_at').setValue('')
    await field(view, 'text_en').setValue('')
    await click(view, 'save-draft')
    expect(api.calls('POST', LIST)[0]!.body).toMatchObject({ text_ar: 'مرحبًا', text_en: null, is_published: false })
  })

  it('sends only what was changed, and keeps a page that it does not know', async () => {
    const api = new AdminAnnouncementsApi()
    const view = await open(page, api)
    await press(view, data.ids.draft, 'change')
    expect(valueOf(view, 'opens')).toBe('/app/old-reports')
    await field(view, 'text_en').setValue('Reports are faster')
    await click(view, 'publish')
    expect(api.calls('PATCH', `${LIST}/${data.ids.draft}`)[0]!.body).toEqual({ text_en: 'Reports are faster', is_published: true })
    expect(row(view, data.ids.draft).text()).toContain('Showing')
    // The seconds of its beginning are not in the form, and stay.
    await press(view, data.ids.work, 'change')
    expect(view.get('publish').text()).toBe('Save')
    await field(view, 'audience').setValue('company')
    await click(view, 'publish')
    expect(api.calls('PATCH', `${LIST}/${data.ids.work}`)[0]!.body).toEqual({ audience: 'company' })
    await press(view, data.ids.work, 'change')
    await click(view, 'save-draft')
    expect(api.calls('PATCH', `${LIST}/${data.ids.work}`)[1]!.body).toEqual({ is_published: false })
    expect(row(view, data.ids.work).text()).toContain('Draft')
  })

  it('keeps what is typed while it is saved, as a change of what was saved', async () => {
    const api = new AdminAnnouncementsApi()
    const view = await open(page, api)
    await field(view, 'text_en').setValue('Hello')
    await field(view, 'audience').setValue('freelance')
    const letThrough = holdBack('POST', LIST)
    await click(view, 'save-draft')
    await field(view, 'text_en').setValue('Hello again')
    await letThrough()
    expect(valueOf(view, 'text_en')).toBe('Hello again')
    expect(valueOf(view, 'audience')).toBe('freelance')
    await click(view, 'save-draft')
    expect(api.calls('POST', LIST)).toHaveLength(1)
    const [saved] = api.announcements
    expect(api.calls('PATCH', `${LIST}/${saved!.id}`)[0]!.body).toEqual({ text_en: 'Hello again' })
    expect(valueOf(view, 'text_en')).toBe('')
  })

  it('asks before another one takes the place of what was typed', async () => {
    const view = await open(page, new AdminAnnouncementsApi())
    await field(view, 'text_en').setValue('Hello')
    await press(view, data.ids.work, 'change')
    expect(dialog(view).text()).toContain('Leave without saving?')
    expect(valueOf(view, 'text_en')).toBe('Hello')
  })

  it('ends one now, with the second factor when it is asked for', async () => {
    const api = new AdminAnnouncementsApi()
    api.recent = false
    const view = await open(page, api)
    await press(view, data.ids.work, 'end')
    expect(view.get('second-factor-about').text()).toBe('End an announcement')
    await view.get('second-factor').get('input').setValue(RIGHT_CODE)
    await view.get('second-factor-form').trigger('submit')
    await settle()
    expect(api.calls('PATCH', `${LIST}/${data.ids.work}`).at(-1)!.body).toEqual({ ends_at: '2026-12-31T15:00:00.000Z' })
    expect(row(view, data.ids.work).text()).toContain('Ended')
    expect(row(view, data.ids.work).find('[data-testid="end"]').exists()).toBe(false)
  })

  it('says that it ended only when it did: the clock of this device can be wrong', async () => {
    const api = new AdminAnnouncementsApi()
    const work = api.announcements.find((item) => item.id === data.ids.work)!
    const path = `${LIST}/${data.ids.work}`
    // The clock here is ten minutes ahead.
    api.on('PATCH', path, ({ body }) => ok({ data: { ...work, ends_at: body!.ends_at as string, state: 'showing' } }))
    const view = await open(page, api)
    await press(view, data.ids.work, 'end')
    expect(view.get('toasts').text()).toBe('')
    expect(view.get('list-error').text()).toContain('It has not ended yet')
    expect(row(view, data.ids.work).text()).toContain('Showing')
    expect(row(view, data.ids.work).find('[data-testid="end"]').exists()).toBe(true)
    // Or behind, and it began only just now.
    api.on('PATCH', path, fail(422, 'validation_failed', { fields: { ends_at: ['It must end after it starts.'] } }))
    await press(view, data.ids.work, 'end')
    expect(view.get('list-error').text()).toContain('It has not ended yet')
    // Somebody made it a draft meanwhile.
    api.on('PATCH', path, ok({ data: { ...work, is_published: false, state: 'draft' } }))
    await press(view, data.ids.work, 'end')
    expect(view.find('list-error').exists()).toBe(false)
    expect(view.get('toasts').text()).toContain('It is a draft now. Nobody sees it.')
    expect(row(view, data.ids.work).text()).toContain('Draft')
  })

  it('deletes one after asking, and what is being typed in it stays as a new one', async () => {
    const api = new AdminAnnouncementsApi()
    const view = await open(page, api)
    await press(view, data.ids.work, 'change')
    await field(view, 'text_en').setValue('Work on Saturday')
    await press(view, data.ids.work, 'remove')
    expect(dialog(view).text()).toContain(data.plain.text.en)
    expect(api.calls('DELETE', `${LIST}/${data.ids.work}`)).toHaveLength(0)
    await confirm(view)
    expect(row(view, data.ids.work).exists()).toBe(false)
    expect(view.get('form-error').text()).toContain('save it as a new one')
    await click(view, 'save-draft')
    expect(api.calls('POST', LIST)[0]!.body).toMatchObject({ text_en: 'Work on Saturday', text_ar: data.plain.text.ar })
  })

  it('looks again when an answer got lost, and keeps the text', async () => {
    const api = new AdminAnnouncementsApi()
    api.on('POST', LIST, fail(502, 'server_error'))
    const view = await open(page, api)
    await field(view, 'text_en').setValue('Hello')
    await click(view, 'save-draft')
    expect(view.get('form-error').text()).toContain('could not see whether this was saved')
    expect(api.calls('GET', LIST)).toHaveLength(2)
    expect(valueOf(view, 'text_en')).toBe('Hello')

    api.on('PATCH', `${LIST}/${data.ids.work}`, fail(502, 'server_error'))
    await press(view, data.ids.work, 'end')
    expect(view.get('list-error').text()).toContain('could not see whether it ended')
    // It was deleted after all.
    api.on('DELETE', `${LIST}/${data.ids.work}`, () => {
      api.announcements = api.announcements.filter((item) => item.id !== data.ids.work)
      return fail(502, 'server_error')
    })
    await press(view, data.ids.work, 'remove')
    await confirm(view)
    expect(row(view, data.ids.work).exists()).toBe(false)
    expect(view.wrapper.findAll('dialog[open]')).toHaveLength(0)
  })

  it('shows what the API refuses at its field', async () => {
    const api = new AdminAnnouncementsApi()
    api.on('POST', LIST, fail(422, 'validation_failed', { fields: { ends_at: ['It must end after it starts.'] } }))
    const view = await open(page, api)
    await field(view, 'text_en').setValue('Hello')
    await click(view, 'save-draft')
    expect(field(view, 'ends_at').attributes('aria-invalid')).toBe('true')
  })

  it('says when there is none and when the list does not come', async () => {
    const api = new AdminAnnouncementsApi()
    api.announcements = []
    let view = await open(page, api)
    expect(view.get('empty-state').text()).toContain('Nothing has been announced yet.')
    view.wrapper.unmount()
    view = await open(page, new AdminAnnouncementsApi().on('GET', LIST, fail(503, 'service_unavailable')) as AdminAnnouncementsApi)
    expect(view.find('error-state').exists()).toBe(true)
    expect(view.find('announcement-form').exists()).toBe(true)
  })
})
