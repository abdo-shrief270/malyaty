/**
 *   lost      it may be done; the same again, as it is, is not done twice
 *   running   the first attempt is still on its way
 *   stuck     the API keeps its answer to a key, also one that says it failed: only a new key gets another answer, and
 *             that can do it twice
 */
export type Unsure = 'lost' | 'running' | 'stuck'

/** The API lets a request run for a minute (api/docker/php.prod.ini). One that crashed holds its key for longer. */
const LONGEST_REQUEST = 2 * 60_000

/**
 * A POST that records money: sent with an `Idempotency-Key` that stays the same for the same path and body until there
 * is an answer, so that trying again after a lost one records it once. `unsure` says what is known after a failure.
 *
 *   const sender = useOncePost()
 *   const { data } = await sender.post<ApiData<Transaction>>('/transactions', body)
 *   <TransactionUnsure :unsure="sender.unsure.value" @again="saveAsNew" />
 *
 *   statusSaysIt   the record itself refuses to be posted, cancelled or deleted twice, so a new key does no harm
 */
export function useOncePost(options: { statusSaysIt?: boolean } = {}) {
  const api = useWorkspaceApi()
  const once = createOnceKey()
  const unsure = ref<Unsure | null>(null)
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
    const key = once.keyFor([path, body ?? null])
    unsure.value = null
    try {
      const answer = await api.post<T>(path, body, { headers: { 'Idempotency-Key': key }, workspaceId })
      once.renew()
      return answer
    } catch (cause) {
      const now = doubt(cause, key)
      if (now === 'stuck' && options.statusSaysIt) once.renew()
      unsure.value = now === 'stuck' && options.statusSaysIt ? 'lost' : now
      throw cause
    }
  }

  /** What is sent next is something new, also when it says the same. */
  function renew(): void {
    once.renew()
    unsure.value = null
  }

  return { post, renew, unsure }
}
