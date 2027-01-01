// The shapes of /packages/contracts/openapi/departments.yaml.
import type { Money } from '~/types/api'

export interface Department {
  id: string
  /** What it is a part of. */
  parent_id: string | null
  name: string
  is_archived: boolean
  /** Archiving takes its parts along, so that needs the right to change each of them. */
  can: { update: boolean; archive: boolean; delete: boolean }
  created_at: string
}

export interface DepartmentInput {
  name: string
  parent_id: string | null
}

export interface DepartmentsSummary {
  period: { from: string; to: string }
  /** The largest first, each with its parts behind it. `amount` is with its parts. */
  departments: { department: Department; own_amount: Money; amount: Money }[]
  without: Money
  /** Every line once. */
  total: Money
}
