import type { Money } from '~/types/api'

// The shapes of packages/contracts/openapi/assistant.yaml.

export interface CardRow {
  label: string
  type: 'text' | 'money' | 'date' | 'feature'
  /** Null when something is emptied. */
  value: string | Money | null
  /** What it is until then. Null when there is nothing to compare. */
  was: string | Money | null
}

export type LinkType = 'transaction' | 'account' | 'category' | 'contact' | 'due' | 'scheduled' | 'project' | 'invoice' | 'time_entry' | 'budget' | 'goal' | 'loan' | 'shared_expense' | 'card' | 'scenario' | 'holding' | 'zakat' | 'cost_center'

export interface ActionCard {
  title: string
  icon: string
  summary: string | null
  amount: Money | null
  sign: 0 | 1
  is_danger: boolean
  /** On the button that approves it ("Send"), and of the line that stays ("Sent"). */
  button: string
  done: string
  note: string | null
  rows: CardRow[]
  link: { type: LinkType; id: string } | null
}

export interface AssistantAction {
  id: string
  status: 'proposed' | 'done' | 'dismissed' | 'failed'
  /** Goes up when the card says something else: an approval is for the one that was seen. */
  revision: number
  error: string | null
  card: ActionCard
}

export interface AssistantFigure {
  title: string
  amount: Money | null
  rows: { label: string; detail: string | null; amount: Money }[]
}

export interface AssistantMessage {
  id: string
  role: 'user' | 'assistant'
  /** Empty for a photo without words. */
  content: string
  /** Not any more when the photo is gone. */
  has_photo: boolean
  figure: AssistantFigure | null
  suggestions: string[]
  status: 'thinking' | 'done' | 'failed'
  error: 'unavailable' | 'paused' | 'refused' | 'too_long' | null
  actions: AssistantAction[]
  created_at: string
}

/** Without its messages in a list. */
export interface AssistantChat {
  id: string
  title: string
  last_message_at: string
}
export interface AssistantConversation extends AssistantChat {
  messages: AssistantMessage[]
}

/** What the member sends: words, a photo, or both. */
export interface AssistantWords {
  text: string
  photo: File | null
}

export interface InsightPoint {
  /** `watch` is something to keep an eye on. */
  tone: 'good' | 'watch' | 'plain'
  title: string
  text: string
  amount: Money | null
}

/** What Claude wrote about a month (`Y-m`). */
export interface AssistantInsight {
  month: string
  status: 'none' | 'thinking' | 'done' | 'failed'
  error: 'unavailable' | 'paused' | 'refused' | 'too_long' | null
  headline: string | null
  points: InsightPoint[]
  written_at: string | null
}

/** Why somebody reports what Claude wrote. */
export type AnswerReason = 'offensive' | 'wrong' | 'other'
