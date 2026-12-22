export interface UploadWatch {
  /** The share of the body that has left this computer, 0 to 1. */
  progress?: (share: number) => void
  /** The body starts to leave: from here on the API may have got it, whatever happens next. */
  started?: () => void
}

function headersOf(request: XMLHttpRequest): Headers {
  const headers = new Headers()
  for (const line of request.getAllResponseHeaders().split(/\r?\n/)) {
    const at = line.indexOf(':')
    if (at > 0) headers.append(line.slice(0, at).trim(), line.slice(at + 1).trim())
  }
  return headers
}

/**
 * A `fetch` for the shell's API client (createApiClients) that sends its POST with this form as the body, over
 * XMLHttpRequest: fetch() cannot tell how much of an upload is done, and the client itself only sends JSON. Everything
 * else about the call (address, headers, cookie, cancelling, reading the answer) stays the client's business.
 */
export function formFetch(form: FormData, watch: UploadWatch = {}): typeof fetch {
  return (input, init = {}) => {
    // The CSRF cookie.
    if (init.method !== 'POST') return globalThis.fetch(input, init)

    return new Promise<Response>((resolve, reject) => {
      const cancelled = () => reject(new DOMException('The upload was cancelled.', 'AbortError'))
      if (init.signal?.aborted) return cancelled()

      const request = new XMLHttpRequest()
      request.open('POST', String(input))
      request.withCredentials = init.credentials === 'include'
      // Without a Content-Type of its own: the browser adds the one with the form's boundary.
      new Headers(init.headers).forEach((value, name) => request.setRequestHeader(name, value))

      const cancel = () => request.abort()
      init.signal?.addEventListener('abort', cancel)
      request.onloadend = () => init.signal?.removeEventListener('abort', cancel)

      request.upload.onprogress = (event) => {
        if (event.lengthComputable && event.total) watch.progress?.(event.loaded / event.total)
      }
      request.upload.onload = () => watch.progress?.(1)
      request.onload = () => resolve(new Response(request.status === 204 ? null : request.responseText, { status: request.status, headers: headersOf(request) }))
      request.onerror = () => reject(new TypeError('Failed to fetch'))
      request.onabort = cancelled
      watch.started?.()
      request.send(form)
    })
  }
}
