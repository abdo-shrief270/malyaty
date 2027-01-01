import type { ApiData } from '~/types/api'
import type { InvoiceSettings } from '../types/invoicing'

/**
 * The calls about invoices that are not JSON: the PDF, and the logo. And any other file that needs the header of the workspace. The shell's client only speaks JSON, so this makes
 * the same client (createApiClients) with a `fetch` of its own. Everything else about the call is the client's business: the
 * workspace header, the CSRF cookie, the check of who is signed in, the shape of errors. What it is wired to is that of
 * app/plugins/api.ts; keep the two in step (as useAttachmentRequest() does).
 */
export function useFileCalls() {
  const nuxtApp = useNuxtApp()
  const { apiBase } = useRuntimeConfig().public
  const { currentId } = useWorkspaces()
  const inApp = (action: () => unknown): void => void nuxtApp.runWithContext(action)

  const clientWith = (fetch: typeof globalThis.fetch) =>
    createApiClients({
      baseURL: apiBase,
      locale: () => nuxtApp.$i18n.locale.value,
      workspaceId: () => currentId.value,
      beforeWrite: (call) => nuxtApp.runWithContext(() => useIdentity().beforeWrite(call)),
      events: {
        response: (response, request) => inApp(() => useImpersonation().observe(response, request.changesSession)),
        unauthenticated: (error) => inApp(() => useSession().expire(error)),
        moduleDisabled: () => inApp(() => useCapabilities().refresh()),
        error: (error) => {
          if (error.code === 'impersonation_forbidden') inApp(() => useImpersonation().refused())
          if (error.code === 'workspace_forbidden') inApp(() => useWorkspaces().recheck())
        },
      },
      fetch,
    }).workspace

  /** Any file of the workspace. Whatever the server says it is, it is shown or saved as this type and as nothing else. */
  async function file(path: string, type: string, signal?: AbortSignal): Promise<Blob> {
    let content: ArrayBuffer | null = null
    const client = clientWith(async (input, init) => {
      const response = await globalThis.fetch(input, init)
      if (!response.ok) return response
      content = await response.arrayBuffer()
      return new Response(null, { status: 204, headers: response.headers })
    })
    await client.get(path, { signal })
    if (!content) throw new ApiError(200, 'invalid_response', '')
    return new Blob([content], { type })
  }

  const pdf = (id: string, signal?: AbortSignal): Promise<Blob> => file(`/invoices/${id}/pdf`, 'application/pdf', signal)

  async function putLogo(file: File): Promise<InvoiceSettings> {
    const form = new FormData()
    form.append('file', file)
    const client = clientWith((input, init) => globalThis.fetch(input, init?.method === 'PUT' ? { ...init, body: form } : init))
    return (await client.put<ApiData<InvoiceSettings>>('/invoice-settings/logo')).data
  }

  return { file, pdf, putLogo }
}
