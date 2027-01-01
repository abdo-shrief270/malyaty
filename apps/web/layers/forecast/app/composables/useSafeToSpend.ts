import type { ApiData } from '~/types/api'
import type { SafeToSpend } from '../types/forecast'

// Only the newest request may write; counted up when everything is emptied, so that a late answer finds itself old.
let newest = 0
let inFlight: Promise<void> | null = null
let queued: Promise<void> | null = null
let readers = 0

const useSafeState = () => ({
  data: useState<SafeToSpend | null>('forecast:safe', () => null),
  error: useState<unknown>('forecast:safe-error', () => null),
})

/** What empties it, for registerStateReset() in the layer's plugin. */
export function useSafeToSpendReset(): () => void {
  const { data, error } = useSafeState()
  return () => {
    newest += 1
    inFlight = queued = null
    data.value = null
    error.value = null
  }
}

/**
 * GET /safe-to-spend for everything on a page that has it: the number at the top of the home page, the tile, the chart and
 * what is coming up ask once together. It is asked for again when a balance changes, and not kept when the last of them
 * goes away. `isWanted` is for a component that has other data without this one. It stands on the balances, so without the right
 * to see those (`canSee`) nothing is asked for.
 */
export function useSafeToSpend(isWanted: () => boolean = () => true) {
  const api = useWorkspaceApi()
  const { currentId } = useWorkspaces()
  const accounts = useAccounts()
  const { data, error } = useSafeState()
  const reset = useSafeToSpendReset()
  const { can } = useCapabilities()
  const canSee = computed(() => can('accounts.view'))
  const isNeeded = (): boolean => canSee.value && isWanted()

  function ask(): Promise<void> {
    const call = ++newest
    const request = api
      .get<ApiData<SafeToSpend>>('/safe-to-spend', { workspaceId: currentId.value })
      .then((answer) => {
        if (call !== newest) return
        data.value = answer.data
        error.value = null
      })
      .catch((cause: unknown) => {
        if (call !== newest) return
        // Numbers from before a change are wrong ones: the failure takes their place.
        data.value = null
        error.value = cause
      })
      .finally(() => {
        if (inFlight === request) inFlight = null
      })
    inFlight = request
    return request
  }

  const load = (): Promise<void> => (data.value ? Promise.resolve() : (inFlight ?? ask()))
  function retry(): Promise<void> {
    error.value = null
    return load()
  }
  /** Asks again behind what is on screen. Everybody who notices a change at the same moment makes one request. */
  function refresh(): Promise<void> {
    queued ??= nextTick().then(() => {
      queued = null
      return readers ? ask() : undefined
    })
    return queued
  }

  let isReader = false
  function read(): void {
    if (isReader || !isNeeded()) return
    isReader = true
    readers += 1
    if (!error.value) void load()
  }
  onMounted(read)
  watch(isNeeded, read)
  watch(
    () => accounts.list.value?.map((account) => `${account.id} ${account.current_balance.amount}`).join() ?? null,
    (now, before) => isReader && now !== null && before !== null && void refresh(),
  )
  onBeforeUnmount(() => {
    if (!isReader) return
    readers -= 1
    if (!readers) reset()
  })

  return { canSee, data: readonly(data) as Readonly<Ref<SafeToSpend | null>>, error, pending: computed(() => !data.value && !error.value), refresh, retry }
}
