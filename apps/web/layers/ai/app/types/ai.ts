import type { AdminPlanRef, AdminUserRef } from '#layers/admin/app/types/admin'

// The shapes of packages/contracts/openapi/ai.yaml.

export interface AiConsent {
  is_available: boolean
  /** Claude is stopped for everybody for now. */
  is_paused: boolean
  has_agreed: boolean
  /** To an older text, and not to the current one. Their chats are still there. */
  agreed_before: boolean
  agreed_at: string | null
  version: number
}

/** Amounts in `_micros` are millionths of a US dollar, and an estimate. */
export interface AdminAiSettings {
  is_enabled: boolean
  /** Null is no limit. */
  monthly_limit_micros: number | null
  is_paused: boolean
  paused_because: 'off' | 'limit' | null
  /** What the limit counts for the running month, when that is more than its `total.cost_micros`. */
  counted_micros: number | null
}

export type AiUse = 'receipt' | 'text' | 'voice' | 'assistant' | 'insight' | 'onboarding'
export type AiFailure = 'timeout' | 'declined' | 'too_long' | 'busy' | 'other'

export interface AdminAiDay {
  date: string
  cost_micros: number
  calls: number
}

export interface AdminAiWorkspace {
  workspace: { id: string; name: string }
  owner: AdminUserRef
  plan: AdminPlanRef | null
  calls: number
  cost_micros: number
  /** Messages that Claude answered in that month. */
  used: number
  limit: number | null
}

export interface AdminAi {
  /** As they are now, whichever month is shown. */
  settings: AdminAiSettings
  is_configured: boolean
  month: string
  total: { cost_micros: number; calls: number; messages: number; people: number; failed: number; unpriced_calls: number }
  days: AdminAiDay[]
  kinds: { kind: AiUse; cost_micros: number; calls: number }[]
  failures: { reason: AiFailure; count: number }[]
  workspaces: AdminAiWorkspace[]
}
