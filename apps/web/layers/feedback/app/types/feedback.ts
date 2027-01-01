import type { AdminUserRef } from '#layers/admin/app/types/admin'

// The shapes of packages/contracts/openapi/feedback.yaml. What a person typed is text: never show it as HTML, and never make
// a link of it.

export type FeedbackKind = 'bug' | 'idea' | 'other'
export type FeedbackStatus = 'new' | 'planned' | 'done' | 'declined'

/** A message as its sender sees it. */
export interface FeedbackItem {
  id: string
  kind: FeedbackKind
  title: string
  body: string | null
  status: FeedbackStatus
  is_public: boolean
  votes: number
  answer: string | null
  answered_at: string | null
  created_at: string
}

/** An idea as everybody sees it. */
export interface FeedbackIdea {
  id: string
  kind: 'idea'
  title: string
  body: string | null
  status: FeedbackStatus
  votes: number
  has_voted: boolean
  /** The person who asks sent it. */
  is_mine: boolean
}

export interface AdminFeedback {
  id: string
  kind: FeedbackKind
  title: string
  status: FeedbackStatus
  is_public: boolean
  votes: number
  /** Null when the account is gone and the public idea stayed. */
  user: AdminUserRef | null
  answered_at: string | null
  created_at: string
}

export interface AdminFeedbackDetail extends AdminFeedback {
  body: string | null
  workspace: { id: string; name: string } | null
  page: string | null
  platform: 'web' | 'android' | 'ios'
  locale: 'ar' | 'en'
  answer: string | null
  /** Whether the last answer was mailed. Null without an answer. */
  answer_emailed: boolean | null
  admin_note: string | null
}

export interface AdminFeedbackSummary {
  counts: Record<FeedbackStatus, number>
  /** New and never answered: what waits for us. */
  waiting: number
  /** The newest of those. */
  newest_new: { id: string; title: string; kind: FeedbackKind } | null
}
