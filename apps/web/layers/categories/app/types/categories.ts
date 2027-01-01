// Shapes of /packages/contracts/openapi/categories.yaml. Keep them in step with the contract (tests/contract.test.ts).

export type CategoryKind = 'income' | 'expense'
export type BudgetGroup = 'needs' | 'wants' | 'savings'

export interface Category {
  id: string
  parent_id: string | null
  kind: CategoryKind
  name: string
  /** A Lucide name; <CategoryIcon> shows a neutral icon for null and for a name this client does not know. */
  icon: string | null
  /** `#RRGGBB`, for icon tints and small dots only. */
  color: string | null
  budget_group: BudgetGroup | null
  /** Set on the categories the app itself records in. */
  system_key: string | null
  /** False where money only changes hands (lent, paid back): neither income nor spending, and no choice in a picker. */
  is_counted: boolean
  is_archived: boolean
  sort: number
  can: { update: boolean; archive: boolean; delete: boolean }
  created_at: string
}

export interface CategoryInput {
  name: string
  kind: CategoryKind
  parent_id: string | null
  icon: string | null
  color: string | null
  budget_group: BudgetGroup | null
}

/** A tag as other records carry it. */
export interface TagSummary {
  id: string
  name: string
}

export interface Tag extends TagSummary {
  can: { update: boolean; delete: boolean }
  created_at: string
}
