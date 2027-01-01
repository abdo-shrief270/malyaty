import type { DOMWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, ref } from 'vue'
import { AttachmentPicker, AttachmentsPanel } from '#components'
import { useAttachmentUploads, useRouter, useWorkspaceApi, useWorkspaces } from '#imports'
import { registerWidgets } from '~/utils/registries'
import type { ApiData } from '~/types/api'
import type { Attachment } from '#layers/attachments/app/types/attachments'
import * as shell from '../../../tests/fixtures/data'
import { fail } from '../../../tests/support/fake-api'
import { isolateTests, open, settle } from '../../../tests/support/nuxt'
import * as data from './fixtures/attachments'
import { AttachmentsApi } from './support/attachments-api'
import { useFakeUploads } from './support/fake-upload'

// <AttachmentsPanel> as the page of a due uses it, and the picker in a form whose record does not exist yet. Both run
// inside a dashboard widget: this layer has no page.
isolateTests()

const { ids } = data
const record = { type: 'due', recordId: ids.due }
const held = ref<Attachment[]>([])
const formResult = vi.fn()
const created = vi.fn()
const revoked = vi.fn()

beforeEach(() => {
  let count = 0
  formResult.mockReset()
  created.mockReset().mockImplementation(() => `blob:test/${++count}`)
  revoked.mockReset()
  vi.spyOn(URL, 'createObjectURL').mockImplementation(created)
  vi.spyOn(URL, 'revokeObjectURL').mockImplementation(revoked)
})

afterEach(() => {
  vi.restoreAllMocks()
})

const useDue = () => {
  const api = useWorkspaceApi()
  return async () => (await api.get<ApiData<{ attachments: Attachment[] }>>(`/dues/${ids.due}`)).data.attachments
}

const DuePage = (can: { update: boolean }) =>
  defineComponent({
    setup() {
      const load = useDue()
      return () => h(AttachmentsPanel, { ...record, can, load, attachments: held.value, 'onUpdate:attachments': (value: Attachment[]) => (held.value = value) })
    },
  })

/** `first`: the panel takes the place of the form before the files are sent, as on the pages for a new due and transaction. */
const newDue = (first: boolean) => defineComponent({
  setup() {
    const files = useAttachmentUploads({ defaultKind: 'invoice' })
    const load = useDue()
    const left = ref(0)
    const save = async () => {
      if (first) {
        left.value = 1
        await nextTick()
      }
      await files.upload({ type: 'due', id: ids.due }).then(
        (result) => {
          left.value = result.left
          formResult(result)
        },
        (cause: Error) => formResult(cause.name),
      )
    }
    return () =>
      left.value
        ? h(AttachmentsPanel, { ...record, can: { update: true }, load, attachments: held.value, 'onUpdate:attachments': (value: Attachment[]) => (held.value = value), uploads: files })
        : h('form', { 'data-testid': 'new-due', onSubmit: (event: Event) => (event.preventDefault(), save()) }, [h(AttachmentPicker, { uploads: files })])
  },
})

const NewDue = newDue(false)

async function openWidget(component: ReturnType<typeof defineComponent>, api: AttachmentsApi, language = 'en') {
  registerWidgets({ fx_files: component })
  held.value = api.files
  api.capabilities[shell.ids.personal] = { ...api.capabilities[shell.ids.personal]!, widgets: [{ key: 'fx_files', size: 'full' }] }
  const view = await open(language === 'en' ? '/en/app' : '/app', api)
  const press = async (testId: string, at = 0) => {
    await view.wrapper.findAll(`[data-testid="${testId}"]`)[at]!.trigger('click')
    await settle()
  }
  const choose = async (...files: File[]) => {
    const input = view.get('file-input')
    Object.defineProperty(input.element, 'files', { value: files, configurable: true })
    await input.trigger('change')
    await settle()
  }
  const drafts = () => view.wrapper.findAll('[data-draft]')
  return {
    ...view,
    press,
    choose,
    drafts,
    draft: (name: string) => view.wrapper.get(`[data-draft="${name}"]`),
    statuses: () => drafts().map((item) => `${item.attributes('data-draft')}: ${item.attributes('data-status')}`),
    rows: () => view.wrapper.findAll('[data-attachment-id]'),
    names: () => view.wrapper.findAll('[data-attachment-id] bdi:first-child').map((item) => item.text()).filter((text) => /\.\w+$/.test(text)),
    dialog: () => view.wrapper.get('dialog[open]'),
  }
}
const openPanel = (api = new AttachmentsApi(), { can = { update: true }, language = 'en' } = {}) => openWidget(DuePage(can), api, language)

const jpeg = (name = 'new.jpg') => new File(['picture'], name, { type: 'image/jpeg' })
const pdf = (name = 'new.pdf') => new File(['paper'], name, { type: 'application/pdf' })

describe('the files of a record', () => {
  it('shows a picture for images a browser can draw and a tile with the facts for the rest', async () => {
    const view = await openPanel()
    expect(view.names()).toEqual(data.attachments.map((item) => item.original_name))
    const row = (id: string) => view.wrapper.get(`[data-attachment-id="${id}"]`)
    expect(row(ids.photo).get('img').attributes()).toMatchObject({ src: data.link(ids.photo), alt: '', loading: 'lazy', referrerpolicy: 'no-referrer' })
    expect(row(ids.heic).find('img').exists()).toBe(false)
    expect(row(ids.heic).text()).toMatch(/Something else · HEIC photo · 2\.3 MB · 20 Dec 2026/)
    expect(row(ids.warranty).text()).toContain('Ends on 20 Dec 2027')
  })

  it('asks for a fresh link once when the picture does not load, then shows a tile', async () => {
    const api = new AttachmentsApi()
    const view = await openPanel(api)
    const row = view.wrapper.get(`[data-attachment-id="${ids.photo}"]`)
    await row.get('img').trigger('error')
    await settle()
    expect(row.get('img').attributes('src')).not.toBe(data.link(ids.photo))
    await row.get('img').trigger('error')
    await settle()
    expect(row.find('[data-testid="file-tile"]').exists()).toBe(true)
    expect(api.calls('GET', `/attachments/${ids.photo}`)).toHaveLength(1)
  })

  it('has an empty state, in both languages', async () => {
    const english = await openPanel(new AttachmentsApi(data.allKeys, []))
    expect(english.get('attachments-empty').text()).toContain('There are no files here yet.')
    english.wrapper.unmount()
    const arabic = await openPanel(new AttachmentsApi(data.allKeys, []), { language: 'ar' })
    expect(arabic.get('attachments-empty').text()).toContain('لا توجد ملفات هنا بعد.')
    expect(arabic.get('choose-files').text()).toBe('اختر ملفات')
  })

  it.each([
    ['a viewer', ['attachments.view'], { update: true }],
    ['who may not change the record', data.allKeys, { update: false }],
  ])('lets %s look and download only', async (_who, keys, can) => {
    const view = await openPanel(new AttachmentsApi(keys), { can })
    expect(view.rows()).toHaveLength(5)
    expect(view.find('download-file').exists()).toBe(true)
    expect(view.find('delete-file').exists()).toBe(false)
    expect(view.find('attachment-picker').exists()).toBe(false)
  })

  it('asks for each permission by itself', async () => {
    const view = await openPanel(new AttachmentsApi(['attachments.view', 'attachments.create']))
    expect(view.find('attachment-picker').exists()).toBe(true)
    expect(view.find('delete-file').exists()).toBe(false)
  })

  it('says so to who may not see files', async () => {
    const view = await openPanel(new AttachmentsApi([]))
    expect(view.get('attachments-no-access').text()).toBe('Your role in this workspace does not include attachments.')
    expect(view.rows()).toHaveLength(0)
  })
})

describe('opening', () => {
  it('shows a picture large with a fresh link, and goes on with the arrows, back round at the end', async () => {
    const api = new AttachmentsApi()
    const view = await openPanel(api)
    await view.press('open-file')
    const picture = () => view.dialog().get('img').attributes()
    expect(api.calls('GET', `/attachments/${ids.photo}`)).toHaveLength(1)
    expect(picture().alt).toBe('Receipt: fridge receipt.jpg')
    expect(picture().src).not.toBe(data.link(ids.photo))
    expect(view.dialog().text()).toContain('1 of 2')
    await view.dialog().trigger('keydown', { key: 'ArrowRight' })
    await settle()
    expect(picture().alt).toBe('Warranty: warranty card.png')
    await view.dialog().trigger('keydown', { key: 'ArrowRight' })
    await settle()
    expect(picture().alt).toBe('Receipt: fridge receipt.jpg')
    await view.press('viewer-close')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
  })

  it('reads the arrows the other way in Arabic', async () => {
    const files = [...data.attachments, data.attachment(ids.due, 'third.webp', { mime: 'image/webp' })]
    const view = await openPanel(new AttachmentsApi(data.allKeys, files), { language: 'ar' })
    await view.press('open-file')
    await view.dialog().trigger('keydown', { key: 'ArrowLeft' })
    await settle()
    expect(view.dialog().get('h2').text()).toBe('warranty card.png')
  })

  it('offers to try again when the picture does not come', async () => {
    const api = new AttachmentsApi()
    const view = await openPanel(api)
    api.on('GET', `/attachments/${ids.photo}`, fail(500, 'server_error'))
    await view.press('open-file')
    expect(view.dialog().get('[role="alert"]').text()).toBe('API message for server_error')
    api.on('GET', `/attachments/${ids.photo}`, { status: 200, body: { data: data.attachments[0] } })
    await view.press('viewer-retry')
    await view.dialog().get('img').trigger('error')
    expect(view.dialog().text()).toContain('We could not show the picture here.')
  })

  it('opens a PDF in a tab of its own, as a PDF whatever the server calls it', async () => {
    const tab = { opener: {}, close: vi.fn(), location: { replace: vi.fn() } }
    vi.stubGlobal('open', vi.fn(() => tab))
    const view = await openPanel()
    await view.press('open-file', 1)
    expect((created.mock.calls[0]![0] as Blob).type).toBe('application/pdf')
    expect(tab.location.replace).toHaveBeenCalledWith('blob:test/1')
    expect(tab.opener).toBeNull()
  })

  it('closes that tab again when the file cannot be had, and says why', async () => {
    const tab = { close: vi.fn(), location: { replace: vi.fn() } }
    vi.stubGlobal('open', vi.fn(() => tab))
    const api = new AttachmentsApi().on('GET', '/attachments/*', fail(403, 'forbidden'))
    const view = await openPanel(api)
    await view.press('open-file', 1)
    expect(tab.close).toHaveBeenCalled()
    expect(view.rows()[1]!.get('[role="alert"]').text()).toBe('You may not open the files of this record.')
  })

  it('saves a file with a link of that moment, under the name of its type', async () => {
    const saved: string[] = []
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
      saved.push(this.download)
    })
    const api = new AttachmentsApi(data.allKeys, [data.attachment(ids.sheet, 'page.html', { mime: 'text/plain' })])
    const view = await openPanel(api)
    await view.press('download-file')
    const [asked] = api.calls('GET', `/attachments/${ids.sheet}/download`)
    expect(asked?.query.get('signature')).not.toBe('s0')
    expect(asked?.headers).not.toHaveProperty('x-workspace-id')
    expect(saved).toEqual(['page.html.txt'])
    view.wrapper.unmount()
    expect(revoked).toHaveBeenCalledWith('blob:test/1')
  })

  it('takes a file off the list that is not there any more', async () => {
    const api = new AttachmentsApi()
    const view = await openPanel(api)
    api.files = api.files.slice(1)
    await view.press('download-file')
    expect(view.rows()).toHaveLength(4)
    expect(view.get('toasts').text()).toContain('This file is not here any more.')
  })
})

describe('deleting', () => {
  it('asks first, then takes it off the list and tells the page', async () => {
    const api = new AttachmentsApi()
    const view = await openPanel(api)
    await view.press('delete-file')
    expect(view.dialog().text()).toContain('Delete fridge receipt.jpg?')
    expect(api.calls('DELETE', `/attachments/${ids.photo}`)).toHaveLength(0)
    await view.press('confirm')
    expect(view.rows()).toHaveLength(4)
    expect(held.value).toHaveLength(4)
    expect(document.activeElement).toBe(view.get('attachments-panel').element)
  })

  it('stays open with the reason when it is refused', async () => {
    const view = await openPanel(new AttachmentsApi().on('DELETE', '/attachments/*', fail(403, 'forbidden')))
    await view.press('delete-file')
    await view.press('confirm')
    expect(view.dialog().text()).toContain('You may not change the files of this record.')
    expect(view.rows()).toHaveLength(5)
  })

  it('is content when somebody else was faster', async () => {
    const api = new AttachmentsApi()
    const view = await openPanel(api)
    api.files = api.files.slice(1)
    api.on('DELETE', '/attachments/*', fail(404, 'not_found'))
    await view.press('delete-file')
    await view.press('confirm')
    expect(view.wrapper.find('dialog[open]').exists()).toBe(false)
    expect(view.rows()).toHaveLength(4)
  })
})

describe('adding', () => {
  it('sends each file through the client of the shell, with its kind, and the end date where there is one', async () => {
    const api = new AttachmentsApi(data.allKeys, [])
    const uploads = useFakeUploads(api)
    const view = await openPanel(api)
    await view.choose(jpeg(), pdf())
    const second = view.draft('new.pdf')
    expect(second.find('input[name="expires_on"]').exists()).toBe(false)
    await second.get('select').setValue('warranty')
    expect(second.text()).toContain('Kept with the file, so you can see when it ends.')
    await second.get('input[name="expires_on"]').setValue('2028-01-31')
    expect(uploads.all).toHaveLength(0)
    await view.press('upload')
    expect(uploads.all.map((item) => item.body)).toEqual([
      { attachable_type: 'due', attachable_id: ids.due, kind: 'receipt', file: { name: 'new.jpg', type: 'image/jpeg', size: 7 } },
      { attachable_type: 'due', attachable_id: ids.due, kind: 'warranty', expires_on: '2028-01-31', file: { name: 'new.pdf', type: 'application/pdf', size: 5 } },
    ])
    expect(uploads.all[0]).toMatchObject({ url: '/api/v1/attachments', withCredentials: true, headers: { 'x-workspace-id': shell.ids.personal, 'x-xsrf-token': 'test-token', 'accept-language': 'en' } })
    expect(uploads.all[0]!.headers).not.toHaveProperty('content-type')
    expect(held.value.map((item) => item.original_name)).toEqual(['new.jpg', 'new.pdf'])
    expect(view.drafts()).toHaveLength(0)
    expect(view.get('toasts').text()).toContain('Files uploaded (2).')
  })

  it('does not send a date that no longer belongs', async () => {
    const api = new AttachmentsApi()
    const uploads = useFakeUploads(api)
    const view = await openPanel(api)
    await view.choose(jpeg())
    await view.draft('new.jpg').get('select').setValue('contract')
    await view.draft('new.jpg').get('input[name="expires_on"]').setValue('2028-01-31')
    await view.draft('new.jpg').get('select').setValue('receipt')
    await view.press('upload')
    expect(uploads.all[0]!.body).not.toHaveProperty('expires_on')
  })

  /** What the browser knows of a date field that is typed half. */
  const halfType = async (field: DOMWrapper<Element>, badInput: boolean) => {
    Object.defineProperty(field.element, 'validity', { value: { badInput }, configurable: true })
    await field.trigger('input')
  }

  it('does not take a half-typed end date for none, and sends the others', async () => {
    const api = new AttachmentsApi(data.allKeys, [])
    const uploads = useFakeUploads(api)
    const view = await openPanel(api)
    await view.choose(jpeg(), pdf())
    await view.draft('new.pdf').get('select').setValue('warranty')
    const field = () => view.draft('new.pdf').get('input[name="expires_on"]')
    await halfType(field(), true)
    await view.press('upload')
    expect(uploads.all.map((item) => item.body.kind)).toEqual(['receipt'])
    expect(view.statuses()).toEqual(['new.pdf: ready'])
    expect(view.draft('new.pdf').text()).toContain('Type the whole date, or leave it empty.')
    expect(field().attributes('aria-invalid')).toBe('true')
    expect(document.activeElement).toBe(field().element)
    await halfType(field(), false)
    expect(field().attributes('aria-invalid')).toBeUndefined()
    await field().setValue('2028-01-31')
    await view.press('upload')
    expect(uploads.all[1]!.body).toMatchObject({ kind: 'warranty', expires_on: '2028-01-31' })
  })

  it('names what cannot be sent and sends the rest', async () => {
    const api = new AttachmentsApi()
    const uploads = useFakeUploads(api)
    const view = await openPanel(api)
    const large = jpeg('large.jpg')
    Object.defineProperty(large, 'size', { value: 11 * 1024 * 1024 })
    await view.choose(new File(['x'], 'clip.mp4', { type: 'video/mp4' }), large, new File([], 'empty.pdf', { type: 'application/pdf' }), jpeg())
    expect(view.draft('clip.mp4').text()).toContain('This type of file cannot be attached.')
    expect(view.draft('large.jpg').text()).toContain('The largest size is 10 MB.')
    expect(view.draft('empty.pdf').text()).toContain('This file is empty.')
    expect(view.get('upload').text()).toBe('Upload files (1)')
    await view.press('upload')
    expect(uploads.all).toHaveLength(1)
    await view.press('remove-draft')
    expect(view.drafts()).toHaveLength(2)
  })

  it('takes files that are dropped on it', async () => {
    const view = await openPanel()
    const files = [jpeg()]
    await view.get('attachment-picker').trigger('drop', { dataTransfer: { types: ['Files'], files, items: files.map(() => ({ webkitGetAsEntry: () => ({ isDirectory: false }) })) } })
    expect(view.statuses()).toEqual(['new.jpg: ready'])
  })

  it('sends three at a time, each with its own progress', async () => {
    const api = new AttachmentsApi()
    const uploads = useFakeUploads(api, { hold: true })
    const view = await openPanel(api)
    await view.choose(jpeg('1.jpg'), jpeg('2.jpg'), jpeg('3.jpg'), jpeg('4.jpg'))
    await view.press('upload')
    expect(uploads.all).toHaveLength(3)
    expect(view.statuses().at(-1)).toBe('4.jpg: waiting')
    uploads.all[0]!.progress(0.42)
    uploads.all[1]!.progress(1)
    await settle()
    expect(view.draft('1.jpg').get('[role="progressbar"]').attributes()).toMatchObject({ 'aria-valuenow': '42', 'aria-label': 'Upload of 1.jpg' })
    expect(view.draft('2.jpg').text()).toContain('All of it is sent. Saving')
    uploads.all[1]!.answer()
    await settle()
    expect(uploads.all).toHaveLength(4)
    expect(held.value.at(-1)?.original_name).toBe('2.jpg')
  })

  it('cancels one and keeps it on the list', async () => {
    const api = new AttachmentsApi()
    const uploads = useFakeUploads(api, { hold: true })
    const view = await openPanel(api)
    await view.choose(jpeg('1.jpg'), jpeg('2.jpg'))
    await view.press('upload')
    uploads.all[0]!.progress(0.5)
    await view.press('cancel-upload')
    expect(uploads.all.map((item) => item.aborted)).toEqual([true, false])
    expect(view.statuses()).toEqual(['1.jpg: ready', '2.jpg: sending'])
    expect(api.calls('GET', `/dues/${ids.due}`)).toHaveLength(0)
  })

  it.each([
    ['the storage is full', fail(429, 'quota_exceeded', { metric: 'storage_bytes', resets_on: null }), 'The storage of your plan is full.'],
    ['there were too many', fail(429, 'rate_limited', { retry_after: 40 }), 'You uploaded many files in a short time. Try again in 40 seconds.'],
    ['the API refuses the file', fail(422, 'validation_failed', { fields: { file: ['This file is too large. The largest size is 8 MB.'] } }), 'The largest size is 8 MB.'],
    ['the record is gone', fail(422, 'validation_failed', { fields: { attachable_id: ['x'] } }), 'Files cannot be added to this record.'],
    ['the record is closed to the member', fail(403, 'forbidden'), 'You may not change the files of this record.'],
    ['the request is too large', fail(413, 'payload_too_large'), 'This file is too large.'],
    ['it could not be stored', fail(503, 'service_unavailable'), 'nothing of it was kept'],
  ])('says that %s, and tries again when asked', async (_why, answer, sentence) => {
    const api = new AttachmentsApi()
    const store = (body: Record<string, unknown> | null) => ({ status: 201, body: { data: api.store(body ?? {}) } })
    api.on('POST', '/attachments', answer)
    useFakeUploads(api)
    const view = await openPanel(api)
    await view.choose(jpeg())
    await view.press('upload')
    expect(view.draft('new.jpg').get('[role="alert"]').text()).toContain(sentence)
    api.on('POST', '/attachments', ({ body }) => store(body))
    await view.press('retry-upload')
    expect(view.drafts()).toHaveLength(0)
    expect(view.rows()).toHaveLength(6)
  })

  it('does not send the ones that wait when there were too many', async () => {
    const api = new AttachmentsApi().on('POST', '/attachments', fail(429, 'rate_limited', { retry_after: 40 }))
    const uploads = useFakeUploads(api, { hold: true })
    const view = await openPanel(api)
    await view.choose(...['1', '2', '3', '4', '5'].map((name) => jpeg(`${name}.jpg`)))
    await view.press('upload')
    uploads.all[0]!.answer()
    await settle()
    expect(uploads.all).toHaveLength(3)
    expect(view.statuses().slice(3)).toEqual(['4.jpg: failed', '5.jpg: failed'])
  })
})

describe('an answer that got lost', () => {
  async function lose(api: AttachmentsApi) {
    const uploads = useFakeUploads(api, { hold: true })
    const view = await openPanel(api)
    await view.choose(jpeg())
    await view.press('upload')
    return { uploads, view }
  }

  it('says that the file may be there and shows the files as they are now', async () => {
    const api = new AttachmentsApi()
    const { uploads, view } = await lose(api)
    api.store(uploads.all[0]!.body)
    uploads.all[0]!.lose()
    await settle()
    expect(view.draft('new.jpg').get('[role="alert"]').text()).toContain('it may have arrived')
    expect(view.names().at(-1)).toBe('new.jpg')
    expect(uploads.all).toHaveLength(1)
    await view.press('arrived')
    expect(view.drafts()).toHaveLength(0)
  })

  it('lets a person try again only after the files were loaded', async () => {
    const api = new AttachmentsApi().on('GET', `/dues/${ids.due}`, fail(500, 'server_error'))
    const { uploads, view } = await lose(api)
    uploads.all[0]!.lose()
    await settle()
    expect(view.get('retry-upload').attributes('disabled')).toBeDefined()
    api.on('GET', `/dues/${ids.due}`, { status: 200, body: { data: { attachments: api.files } } })
    await view.get('check-failed').get('button').trigger('click')
    await settle()
    expect(view.find('check-failed').exists()).toBe(false)
    uploads.hold = false
    await view.press('retry-upload')
    expect(view.rows()).toHaveLength(6)
  })

  it('is the same when it is cancelled after all of it is out', async () => {
    const api = new AttachmentsApi()
    const { uploads, view } = await lose(api)
    uploads.all[0]!.progress(1)
    await view.press('cancel-upload')
    expect(view.statuses()).toEqual(['new.jpg: unsure'])
    expect(api.calls('GET', `/dues/${ids.due}`)).toHaveLength(1)
  })

  it('is not the case when nothing was sent', async () => {
    const api = new AttachmentsApi()
    const uploads = useFakeUploads(api)
    const view = await openPanel(api)
    await view.choose(jpeg())
    // The check of who is signed in runs first after the tab was away, and gets no answer.
    window.dispatchEvent(new Event('blur'))
    const answer = globalThis.fetch
    vi.stubGlobal('fetch', () => Promise.reject(new TypeError('offline')))
    await view.press('upload')
    expect(uploads.all).toHaveLength(0)
    expect(view.statuses()).toEqual(['new.jpg: failed'])
    vi.stubGlobal('fetch', answer)
  })
})

describe('the focus', () => {
  type Panel = Awaited<ReturnType<typeof openPanel>>
  const use = async (view: Panel, testId: string) => {
    ;(view.get(testId).element as HTMLElement).focus()
    await view.press(testId)
  }

  it('goes to the panel when the files are sent, and to a file whose button went away', async () => {
    const api = new AttachmentsApi()
    const uploads = useFakeUploads(api, { hold: true })
    const view = await openPanel(api)
    await view.choose(jpeg('1.jpg'), jpeg('2.jpg'))
    await use(view, 'upload')
    expect(document.activeElement).toBe(view.get('attachments-panel').element)
    uploads.all[0]!.progress(0.5)
    await use(view, 'cancel-upload')
    expect(view.statuses()).toEqual(['1.jpg: ready', '2.jpg: sending'])
    expect(document.activeElement).toBe(view.draft('1.jpg').element)

    uploads.all[1]!.lose()
    await settle()
    await use(view, 'retry-upload')
    expect(document.activeElement).toBe(view.draft('2.jpg').element)
    // The file is there, and off the list of what is on its way.
    uploads.all[2]!.answer()
    await settle()
    expect(document.activeElement).toBe(view.get('choose-files').element)
    await use(view, 'remove-draft')
    expect(document.activeElement).toBe(view.get('choose-files').element)
  })

  it('is left alone where it is when a file changes', async () => {
    const api = new AttachmentsApi()
    const uploads = useFakeUploads(api, { hold: true })
    const view = await openPanel(api)
    await view.choose(jpeg('1.jpg'), jpeg('2.jpg'))
    await view.press('upload')
    const cancel = view.draft('2.jpg').get('[data-testid="cancel-upload"]').element as HTMLElement
    cancel.focus()
    uploads.all[0]!.answer()
    uploads.all[1]!.progress(1)
    await settle()
    expect(view.statuses()).toEqual(['2.jpg: saving'])
    expect(document.activeElement).toBe(cancel)
  })

  it('goes to the panel when a file turns out to be gone', async () => {
    const api = new AttachmentsApi()
    const view = await openPanel(api)
    api.files = api.files.slice(1)
    api.on('GET', '/attachments/*', fail(404, 'not_found'))
    await use(view, 'download-file')
    expect(view.rows()).toHaveLength(4)
    expect(document.activeElement).toBe(view.get('attachments-panel').element)
  })
})

describe('leaving', () => {
  it('gives up what is on its way and lets go of the pictures', async () => {
    const api = new AttachmentsApi()
    const uploads = useFakeUploads(api, { hold: true })
    const view = await openPanel(api)
    await view.choose(jpeg())
    await view.press('upload')
    await useRouter().push('/en/app/settings/profile')
    await settle()
    expect(uploads.all[0]!.aborted).toBe(true)
    expect(revoked).toHaveBeenCalledWith('blob:test/1')
    expect(view.get('toasts').text()).toContain('You left the page before the upload was done')
  })

  it('does the same when another workspace opens, and nothing goes into that one', async () => {
    const api = new AttachmentsApi()
    const uploads = useFakeUploads(api, { hold: true })
    const view = await openPanel(api)
    await view.choose(...['1', '2', '3', '4'].map((name) => jpeg(`${name}.jpg`)))
    await view.press('upload')
    await useWorkspaces().open(shell.ids.shop)
    await settle()
    expect(uploads.all.map((item) => item.aborted)).toEqual([true, true, true])
    expect(revoked).toHaveBeenCalledTimes(4)
  })
})

describe('a form whose record does not exist yet', () => {
  it('collects files, and sends them once there is a record', async () => {
    const api = new AttachmentsApi(data.allKeys, [])
    const uploads = useFakeUploads(api)
    const view = await openWidget(NewDue, api)
    await view.choose(pdf())
    expect((view.draft('new.pdf').get('select').element as HTMLSelectElement).value).toBe('invoice')
    expect(uploads.all).toHaveLength(0)
    await view.get('new-due').trigger('submit')
    await settle()
    expect(uploads.all[0]!.body).toMatchObject({ attachable_id: ids.due, kind: 'invoice' })
    expect(formResult).toHaveBeenCalledWith({ left: 0 })
  })

  it.each([['after', true], ['before', false]])('keeps a file whose end date is half typed, sent %s the form went away, and says so in the panel', async (_when, first) => {
    const api = new AttachmentsApi(data.allKeys, [])
    const uploads = useFakeUploads(api)
    const view = await openWidget(newDue(first), api)
    await view.choose(pdf())
    await view.draft('new.pdf').get('select').setValue('contract')
    Object.defineProperty(view.draft('new.pdf').get('input[name="expires_on"]').element, 'validity', { value: { badInput: true }, configurable: true })
    await view.get('new-due').trigger('submit')
    await settle()
    expect(uploads.all).toHaveLength(0)
    expect(formResult).toHaveBeenCalledWith({ left: 1 })
    expect(view.draft('new.pdf').text()).toContain('Type the whole date, or leave it empty.')
    await view.press('upload')
    expect(uploads.all[0]!.body).not.toHaveProperty('expires_on')
  })

  it('goes on in the panel with what did not arrive', async () => {
    const api = new AttachmentsApi(data.allKeys, [])
    const uploads = useFakeUploads(api, { hold: true })
    const view = await openWidget(NewDue, api)
    await view.choose(pdf('first.pdf'), pdf('second.pdf'))
    await view.get('new-due').trigger('submit')
    await settle()
    uploads.all[0]!.answer()
    api.store(uploads.all[1]!.body)
    uploads.all[1]!.lose()
    await settle()
    expect(formResult).toHaveBeenCalledWith({ left: 1 })
    expect(view.names()).toEqual(['first.pdf', 'second.pdf'])
    expect(view.statuses()).toEqual(['second.pdf: unsure'])
  })

  it('stops the form when the page is left', async () => {
    const api = new AttachmentsApi()
    useFakeUploads(api, { hold: true })
    const view = await openWidget(NewDue, api)
    await view.choose(pdf())
    await view.get('new-due').trigger('submit')
    await settle()
    view.wrapper.unmount()
    await settle()
    expect(formResult).toHaveBeenCalledWith('AbortError')
  })
})
