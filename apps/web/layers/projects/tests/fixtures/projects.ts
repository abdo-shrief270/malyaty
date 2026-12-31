import type { Money } from '~/types/api'
import type { Milestone, Profitability, Project, ProjectWithMilestones, WorkInvoice } from '#layers/projects/app/types/projects'
import { ids as contactIds } from '../../../contacts/tests/fixtures/contacts'

// Sample answers of /packages/contracts/openapi/projects.yaml, checked against it by tests/contract.test.ts.

const id = (n: number): string => `01jprj${String(n).padStart(20, '0')}`

export const ids = { website: id(1), menu: id(2), brand: id(3), book: id(4), old: id(5), design: id(20), second: id(21), launch: id(22), logo: id(23), invoice: '01jinv00000000000000000012', due: id(40), hosting: id(60), fonts: id(61), entry: id(80) }
export const projectKeys = ['projects.view', 'projects.create', 'projects.update', 'projects.delete', 'projects.manage']

export const today = '2026-12-22'
export const egp = (amount: number): Money => ({ amount, currency: 'EGP' })

export const invoiceOf = (changes: Partial<WorkInvoice> = {}): WorkInvoice => ({ id: ids.invoice, number: 'INV-0012', status: 'sent', due_on: '2027-01-14', ...changes })

const planned = { update: true, delete: true, mark_due: true, undo: false }
export const nothing = { update: false, delete: false, mark_due: false, undo: false }
export const milestone = (own: string, title: string, amount: number, changes: Partial<Milestone> = {}): Milestone => ({
  id: own,
  title,
  amount: egp(amount),
  due_on: null,
  status: 'planned',
  is_overdue: false,
  paid: egp(0),
  due_id: null,
  invoice: null,
  can: planned,
  created_at: '2026-12-01T08:00:00Z',
  ...changes,
})

export const project = (own: string, name: string, changes: Partial<ProjectWithMilestones> = {}): ProjectWithMilestones => ({
  id: own,
  name,
  contact: { id: contactIds.delta, name: 'Delta Marketing' },
  status: 'active',
  billing_type: 'fixed',
  currency: 'EGP',
  contract_amount: egp(4_500_000),
  hourly_rate: null,
  budget: null,
  starts_on: null,
  ends_on: null,
  notes: null,
  amounts: { billed: egp(0), paid: egp(0), open: egp(0), overdue: egp(0), planned: egp(0) },
  milestone_counts: { total: 0, paid: 0 },
  minutes: { worked: 0, billable: 0 },
  can: { update: true, delete: true },
  created_at: '2026-12-01T08:00:00Z',
  is_billed: false,
  milestones: [],
  ...changes,
})

/** Newest first, as the API sorts them. */
export const projects: ProjectWithMilestones[] = [
  project(ids.website, 'Website redesign', {
    hourly_rate: egp(40_000),
    amounts: { billed: egp(3_500_000), paid: egp(1_500_000), open: egp(2_000_000), overdue: egp(0), planned: egp(1_500_000) },
    milestone_counts: { total: 3, paid: 1 },
    minutes: { worked: 2_280, billable: 2_190 },
    is_billed: true,
    milestones: [
      milestone(ids.design, 'Design agreed', 1_500_000, { due_on: '2026-12-10', status: 'paid', paid: egp(1_500_000), can: nothing }),
      milestone(ids.second, 'Website design, second payment', 1_500_000, { due_on: '2027-01-14', status: 'invoiced', invoice: invoiceOf(), can: nothing }),
      milestone(ids.launch, 'Launch', 1_500_000, { due_on: '2027-02-01' }),
    ],
  }),
  project(ids.menu, 'Menu app', {
    contact: { id: contactIds.mona, name: 'منى عادل' },
    billing_type: 'hourly',
    contract_amount: null,
    hourly_rate: egp(40_000),
    amounts: { billed: egp(1_800_000), paid: egp(800_000), open: egp(1_000_000), overdue: egp(0), planned: egp(0) },
    minutes: { worked: 2_760, billable: 2_760 },
  }),
  project(ids.brand, 'Brand identity', {
    contract_amount: egp(1_850_000),
    amounts: { billed: egp(1_850_000), paid: egp(650_000), open: egp(1_200_000), overdue: egp(1_200_000), planned: egp(0) },
    minutes: { worked: 1_260, billable: 1_260 },
  }),
  project(ids.book, 'A small book', { status: 'lead', contract_amount: null }),
  project(ids.old, 'Old site', { status: 'cancelled' }),
]

export const profitability = (changes: Partial<Profitability> = {}): Profitability => ({
  income: egp(1_500_000),
  expenses: egp(240_000),
  profit: egp(1_260_000),
  minutes: { worked: 2_280, billable: 2_190 },
  effective_hourly_rate: egp(33_158),
  open: egp(2_000_000),
  is_converted: false,
  unconverted_currencies: [],
  ...changes,
})

/** As the lists give it: without its stages. */
export const summaryOf = ({ milestones: _milestones, is_billed: _billed, ...project_ }: ProjectWithMilestones): Project => project_
