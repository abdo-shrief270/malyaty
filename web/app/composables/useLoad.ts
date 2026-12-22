import type { WatchSource } from 'vue'

export interface LoadOptions {
  /** Load again when one of these changes (a filter, a route parameter). */
  watch?: WatchSource[]
  /** Set to false to load only when reload() is called. */
  immediate?: boolean
}

/**
 * Loads something for a screen and tracks the three states every screen must handle: loading, error, and the
 * data (which the screen checks for "empty"). The latest call wins, so a slow answer never overwrites a newer
 * one.
 *
 *   const members = useLoad(() => api.get<ApiPage<Member>>('/members'))
 *   // members.pending, members.error, members.data, members.reload()
 */
export function useLoad<T>(loader: () => Promise<T>, options: LoadOptions = {}) {
  const data = shallowRef<T | null>(null)
  const error = shallowRef<unknown>(null)
  const pending = ref(options.immediate !== false)
  let latest = 0

  async function reload(): Promise<void> {
    const call = ++latest
    pending.value = true
    error.value = null
    try {
      const result = await loader()
      if (call === latest) data.value = result
    } catch (cause) {
      if (call === latest) error.value = cause
    } finally {
      if (call === latest) pending.value = false
    }
  }

  if (options.watch?.length) watch(options.watch, () => void reload())
  // The signed-in areas render in the browser only; on the server there is no session to load with.
  if (import.meta.client && options.immediate !== false) void reload()

  return { data, error, pending, reload }
}
