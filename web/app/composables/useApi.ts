import type { ApiClient } from '~/utils/api-client'

/**
 * The API client for routes that work on the signed-in user: auth, /me, /me/workspaces, creating a workspace,
 * invitations, and the super-admin routes. Sends no workspace header.
 *
 *   const api = useApi()
 *   const { data } = await api.get<ApiData<User>>('/me')
 *
 * A failed call throws an ApiError (utils/api-client.ts); useFormSubmit() and useApiErrorMessage() turn it into
 * what a screen shows.
 */
export function useApi(): ApiClient {
  return useNuxtApp().$api
}

/**
 * The API client for tenant routes: every call carries `X-Workspace-Id` of the current workspace. Feature layers
 * use this one for their module's endpoints.
 *
 *   const api = useWorkspaceApi()
 *   const page = await api.get<ApiPage<Member>>('/members', { query: { limit: 25, filter: { status: 'active' } } })
 */
export function useWorkspaceApi(): ApiClient {
  return useNuxtApp().$workspaceApi
}
