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

export type LinkType = 'transaction' | 'account' | 'category' | 'contact' | 'due' | 'scheduled'

export interface ActionCard {
  title: string
  icon: string
  summary: string | null
  amount: Money | null
  sign: 0 | 1
  is_danger: boolean
  note: string | null
  rows: CardRow[]
  link: { type: LinkType; id: string } | null
}

export interface AssistantAction {
  id: string
  status: 'proposed' | 'done' | 'dismissed' | 'failed'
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
  content: string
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
