import type { WatchSource } from 'vue'
import type { ApiPage } from '~/types/api'

export interface CursorListOptions {
  /** Start over from the first page when one of these changes (filters). */
  watch?: WatchSource[]
}

/**
 * A cursor-paged list with "load more" (docs/03-api.md: `?cursor=&limit=`, answer `{ data, meta: { next_cursor } }`).
 * Pair it with <UiLoadMore />.
 *
 *   const list = useCursorList<Member>((cursor) => api.get('/members', { query: { cursor, limit: 25 } }))
 *   // list.items, list.pending (first page), list.error, list.hasMore, list.loadingMore, list.loadMore(), list.reload()
 */
export function useCursorList<T>(fetchPage: (cursor: string | null) => Promise<ApiPage<T>>, options: CursorListOptions = {}) {
  const items = ref<T[]>([]) as Ref<T[]>
  const nextCursor = ref<string | null>(null)
  const pending = ref(true)
  const loadingMore = ref(false)
  const error = shallowRef<unknown>(null)
  /** A failure of "load more": the rows already shown stay. */
  const moreError = shallowRef<unknown>(null)
  let latest = 0

  const hasMore = computed(() => nextCursor.value !== null)

  async function reload(): Promise<void> {
    const call = ++latest
    pending.value = true
    error.value = null
    moreError.value = null
    try {
      const page = await fetchPage(null)
      if (call !== latest) return
      items.value = page.data
      nextCursor.value = page.meta.next_cursor
    } catch (cause) {
      if (call === latest) error.value = cause
    } finally {
      if (call === latest) pending.value = false
    }
  }

  async function loadMore(): Promise<void> {
    if (!nextCursor.value || loadingMore.value || pending.value) return
    const call = latest
    loadingMore.value = true
    moreError.value = null
    try {
      const page = await fetchPage(nextCursor.value)
      if (call !== latest) return
      items.value = [...items.value, ...page.data]
      nextCursor.value = page.meta.next_cursor
    } catch (cause) {
      if (call === latest) moreError.value = cause
    } finally {
      loadingMore.value = false
    }
  }

  if (options.watch?.length) watch(options.watch, () => void reload())
  if (import.meta.client) void reload()

  return { items, pending, loadingMore, error, moreError, hasMore, reload, loadMore }
}
