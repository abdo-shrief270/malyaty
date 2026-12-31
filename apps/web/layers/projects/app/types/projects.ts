import type { Money } from '~/types/api'

// The shapes of /packages/contracts/openapi/projects.yaml.

export type ProjectStatus = 'lead' | 'active' | 'paused' | 'done' | 'cancelled'
export type ProjectBillingType = 'fixed' | 'hourly'

export interface ProjectSummary {
  id: string
  name: string
}

/** The invoice some work is on, a draft included. Null also for somebody who may not see invoices. */
export interface WorkInvoice {
  id: string
  number: string | null
  status: 'draft' | 'sent' | 'partial' | 'paid'
  due_on: string | null
}

export interface ProjectMinutes {
  worked: number
  billable: number
}

export interface Milestone {
  id: string
  title: string
  amount: Money
  due_on: string | null
  status: 'planned' | 'due' | 'invoiced' | 'paid'
  is_overdue: boolean
  paid: Money
  due_id: string | null
  invoice: WorkInvoice | null
  can: { update: boolean; delete: boolean; mark_due: boolean; undo: boolean }
  created_at: string
}

export interface Project {
  id: string
  name: string
  contact: { id: string; name: string }
  status: ProjectStatus
  billing_type: ProjectBillingType
  currency: string
  contract_amount: Money | null
  hourly_rate: Money | null
  budget: Money | null
  starts_on: string | null
  ends_on: string | null
  notes: string | null
  amounts: { billed: Money; paid: Money; open: Money; overdue: Money; planned: Money }
  milestone_counts: { total: number; paid: number }
  minutes: ProjectMinutes | null
  can: { update: boolean; delete: boolean }
  created_at: string
}

/** The answers with one project. */
export interface ProjectWithMilestones extends Project {
  /** The client and the currency are fixed. */
  is_billed: boolean
  milestones: Milestone[]
}

export interface ProjectSaved {
  data: ProjectWithMilestones
  meta: { modules_enabled: string[] }
}

export interface ProjectInput {
  contact_id: string
  name: string
  status: ProjectStatus
  billing_type: ProjectBillingType
  currency: string
  contract_amount: Money | null
  hourly_rate: Money | null
  budget: Money | null
  starts_on: string | null
  ends_on: string | null
  notes: string | null
}

export interface MilestoneInput {
  title: string
  amount: Money
  due_on: string | null
}

/** In the base currency of the workspace, for the one who asks. */
export interface Profitability {
  income: Money
  expenses: Money
  profit: Money
  minutes: ProjectMinutes | null
  effective_hourly_rate: Money | null
  open: Money
  is_converted: boolean
  unconverted_currencies: string[]
}

/** The widget `projects_active`. */
export interface ActiveProjectsData {
  data: Project[]
  meta: { next_cursor: string | null }
}

/** As much of a time entry (time_tracking.yaml) as a project shows of it. */
export interface WorkTime {
  id: string
  worked_on: string
  minutes: number
  note: string | null
  billable: boolean
  invoice: WorkInvoice | null
}
