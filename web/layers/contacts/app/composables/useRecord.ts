/**
 * One record on its own page. Unlike useLoad(), refresh() asks again behind what is on screen, so that nothing that
 * runs in it (an upload) or is typed in it goes away.
 *
 *   const due = useRecord(async () => (await api.get<ApiData<Due>>(`/dues/${id}`)).data)
 *   // due.data, due.pending, due.error: as with useLoad()
 *   due.set(changed)        // the answer of a change
 *   await due.refresh()     // a change that got no answer: `stale` says when this got none either
 */
export function useRecord<T>(loader: () => Promise<T>) {
  const data = shallowRef<T | null>(null)
  const error = shallowRef<unknown>(null)
  const pending = ref(true)
  const stale = ref(false)
  let calls = 0
  let changes = 0

  function set(value: T): void {
    changes += 1
    data.value = value
    stale.value = false
  }

  async function load(): Promise<void> {
    const call = ++calls
    pending.value = true
    error.value = null
    try {
      const value = await loader()
      if (call === calls) set(value)
    } catch (cause) {
      if (call === calls) error.value = cause
    } finally {
      if (call === calls) pending.value = false
    }
  }

  async function refresh(): Promise<void> {
    if (!data.value) return load()
    const call = ++calls
    pending.value = false
    try {
      for (;;) {
        const before = changes
        const value = await loader()
        if (call !== calls) return
        // Something was changed meanwhile, and the answer may be of before.
        if (before !== changes) continue
        set(value)
        return
      }
    } catch (cause) {
      if (call !== calls) return
      if (isApiError(cause) && [403, 404].includes(cause.status)) {
        data.value = null
        error.value = cause
      } else stale.value = true
    }
  }

  if (import.meta.client) void load()

  return { data, error, pending, stale, set, load, refresh }
}
