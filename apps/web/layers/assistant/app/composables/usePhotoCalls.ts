import type { ApiData } from '~/types/api'
import type { AssistantConversation } from '../types/assistant'

/**
 * The two calls of the chat that are not JSON: a message with its photo, and the photo of a message. The shell's client only
 * speaks JSON, so this makes the same client (createApiClients) with a `fetch` of its own. Everything else about the call is
 * the client's business. What it is wired to is that of app/plugins/api.ts; keep the two in step (as useFileCalls() and
 * useAttachmentRequest() do).
 */
export function usePhotoCalls() {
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

  async function send(path: string, text: string, photo: File, headers: Record<string, string>): Promise<ApiData<AssistantConversation>> {
    const form = new FormData()
    if (text) form.append('text', text)
    form.append('photo', photo)
    const client = clientWith((input, init) => globalThis.fetch(input, init?.method === 'POST' ? { ...init, body: form } : init))
    return client.post<ApiData<AssistantConversation>>(path, undefined, { headers })
  }

  async function load(messageId: string): Promise<File> {
    let content: ArrayBuffer | null = null
    const client = clientWith(async (input, init) => {
      const response = await globalThis.fetch(input, init)
      if (!response.ok) return response
      content = await response.arrayBuffer()
      return new Response(null, { status: 204, headers: response.headers })
    })
    await client.get(`/assistant/messages/${messageId}/photo`)
    if (!content) throw new ApiError(200, 'invalid_response', '')
    // Whatever the server says it is, it is a picture and nothing else; the browser finds out which kind by itself.
    return new File([content], 'photo.jpg', { type: 'image/jpeg' })
  }

  return { send, load }
}
