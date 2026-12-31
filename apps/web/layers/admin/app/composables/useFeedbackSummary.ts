import type { FeedbackSummary } from '#layers/admin/app/types/overview'
import type { ApiData } from '~/types/api'

// One request at a time: the navigation and the overview ask when the panel opens.
let asking: Promise<FeedbackSummary> | null = null

/**
 * How many messages from users there are, and the newest that is new: one answer for the count in the navigation and for
 * the overview. Call load() again after a message changed.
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

  return { summary, load }
}
