/**
 *   lost      it may be done; the same again, as it is, is not done twice
 *   running   the first attempt is still on its way
 *   stuck     the API keeps its answer to a key, also one that says it failed: only a new key gets another answer, and
 *             that can do it twice
 */
export type Unsure = 'lost' | 'running' | 'stuck'

/** The API lets a request run for a minute (apps/api/docker/php.prod.ini). One that crashed holds its key for longer. */
const LONGEST_REQUEST = 2 * 60_000

/**
 * A POST that records money: sent with an `Idempotency-Key` that belongs to its path and body until something is
 * recorded, so that trying again after a lost answer records it once, also when something else was tried in between.
 *
 *   const sender = useOncePost()
 *   const { data } = await sender.post<ApiData<Transaction>>('/transactions', body)
 *   <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" @again="saveAsNew" />
 *
 *   unsure         something that was sent may be recorded, and what is known of it. It stays while a changed body is
 *                  tried and refused, until there is a success or the answer to the first one.
 *   isLast         that something is what was sent last, so nothing else needs to be said about the failure
 *   statusSaysIt   the record itself refuses to be posted, cancelled or deleted twice, so a new key does no harm
 */
export function useOncePost(options: { statusSaysIt?: boolean } = {}) {
  const api = useWorkspaceApi()
  const once = createOnceKey()
  /** What got no answer, by what was sent; the newest at the end. */
  const open = shallowRef<ReadonlyMap<string, { sent: unknown; unsure: Unsure }>>(new Map())
  const unsure = computed<Unsure | null>(() => [...open.value.values()].at(-1)?.unsure ?? null)
  const isLast = ref(false)
  let running: { key: string; since: number } | null = null

  function doubt(cause: unknown, key: string): Unsure | null {
    if (isApiError(cause) && cause.is('idempotency_in_progress')) {
      if (running?.key !== key) running = { key, since: Date.now() }
      return Date.now() - running.since > LONGEST_REQUEST ? 'stuck' : 'running'
    }
    if (!isAnswerLost(cause)) return null
    // 502 and 504 are of a proxy that got no answer: the request may still be running, and its key says so.
    return isApiError(cause) && cause.status >= 500 && ![502, 504].includes(cause.status) ? 'stuck' : 'lost'
  }

  async function post<T>(path: string, body?: unknown, workspaceId?: string | null): Promise<T> {
    const sent = [path, body ?? null]
    const key = once.keyFor(sent)
    isLast.value = false
    try {
      const answer = await api.post<T>(path, body, { headers: { 'Idempotency-Key': key }, workspaceId })
      once.renew()
      open.value = new Map()
      return answer
    } catch (cause) {
      const now = doubt(cause, key)
      const isFree = now === 'stuck' && !!options.statusSaysIt
      if (isFree) once.renew(sent)
      const others = [...open.value].filter(([text]) => text !== JSON.stringify(sent))
      open.value = new Map(now ? [...others, [JSON.stringify(sent), { sent, unsure: isFree ? 'lost' : now }]] : others)
      isLast.value = now !== null
      throw cause
    }
  }

  /** Somebody looked, and it is not there: what the API keeps a failure of is something new when it is sent again. */
  function renew(): void {
    const stuck = [...open.value.values()].filter((item) => item.unsure === 'stuck')
    for (const { sent } of stuck) once.renew(sent)
    open.value = new Map([...open.value].filter(([, item]) => item.unsure !== 'stuck'))
  }

  return { post, renew, unsure, isLast }
}
