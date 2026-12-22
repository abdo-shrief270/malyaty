import type { ApiClient } from '~/utils/api-client'

/**
 * The API client of the panel: paths are relative to `/admin`, no workspace header is sent, and an answer that
 * refuses the panel itself closes it (useAdminAccess()).
 *
 *   const api = useAdminApi()
 *   const { data } = await api.get<ApiData<AdminUserDetail>>(`/users/${id}`)
 *
 * Calls that change something go through useAdminAction(), which adds the second factor.
 */
export function useAdminApi(): ApiClient {
  const api = useApi()
  const access = useAdminAccess()

  const watched = async <T>(call: Promise<T>): Promise<T> => {
    try {
      return await call
    } catch (error) {
      access.refuse(error)
      throw error
    }
  }
  const at = (path: string): string => `/admin${path}`

  return {
    request: (path, options) => watched(api.request(at(path), options)),
    get: (path, options) => watched(api.get(at(path), options)),
    post: (path, body, options) => watched(api.post(at(path), body, options)),
    put: (path, body, options) => watched(api.put(at(path), body, options)),
    patch: (path, body, options) => watched(api.patch(at(path), body, options)),
    delete: (path, options) => watched(api.delete(at(path), options)),
  }
}
