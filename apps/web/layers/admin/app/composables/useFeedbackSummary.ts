import type { FeedbackSummary } from '#layers/admin/app/types/overview'
import type { ApiData } from '~/types/api'

// One request at a time: the navigation and the overview ask when the panel opens.
let asking: Promise<FeedbackSummary> | null = null

/**
 * How many messages from users there are, how many wait for us, and the newest of those: one answer for the count in the navigation and for
 * the overview. Call refresh() after a message changed.
 */
export function useFeedbackSummary() {
  const api = useAdminApi()
  const summary = useState<FeedbackSummary | null>('admin:feedback-summary', () => null)

  function load(): Promise<FeedbackSummary> {
    asking ??= api
      .get<ApiData<FeedbackSummary>>('/feedback/summary')
      .then(({ data }) => (summary.value = data))
      .finally(() => {
        asking = null
      })
    return asking
  }

  /** load() for an answer of now: one that is on its way may be of before the change. */
  async function refresh(): Promise<void> {
    await asking?.catch(() => undefined)
    // The number stays as it was without an answer.
    await load().catch(() => undefined)
  }

  return { summary, load, refresh }
}
