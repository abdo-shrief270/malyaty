import type { Announcement } from '../types/announcements'
import type { ApiData } from '~/types/api'

const ASK_AGAIN_AFTER = 60 * 60_000

interface LineState {
  shown: Announcement | null
  /** An answer that waits for the next page: null takes the line away, undefined is nothing. */
  next: Announcement | null | undefined
  askedAt: number | null
  /** Closed here, whatever an older answer says, and told to be seen. */
  closed: string[]
  told: string[]
}
const fresh = (): LineState => ({ shown: null, next: undefined, askedAt: null, closed: [], told: [] })

// Somebody has used the page that is open: clicked, typed, or begun to scroll.
let isUsed = false
export const notePageUse = (): void => void (isUsed = true)

// An answer that is later than this changes a page that somebody is reading.
const WITH_THE_PAGE = 1000
let shownAt = 0
/** The page that is open came on the screen now. */
export const notePageShown = (): void => void (shownAt = performance.now())

const isTyping = (): boolean => document.activeElement?.matches('input, textarea, select, [contenteditable]') ?? false

const isOver = (item: Announcement): boolean => item.ends_at !== null && Date.parse(item.ends_at) <= Date.now()

/**
 * The announcement at the top of the app. It is asked for once in a visit and again after an hour of use, and nothing waits for
 * it or hears when it fails. It changes the top of the page only together with the page: an answer that comes when the page is in
 * use, or was there for a second, waits for the next one, so nothing moves under a finger, an eye or what is being typed.
 */
export function useAnnouncementLine() {
  const api = useApi()
  const impersonation = useImpersonation()
  const state = useState<LineState>('announcements:line', fresh)

  /** A super-admin who acts as the user sees it, and does nothing in their name. */
  const isActing = computed(() => impersonation.state.value.active || impersonation.state.value.expired)

  function show(next: Announcement | null): void {
    state.value.next = undefined
    state.value.shown = next && (state.value.closed.includes(next.id) || isOver(next)) ? null : next
  }

  async function ask(): Promise<void> {
    const line = state.value
    if (line.askedAt !== null && Date.now() - line.askedAt < ASK_AGAIN_AFTER) return
    line.askedAt = Date.now()
    try {
      const { data } = await api.get<ApiData<Announcement | null>>('/announcements/current', { guest: true })
      // Somebody else signed in meanwhile.
      if (state.value !== line) return
      if (isUsed || isTyping() || performance.now() - shownAt > WITH_THE_PAGE) line.next = data
      else show(data)
    } catch {
      // No line is better than a message about it.
    }
  }

  /** Another page is there: nobody has touched it yet. */
  function turnPage(): void {
    isUsed = false
    notePageShown()
    if (state.value.next !== undefined) show(state.value.next)
  }

  /** It was on the screen. Counts once for a person, and once is enough to send. */
  function seen(): void {
    const line = state.value
    const id = line.shown?.id
    if (!id || isActing.value || line.told.includes(id)) return
    line.told.push(id)
    api.post(`/announcements/${id}/seen`, undefined, { guest: true }).catch((error: unknown) => {
      if (isAnswerLost(error)) line.told = line.told.filter((other) => other !== id)
    })
  }

  /** Takes the line away when its end has come. True when it did. */
  function endIfOver(): boolean {
    const item = state.value.shown
    if (!item || !isOver(item)) return false
    state.value.shown = null
    return true
  }

  async function close(): Promise<void> {
    const line = state.value
    const item = line.shown
    if (!item || isActing.value) return
    line.closed.push(item.id)
    line.shown = null
    try {
      await api.post(`/announcements/${item.id}/close`)
    } catch (error) {
      // It does not show any more: that is what was asked for.
      if (isApiError(error) && error.status === 404) return
      line.closed = line.closed.filter((id) => id !== item.id)
      if (state.value !== line || line.shown || line.next) return
      if (isTyping()) line.next = item
      else line.shown = item
    }
  }

  return {
    // Nuxt may have emptied its state.
    shown: computed(() => state.value?.shown ?? null),
    isActing,
    ask,
    turnPage,
    seen,
    endIfOver,
    close,
    forget: () => void (state.value = fresh()),
  }
}
