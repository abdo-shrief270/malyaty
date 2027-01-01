// The shapes of /packages/contracts/openapi/branches.yaml.
import type { Money } from '~/types/api'

export interface Branch {
  id: string
  name: string
  code: string | null
  is_archived: boolean
  /** Those the member sees, archived ones too. */
  accounts: { id: string; name: string; is_archived: boolean }[]
  can: { update: boolean; delete: boolean }
  created_at: string
}

export interface BranchInput {
  name: string
  code: string | null
}

export interface BranchFlow {
  in: Money
  out: Money
  net: Money
}

export interface BranchesSummary {
  period: { from: string; to: string }
  branches: { branch: Branch; flow: BranchFlow }[]
  /** What has no branch. */
  without: BranchFlow
}
