import type { ApiData } from '~/types/api'
import type { AppNotification, NotificationsPage } from '../types/notifications'

/** The notifications of the open workspace, the newest first, and marking them as read. */
export function useNotifications() {
  const { t } = useI18n()
  const api = useWorkspaceApi()
  const count = useNotificationCount()
  const toasts = useToasts()
  const describe = useApiErrorMessage()
  const stillHere = useStillHere()
  const { currentId } = useWorkspaces()
  const { state: support } = useImpersonation()
  const workspaceId = currentId.value

  /** How many are not read as far as this list knows. More at the bell: something came. */
  const known = ref(0)
  function tell(unread: number): void {
    known.value = unread
    count.set(unread)
  }

  async function fetchPage(cursor: string | null): Promise<NotificationsPage> {
    const page = await api.get<NotificationsPage>('/notifications', { query: { cursor, limit: 25 }, workspaceId })
    if (!cursor && stillHere()) tell(page.meta.unread)
    return page
  }
  const list = useCursorList<AppNotification>(fetchPage)

  /** Puts what came since on top, and leaves the rest as it is. */
  async function catchUp(): Promise<void> {
    if (list.pending.value) return
    const page = await fetchPage(null).catch(() => null)
    if (!page || !stillHere()) return
    const here = new Set(list.items.value.map(({ id }) => id))
    const fresh = page.data.filter(({ id }) => !here.has(id))
    // More than a page: there would be a hole.
    if (fresh.length === page.data.length && here.size) await list.reload()
    else list.items.value = [...fresh, ...list.items.value]
  }
  watch(count.unread, (unread) => {
    if (unread > known.value) void catchUp()
  })

  const reading = new Set<string>()
  /** Says nothing when it fails: it stays as it is, and what was tapped opens all the same. */
  async function read(notification: AppNotification): Promise<void> {
    if (!isUnread(notification) || reading.has(notification.id)) return
    reading.add(notification.id)
    try {
      const { data } = await count.during(() => api.post<ApiData<AppNotification>>(`/notifications/${notification.id}/read`, undefined, { workspaceId }))
      list.items.value = list.items.value.map((item) => (item.id === data.id ? data : item))
      // Also when the page has been left for what the notification is about. While support acts as the member nothing is marked.
      if (!isUnread(data) && currentId.value === workspaceId) tell(count.unread.value - 1)
    } catch {
      if (currentId.value === workspaceId) void count.ask()
    } finally {
      reading.delete(notification.id)
    }
  }

  const readingAll = ref(false)
  async function readAll(): Promise<void> {
    const seen = new Set(list.items.value.map(({ id }) => id))
    const upTo = list.items.value[0]?.id
    if (!upTo || readingAll.value) return
    readingAll.value = true
    try {
      const { data } = await count.during(() => api.post<ApiData<{ unread: number }>>('/notifications/read-all', { up_to: upTo }, { workspaceId }))
      if (!stillHere()) return
      // Support sees them as they are: the API marks nothing then.
      if (!support.value.active) {
        const now = new Date().toISOString()
        list.items.value = list.items.value.map((item) => (seen.has(item.id) && isUnread(item) ? { ...item, read_at: now } : item))
      }
      tell(data.unread)
      // What is left came after the first one here.
      if (data.unread && !support.value.active) await catchUp()
    } catch (cause) {
      if (!stillHere()) return
      toasts.error(isAnswerLost(cause) ? t('notifications.read_all_failed') : describe(cause))
      if (isAnswerLost(cause)) await startOver()
    } finally {
      readingAll.value = false
    }
  }

  /** It may have been done all the same: asks again, and keeps what is on screen when there is no answer now either. */
  async function startOver(): Promise<void> {
    const page = await fetchPage(null).catch(() => null)
    if (page && stillHere()) await list.reload()
  }

  return { ...list, unread: count.unread, read, readAll, readingAll }
}
