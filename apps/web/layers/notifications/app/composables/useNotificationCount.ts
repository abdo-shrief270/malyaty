import type { ApiData } from '~/types/api'

const EVERY = 60_000

let askedAt = 0
// Counts what is known better than an answer that was asked for before it.
let news = 0

const useUnread = () => useState<number>('notifications:unread', () => 0)

/** What empties the state, for registerStateReset() in the layer's plugin. */
export function useNotificationCountReset(): () => void {
  const unread = useUnread()
  return () => {
    askedAt = 0
    news += 1
    unread.value = 0
  }
}

/** How many are not read in the open workspace: the number at the bell, shared with the list. */
export function useNotificationCount() {
  const api = useWorkspaceApi()
  const { currentId } = useWorkspaces()
  const unread = useUnread()

  /** Something told the number. */
  function set(value: number): void {
    news += 1
    askedAt = Date.now()
    unread.value = Math.max(0, value)
  }

  /** Runs a change of what is read. An answer about the number that crosses it may be of before or after, so it does not count. */
  async function during<T>(change: () => Promise<T>): Promise<T> {
    news += 1
    try {
      return await change()
    } finally {
      news += 1
    }
  }

  /** Asks the API. Does not throw: the number stays what it was. */
  async function ask(): Promise<void> {
    const workspace = currentId.value
    if (!workspace) return
    askedAt = Date.now()
    const asOf = news
    const answer = await api.get<ApiData<{ unread: number }>>('/notifications/summary', { workspaceId: workspace }).catch(() => null)
    if (answer && asOf === news && workspace === currentId.value) unread.value = answer.data.unread
  }

  /** How long until it may be asked again: once a minute at most. */
  const wait = (): number => Math.min(EVERY, Math.max(0, askedAt + EVERY - Date.now()))

  return { unread, set, during, ask, wait }
}
