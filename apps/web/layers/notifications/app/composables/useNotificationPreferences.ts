import type { ApiData } from '~/types/api'
import type { NotificationPreferences, PreferencesChange } from '../types/notifications'

/**
 * What the member is told about in the open workspace. A change shows at once and is sent at once, one after the other, so that
 * the last one wins at the API too. On screen is what the API last said, with the changes that are still on their way over it:
 * an answer to one never takes another one back, and a refused one goes back alone.
 */
export function useNotificationPreferences() {
  const { t } = useI18n()
  const api = useWorkspaceApi()
  const { currentId } = useWorkspaces()
  const toasts = useToasts()
  const describe = useApiErrorMessage()

  const waiting = shallowRef<PreferencesChange[]>([])
  const load = useLoad(async () => {
    const workspaceId = currentId.value
    return workspaceId ? (await api.get<ApiData<NotificationPreferences>>('/notification-preferences', { workspaceId })).data : null
  })
  // The page is about the user, so it stays when another workspace opens. What was changed in the one before is still sent there.
  watch(currentId, () => {
    waiting.value = []
    load.data.value = null
    void load.reload()
  })

  const shown = computed(() => load.data.value && waiting.value.reduce(withChange, load.data.value))

  let line: Promise<void> = Promise.resolve()
  function change(next: PreferencesChange): Promise<void> {
    const workspaceId = currentId.value
    waiting.value = [...waiting.value, next]
    line = line.then(async () => {
      let answer: NotificationPreferences | null = null
      let failure: unknown = null
      try {
        answer = (await api.put<ApiData<NotificationPreferences>>('/notification-preferences', next, { workspaceId })).data
      } catch (cause) {
        failure = cause
        // That support may not do it is said by the shell.
        if (!isApiError(cause) || cause.code !== 'impersonation_forbidden') toasts.error(isAnswerLost(cause) ? t('notifications.preferences.unsure') : describe(cause))
      }
      if (currentId.value !== workspaceId) return
      if (answer) load.data.value = answer
      // It may have been saved all the same.
      else if (isAnswerLost(failure)) {
        const now = await api.get<ApiData<NotificationPreferences>>('/notification-preferences', { workspaceId }).catch(() => null)
        if (currentId.value !== workspaceId) return
        if (now) load.data.value = now.data
      }
      waiting.value = waiting.value.filter((item) => item !== next)
    })
    return line
  }

  return { ...load, shown, change }
}
