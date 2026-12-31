// What the start page asks of other modules, only the parts it reads. The whole shapes are in their contracts
// (/packages/contracts/openapi/feedback.yaml and ai.yaml) and in the layers that have their pages.

/** GET /admin/feedback/summary */
export interface FeedbackSummary {
  counts: { new: number; planned: number; done: number; declined: number }
  newest_new: { id: string; title: string; kind: 'bug' | 'idea' | 'other' } | null
}

/** GET /admin/ai */
export interface ClaudeNow {
  settings: { is_enabled: boolean; monthly_limit_micros: number | null; is_paused: boolean; paused_because: 'off' | 'limit' | null }
  total: { cost_micros: number }
}

/** GET /admin/users/{id}/ai */
export interface UserClaude {
  calls: number
  cost_micros: number
}
