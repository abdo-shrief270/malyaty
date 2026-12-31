import type { Attachment, AttachmentKind, AttachmentMime } from '#layers/attachments/app/types/attachments'
import * as shell from '../../../../tests/fixtures/data'
import { FakeApi, fail, noContent, ok } from '../../../../tests/support/fake-api'
import * as data from '../fixtures/attachments'

/** The routes of /packages/contracts/openapi/attachments.yaml over the files of one due, and that due itself. */
export class AttachmentsApi extends FakeApi {
  files: Attachment[]
  /** The `can` of the due. */
  can = { update: true, cancel: true, delete: true }
  private count = 100

  constructor(keys: string[] = data.allKeys, files: Attachment[] = data.attachments) {
    super()
    this.files = files
    for (const workspace of [shell.ids.personal, shell.ids.shop]) {
      const before = this.capabilities[workspace]!
      this.capabilities[workspace] = { ...before, permissions: [...before.permissions, ...keys] }
    }
    const fresh = (file: Attachment): Attachment => ({ ...file, download_url: data.link(file.id, ++this.count) })
    this.on('GET', `/dues/${data.ids.due}`, () => ok({ data: { id: data.ids.due, can: this.can, attachments: this.files.map(fresh) } }))
    this.on('GET', '/attachments/*', (_request, [id]) => {
      const file = this.files.find((item) => item.id === id)
      return file ? ok({ data: fresh(file) }) : fail(404, 'not_found')
    })
    this.on('GET', '/attachments/*/download', (_request, [id]) => (this.files.some((item) => item.id === id) ? ok('the file itself') : fail(404, 'not_found')))
    this.on('DELETE', '/attachments/*', (_request, [id]) => {
      this.files = this.files.filter((item) => item.id !== id)
      return noContent()
    })
    this.on('POST', '/attachments', ({ body }) => ({ status: 201, body: { data: this.store(body ?? {}) } }))
  }

  /** What the API does with a form that got through. */
  store(body: Record<string, unknown>): Attachment {
    const file = body.file as { name: string; type: string; size: number }
    const id = `01jnew${String(++this.count).padStart(20, '0')}`
    const stored = data.attachment(id, file.name, { kind: body.kind as AttachmentKind, mime: file.type as AttachmentMime, size: file.size, expires_on: (body.expires_on as string | undefined) ?? null })
    this.files = [...this.files, stored]
    return stored
  }
}
