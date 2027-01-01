import type { Money } from '~/types/api'
import type { AccountType } from '#layers/accounts/app/types/accounts'
import type { Attachment } from '#layers/attachments/app/types/attachments'
import type { CategoryKind, TagSummary } from '#layers/categories/app/types/categories'
import type { ContactSummary } from '#layers/contacts/app/types/contacts'

// Shapes of /packages/contracts/openapi/transactions.yaml. Keep them in step with the contract (tests/contract.test.ts).

export type TransactionType = CategoryKind | 'transfer'
export type TransactionStatus = 'draft' | 'pending' | 'posted' | 'void'
export type TransactionSource = 'manual' | 'template' | 'scheduled' | 'import' | 'webhook' | 'ai_receipt' | 'ai_text' | 'ai_voice' | 'api'

/** A rate somebody typed: one unit of `per` costs `rate` of the other currency. */
export interface TypedRate {
  rate: string
  per: string
}

export interface TransactionLine {
  id: string
  category: { id: string; name: string; icon: string | null; color: string | null } | null
  amount: Money
  base_amount: Money | null
  project_id: string | null
  department_id: string | null
  cost_center_id: string | null
  note: string | null
}

export interface TransactionAccount {
  id: string
  name: string
  type: AccountType
}

/** The other side of a transfer. Hidden when it is in another member's private account: the rest is null then. */
export interface TransactionCounterpart {
  is_hidden: boolean
  transaction_id: string | null
  account: TransactionAccount | null
  amount: Money | null
}

export interface Transaction {
  id: string
  type: TransactionType
  direction: 'in' | 'out'
  status: TransactionStatus
  account: TransactionAccount
  /** Always above zero. */
  amount: Money
  fx_rate: string | null
  fx_typed: TypedRate | null
  /** Null when it would say what a hidden side is. */
  base_amount: Money | null
  occurred_on: string
  description: string | null
  contact: ContactSummary | null
  branch_id: string | null
  lines: TransactionLine[]
  tags: TagSummary[]
  attachments: Attachment[]
  counterpart: TransactionCounterpart | null
  source: TransactionSource
  visibility: 'workspace' | 'private'
  owner_user_id: string | null
  created_by: { id: string; name: string } | null
  voided_at: string | null
  void_reason: string | null
  in_use_by: { module: string; message: string } | null
  can: { update: boolean; post: boolean; submit: boolean; void: boolean; delete: boolean }
  created_at: string
  updated_at: string
}

/** In the base currency: what is recorded of everything that matches, without transfers. */
export interface TransactionTotals {
  income: Money
  expense: Money
  net: Money
}

export interface TransactionPage {
  data: Transaction[]
  meta: { next_cursor: string | null; totals: TransactionTotals }
}

export interface EntryLineInput {
  id?: string
  category_id?: string | null
  amount?: Money
  note?: string | null
  /** Left out, it stays as it is. */
  project_id?: string | null
  department_id?: string | null
  cost_center_id?: string | null
}

/** The fields of createTransaction and createTransfer together; a request has those of its type. */
export interface EntryInput {
  type?: TransactionType
  account_id?: string
  from_account_id?: string
  to_account_id?: string
  amount?: Money
  received?: Money
  occurred_on?: string
  description?: string | null
  contact_id?: string | null
  branch_id?: string | null
  tag_ids?: string[]
  lines?: EntryLineInput[]
  fx_typed?: TypedRate | null
  status?: Exclude<TransactionStatus, 'void'>
}

export type BulkAction = 'set_category' | 'set_contact' | 'add_tags' | 'remove_tags' | 'post' | 'void' | 'delete'

export interface BulkInput {
  ids: string[]
  action: BulkAction
  category_id?: string | null
  contact_id?: string | null
  tag_ids?: string[]
  reason?: string
}

export type TemplatePayload = Pick<EntryInput, 'account_id' | 'from_account_id' | 'to_account_id' | 'amount' | 'received' | 'description' | 'contact_id' | 'branch_id' | 'tag_ids' | 'lines'> & { type: TransactionType }

export interface TransactionTemplate {
  id: string
  name: string
  is_shared: boolean
  is_favorite: boolean
  sort: number
  payload: TemplatePayload
  can: { update: boolean; share: boolean; delete: boolean }
  created_at: string
}

export interface TemplateInput {
  name: string
  is_shared: boolean
  is_favorite: boolean
  payload: TemplatePayload
}
