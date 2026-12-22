import type { ApiData } from '~/types/api'
import type { Attachment } from '../types/attachments'
import { onRelease } from '../utils/releases'

/**
 * Opens and saves a file of a record. Each time with a link asked for at that moment: one lives five minutes and ends
 * when the member loses access. Files are fetched rather than followed, so a refusal is a sentence on the page and the
 * link does not stay in the browser's lists. Every function throws an ApiError; `404` also stands for a link that ended.
 */
export function useAttachmentFile() {
  const api = useWorkspaceApi()
  const urls = new Set<string>()
  let leaving = new AbortController()

  async function fresh(id: string): Promise<Attachment> {
    return (await api.get<ApiData<Attachment>>(`/attachments/${id}`, { signal: leaving.signal })).data
  }

  /** The file as an object URL of this type, whatever the server says it is. */
  async function fetchFile(id: string, type?: string): Promise<{ attachment: Attachment; url: string }> {
    const { signal } = leaving
    const attachment = await fresh(id)
    let content: ArrayBuffer
    try {
      const response = await fetch(attachment.download_url, { credentials: 'omit', referrerPolicy: 'no-referrer', signal })
      if (!response.ok) throw new ApiError(response.status, [403, 404].includes(response.status) ? 'not_found' : 'network_error', '')
      content = await response.arrayBuffer()
    } catch (cause) {
      if (isApiError(cause) || signal.aborted) throw cause
      throw new ApiError(0, 'network_error', '')
    }
    const url = URL.createObjectURL(new Blob([content], { type: type ?? 'application/octet-stream' }))
    urls.add(url)
    return { attachment, url }
  }

  async function download(id: string): Promise<void> {
    const { attachment, url } = await fetchFile(id)
    const link = document.createElement('a')
    link.href = url
    link.download = downloadName(attachment.original_name, attachment.mime)
    document.body.append(link)
    link.click()
    link.remove()
    // The browser reads it a moment after the click.
    window.setTimeout(() => revoke(url), 60_000)
  }

  /**
   * Shows a PDF in a tab of its own, in the browser's viewer: nothing of the file runs or is drawn inside the app. The
   * tab has to open with the click, before the file is here. A browser that opens no tab saves the file instead.
   */
  async function openPdf(id: string): Promise<void> {
    const tab = window.open('', '_blank')
    if (!tab) return download(id)
    try {
      const { url } = await fetchFile(id, 'application/pdf')
      tab.opener = null
      tab.location.replace(url)
    } catch (cause) {
      tab.close()
      throw cause
    }
  }

  function revoke(url: string): void {
    if (urls.delete(url)) URL.revokeObjectURL(url)
  }

  onRelease(() => {
    leaving.abort()
    leaving = new AbortController()
    for (const url of [...urls]) revoke(url)
  })

  return { fresh, download, openPdf }
}
