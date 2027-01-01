// What the start page asks of other modules, only the parts it reads. The whole shapes are in their contracts
// (/packages/contracts/openapi/feedback.yaml, operations.yaml and ai.yaml) and in the layers that have their pages.

/** GET /admin/feedback/summary */
export interface FeedbackSummary {
  counts: { new: number; planned: number; done: number; declined: number }
  /** New and never answered: what waits for us. */
  waiting: number
  /** The newest of those. */
  newest_new: { id: string; title: string; kind: 'bug' | 'idea' | 'other' } | null
}

/** GET /admin/system/failed-tasks?limit=1 */
export interface FailedTasks {
  data: { failed_at: string }[]
  meta: { total: number }
}

/** GET /admin/workspaces/near-limit */
export interface NearLimit {
  workspaces: number
  metrics: { metric: string; workspaces: number }[]
}

/** GET /admin/ai */
export interface ClaudeNow {
  settings: { is_enabled: boolean; monthly_limit_micros: number | null; is_paused: boolean; paused_because: 'off' | 'limit' | null; /** What the limit counts, when it is more than the total. */ counted_micros: number | null }
  total: { cost_micros: number }
}

/** GET /admin/users/{id}/ai */
export interface UserClaude {
  calls: number
  cost_micros: number
}
