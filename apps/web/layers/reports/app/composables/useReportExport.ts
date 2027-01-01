import type { ApiData } from '~/types/api'
import type { CustomQuestion, ReportExport, ReportFileFormat } from '../types/reports'

export const reportFileTypes: Record<ReportFileFormat, string> = {
  pdf: 'application/pdf',
  xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  csv: 'text/csv',
}
/** Seconds between the questions whether a file is ready; the last one stays. */
const waits = [0.7, 1, 1.5, 2, 3]

/**
 * Saves a report as a file (POST /reports/export). The API makes it in the background, so it is asked for, waited for and then
 * saved, while the page goes on. Leaving the page gives it up. Each format by itself: a second one need not wait for the first.
 */
export function useReportExport() {
  const api = useWorkspaceApi()
  const { file } = useFileCalls()
  const { t } = useI18n()
  const describe = useApiErrorMessage()
  const urls = new Set<string>()
  let leaving = new AbortController()

  const making = ref<ReportFileFormat[]>([])
  const saved = ref<string | null>(null)
  const problem = ref<string | null>(null)

  async function save(format: ReportFileFormat, question: CustomQuestion): Promise<void> {
    if (making.value.includes(format)) return
    const { signal } = leaving
    making.value = [...making.value, format]
    saved.value = problem.value = null
    try {
      const made = await ready((await api.post<ApiData<ReportExport>>('/reports/export', { report: 'custom', format, ...question }, { signal })).data, signal)
      download(await file(`/exports/${made.id}/download`, reportFileTypes[format], signal), made.file_name)
      saved.value = made.file_name
    } catch (cause) {
      if (!signal.aborted) problem.value = isApiError(cause) ? sentence(cause) : t('reports.make.file.failed')
    } finally {
      if (!signal.aborted) making.value = making.value.filter((item) => item !== format)
    }
  }

  function sentence(cause: ApiError): string {
    return cause.is('rate_limited') ? t('reports.make.file.too_many') : cause.is('forbidden', 'not_found', 'export_not_ready') ? t('reports.make.file.gone') : describe(cause)
  }

  /** Until it is ready. One answer that is lost on the way is asked for again; three in a row are not. */
  async function ready(asked: ReportExport, signal: AbortSignal): Promise<ReportExport> {
    let [now, lost] = [asked, 0]
    for (let turn = 0; now.status === 'queued'; turn++) {
      await new Promise((resolve) => window.setTimeout(resolve, waits[Math.min(turn, waits.length - 1)]! * 1000))
      signal.throwIfAborted()
      try {
        now = (await api.get<ApiData<ReportExport>>(`/exports/${now.id}`, { signal })).data
        lost = 0
      } catch (cause) {
        if (signal.aborted || !isAnswerLost(cause) || ++lost === 3) throw cause
      }
    }
    if (now.status === 'failed') throw new Error('The file could not be made.')
    return now
  }

  function download(content: Blob, name: string): void {
    const url = URL.createObjectURL(content)
    urls.add(url)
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
    making.value = []
    saved.value = problem.value = null
    urls.forEach((url) => URL.revokeObjectURL(url))
    urls.clear()
  })

  return { save, making, saved, problem }
}
