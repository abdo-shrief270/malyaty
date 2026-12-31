import type { Invoice } from '../types/invoicing'

/**
 * Shows the PDF of an invoice in a tab of its own, in the browser's viewer. It is fetched with the workspace header rather than
 * followed as a link. The tab has to open with the click, before the file is here; a browser that opens none saves the file.
 */
export function useInvoicePdf() {
  const { pdf } = useFileCalls()
  const toasts = useToasts()
  const describe = useApiErrorMessage()
  const stillHere = useStillHere()
  const urls = new Set<string>()
  let leaving = new AbortController()
  const isOpening = ref(false)

  async function open(invoice: Pick<Invoice, 'id' | 'number'>): Promise<void> {
    if (isOpening.value) return
    isOpening.value = true
    const tab = window.open('', '_blank')
    try {
      const url = URL.createObjectURL(await pdf(invoice.id, leaving.signal))
      urls.add(url)
      if (tab) {
        tab.opener = null
        tab.location.replace(url)
      } else save(url, `${(invoice.number ?? 'draft').replace(/[^\p{L}\p{N}._-]+/gu, '-')}.pdf`)
    } catch (cause) {
      tab?.close()
      if (stillHere()) toasts.error(describe(cause))
    } finally {
      isOpening.value = false
    }
  }

  function save(url: string, name: string): void {
    const link = document.createElement('a')
    link.href = url
    link.download = name
    document.body.append(link)
    link.click()
    link.remove()
  }

  onRelease(() => {
    leaving.abort()
    leaving = new AbortController()
    urls.forEach((url) => URL.revokeObjectURL(url))
    urls.clear()
  })

  return { open, isOpening }
}
