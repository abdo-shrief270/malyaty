import type { StartedImpersonation } from '#layers/admin/app/types/admin'
import type { ApiData } from '~/types/api'

/**
 * Starts acting as a user (POST /admin/impersonations). From the answer on the browser session is theirs: another
 * CSRF token, another user, other workspaces. So the app opens with a full page load, in the language of the panel,
 * and nothing of the admin stays in memory. The shell's banner takes it from there and leads back to /admin.
 */
export function useStartImpersonation() {
  const api = useAdminApi()
  const action = useAdminAction()
  const localePath = useLocalePath()
  const leaving = ref(false)

  async function start(userId: string, reason: string, about?: string): Promise<void> {
    const { ok, value } = await action.run(() => api.post<ApiData<StartedImpersonation>>('/impersonations', { user_id: userId, reason }, { changesSession: true }), about)
    if (!ok) return
    leaving.value = true
    hardNavigate(localePath(safeRedirect(value.data.redirect_to, '/app')))
  }

  // Busy until the new page is there: the old one must not take another click.
  return { start, action, pending: computed(() => action.pending.value || leaving.value) }
}
