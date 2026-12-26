import type { ApiData } from '~/types/api'
import type { Attachment } from '../types/attachments'
import { formFetch, type UploadWatch } from '../utils/form-fetch'

/**
 * POST /attachments. The shell's client sends JSON and reports no progress, so this makes the same client
 * (createApiClients) with a `fetch` of its own that carries the form: the CSRF cookie, the workspace header, the check
 * of who is signed in and the error shape are the client's, as on every other call. What it is wired to is that of
 * app/plugins/api.ts; keep the two in step.
 */
export function useAttachmentRequest() {
  const nuxtApp = useNuxtApp()
  const { apiBase } = useRuntimeConfig().public
  const inApp = (action: () => unknown): void => {
    void nuxtApp.runWithContext(action)
  }

  return async function send(form: FormData, options: UploadWatch & { workspaceId: string | null; signal: AbortSignal }): Promise<Attachment> {
    const { workspace } = createApiClients({
      baseURL: apiBase,
      locale: () => nuxtApp.$i18n.locale.value,
      workspaceId: () => options.workspaceId,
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
      fetch: formFetch(form, options),
    })
    const answer = await workspace.post<ApiData<Attachment> | undefined>('/attachments', undefined, { signal: options.signal })
    if (!answer?.data) throw new ApiError(200, 'invalid_response', '')
    return answer.data
  }
}
