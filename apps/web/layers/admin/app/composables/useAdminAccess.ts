import type { AdminSession } from '#layers/admin/app/types/admin'
import type { ApiData } from '~/types/api'

export type AdminAccessStatus = 'loading' | 'ready' | 'forbidden' | 'two_factor_setup' | 'impersonating' | 'error'

interface AdminAccessState {
  status: AdminAccessStatus
  session: AdminSession | null
  error: unknown
}

// What each refusal of the panel means for the screen (packages/contracts/openapi/admin.yaml, `AdminForbidden`).
const refusals: Record<string, AdminAccessStatus> = {
  admin_forbidden: 'forbidden',
  admin_two_factor_setup_required: 'two_factor_setup',
  impersonation_forbidden: 'impersonating',
}

let latest = 0

/**
 * Whether this session may use the panel. Only the API knows (GET /admin/session): the layout asks each time the
 * panel opens and renders no page before the answer, so nobody else ever sees a part of it. A refusal of any later
 * call (the super-admin was revoked meanwhile) closes the panel the same way, through useAdminApi().
 */
export function useAdminAccess() {
  const api = useApi()
  const state = useState<AdminAccessState>('admin:access', () => ({ status: 'loading', session: null, error: null }))

  /** Closes the panel when the error is a refusal of the panel itself. Answers whether it was. */
  function refuse(error: unknown): boolean {
    const status = isApiError(error) && error.status === 403 ? refusals[error.code] : undefined
    if (!status) return false
    state.value = { status, session: null, error: null }
    return true
  }

  async function load(): Promise<void> {
    const call = ++latest
    state.value = { status: 'loading', session: null, error: null }
    try {
      const { data } = await api.get<ApiData<AdminSession>>('/admin/session')
      if (call === latest) state.value = { status: 'ready', session: data, error: null }
    } catch (error) {
      if (call === latest && !refuse(error)) state.value = { status: 'error', session: null, error }
    }
  }

  return {
    status: computed(() => state.value.status),
    session: computed(() => state.value.session),
    error: computed(() => state.value.error),
    load,
    refuse,
  }
}
