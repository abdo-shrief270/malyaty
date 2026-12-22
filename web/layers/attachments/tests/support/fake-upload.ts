import { vi } from 'vitest'
import type { FakeApi } from '../../../../tests/support/fake-api'

/** One upload on its way: answered at once, or step by step when the test holds it. */
export class FakeUpload {
  static all: FakeUpload[] = []
  static api: FakeApi
  static hold = false

  url = ''
  method = ''
  headers: Record<string, string> = {}
  withCredentials = false
  status = 0
  responseText = ''
  body: Record<string, unknown> = {}
  aborted = false
  upload: { onprogress?: (event: { lengthComputable: boolean; loaded: number; total: number }) => void; onload?: () => void } = {}
  onload?: () => void
  onerror?: () => void
  onabort?: () => void
  onloadend?: () => void
  private answered: Record<string, string> = {}

  open(method: string, url: string): void {
    this.method = method
    this.url = url
  }

  setRequestHeader(name: string, value: string): void {
    this.headers[name.toLowerCase()] = value
  }

  getAllResponseHeaders(): string {
    return Object.entries(this.answered).map(([name, value]) => `${name}: ${value}\r\n`).join('')
  }

  send(form: FormData): void {
    form.forEach((value, name) => (this.body[name] = value instanceof File ? { name: value.name, type: value.type, size: value.size } : value))
    FakeUpload.all.push(this)
    if (!FakeUpload.hold) queueMicrotask(() => this.answer())
  }

  progress(share: number): void {
    this.upload.onprogress?.({ lengthComputable: true, loaded: share * 1000, total: 1000 })
    if (share === 1) this.upload.onload?.()
  }

  answer(): void {
    if (this.aborted) return
    const { status, body, headers } = FakeUpload.api.handle(this.method, this.url, this.headers, JSON.stringify(this.body))
    this.status = status
    this.responseText = typeof body === 'string' ? body : JSON.stringify(body)
    this.answered = headers
    this.onload?.()
    this.onloadend?.()
  }

  /** The line went dead. */
  lose(): void {
    this.onerror?.()
    this.onloadend?.()
  }

  abort(): void {
    this.aborted = true
    this.onabort?.()
    this.onloadend?.()
  }
}

/** Puts the API behind XMLHttpRequest too. Call before opening the page; ends with the test (isolateTests()). */
export function useFakeUploads(api: FakeApi, options: { hold?: boolean } = {}): typeof FakeUpload {
  FakeUpload.api = api
  FakeUpload.all = []
  FakeUpload.hold = options.hold ?? false
  vi.stubGlobal('XMLHttpRequest', FakeUpload)
  return FakeUpload
}
