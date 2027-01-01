import type { ApiData } from '~/types/api'
import type { AssistantInsight } from '../types/assistant'

/**
 * What Claude wrote about the month worth looking at, which the API chooses (GET /assistant/insights). Asking for it is a
 * message to Claude like any other, so it is only sent for a tap; then it is asked for again until it is there.
 */
export function useInsight() {
  const api = useWorkspaceApi()
  const claude = useClaude()
  const isHere = useStillHere()
  const describe = useApiErrorMessage()
  const { state: support } = useImpersonation()

  const isAsking = ref(false)
  const failure = ref<string | null>(null)
  /** The plan has no messages left this month: when they start again, or an empty text. */
  const usedUpUntil = ref<string | null>(null)
  /** Asking whether it is there failed several times. */
  const isLost = ref(false)

  const read = async (month?: string): Promise<AssistantInsight> => (await api.get<ApiData<AssistantInsight>>('/assistant/insights', { query: { month } })).data
  const insight = useRecord(async () => {
    // Support that looks at the home page may not read it: known without asking, which would tell them so at every visit.
    if (support.value.active) throw new ApiError(403, 'impersonation_forbidden', '')
    const [found] = await Promise.all([read(), claude.load()])
    return found
  })
  const isThinking = computed(() => insight.data.value?.status === 'thinking')

  let timer: ReturnType<typeof setTimeout> | undefined
  onScopeDispose(() => clearTimeout(timer))
  watch([isThinking, isLost], ([thinking, lost]) => {
    clearTimeout(timer)
    if (thinking && !lost && isHere()) wait(insight.data.value!.month, 0, 0)
  })

  function wait(month: string, asked: number, failed: number): void {
    timer = setTimeout(async () => {
      const next = await read(month).catch(() => null)
      if (!isHere()) return
      if (next) insight.set(next)
      // Stopped for everybody before it could be written.
      if (next?.error === 'paused') void claude.load(true)
      if (next && next.status !== 'thinking') return
      const misses = next ? 0 : failed + 1
      if (misses >= 4 || asked >= MOST_QUESTIONS) isLost.value = true
      else wait(month, asked + 1, misses)
    }, waitBeforeAsking(asked))
  }

  async function ask(): Promise<void> {
    const month = insight.data.value?.month
    if (!month || isAsking.value) return
    isAsking.value = true
    failure.value = null
    isLost.value = false
    try {
      const { data } = await api.post<ApiData<AssistantInsight>>('/assistant/insights', { month })
      if (isHere()) insight.set(data)
    } catch (cause) {
      if (!isHere()) return
      if (isApiError(cause) && cause.code === 'ai_consent_required') claude.forget()
      else if (isApiError(cause) && cause.code === 'ai_paused') claude.pause()
      else if (isApiError(cause) && cause.code === 'quota_exceeded') usedUpUntil.value = String(cause.details.resets_on ?? '')
      else failure.value = describe(cause)
    } finally {
      isAsking.value = false
    }
  }

  return { insight, isThinking, isAsking, failure, usedUpUntil, isLost, ask, lookAgain: () => (isLost.value = false) }
}
