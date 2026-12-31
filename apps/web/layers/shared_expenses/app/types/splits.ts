import type { ContactSummary } from '#layers/contacts/app/types/contacts'
import type { Money } from '~/types/api'

// Shapes of /packages/contracts/openapi/shared_expenses.yaml.

export type SplitMethod = 'equal' | 'exact' | 'percent'

/** What one of the others owes of it. */
export interface ShareDue {
  id: string
  status: 'open' | 'partial' | 'settled'
  settled: Money
  /** In payments that are drafts or wait for an approval. */
  waiting: Money
  remaining: Money
  is_overdue: boolean
}

export interface Share {
  /** Null for the own part. */
  contact: ContactSummary | null
  amount: Money
  /** `33.33`, when it is split by percent. */
  percent: string | null
  due: ShareDue | null
}

export interface SharedExpense {
  id: string
  title: string
  group_label: string | null
  split_method: SplitMethod
  /** Of the own part. */
  category: { id: string; name: string; icon: string | null; color: string | null } | null
  due_on: string | null
  total: Money
  /** What counts as spending. */
  own_part: Money
  others_part: Money
  still_owed: Money
  status: 'open' | 'settled'
  transaction: { id: string; account: { id: string; name: string; type: string }; occurred_on: string; description: string | null }
  shares: Share[]
  created_at: string
  can: { update: boolean; delete: boolean; cancel_transaction: boolean }
}

export interface ShareInput {
  /** Null for the own part. */
  contact_id: string | null
  amount?: Money
  percent?: string
}

/** The body of PATCH /shared-expenses/{id}; the method and the shares come together. */
export interface SplitChanges {
  title?: string
  category_id?: string | null
  split_method?: SplitMethod
  shares?: ShareInput[]
}

/** The body of POST /shared-expenses: of an expense that is recorded, or of a new one. */
export interface SplitInput extends SplitChanges {
  title: string
  split_method: SplitMethod
  shares: ShareInput[]
  transaction_id?: string
  account_id?: string
  amount?: Money
  occurred_on?: string
  fx_typed?: { rate: string; per: string }
}
