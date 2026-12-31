import type { Milestone, Project, ProjectStatus } from '../types/projects'

/** What the chips of the list stand for. Nothing is hidden for good: a paused project is with the active ones. */
export const projectChips = { active: ['active', 'paused'], lead: ['lead'], done: ['done', 'cancelled'], all: [] } as const satisfies Record<string, readonly ProjectStatus[]>
export type ProjectChip = keyof typeof projectChips

/**
 * What is still to come of what was agreed: the stages nobody asked money for yet, or, without stages, the rest of the
 * price. Null when nothing was agreed ahead, as for work by the hour.
 */
export function stillToCome({ amounts, contract_amount: price, milestone_counts: stages }: Pick<Project, 'amounts' | 'contract_amount' | 'milestone_counts'>) {
  if (stages.total) return amounts.planned
  return price && { ...price, amount: Math.max(0, price.amount - amounts.billed.amount) }
}

/** What the stage is drawn with. */
export const milestoneIcon = ({ status }: Pick<Milestone, 'status'>): string => (({ planned: 'flag', due: 'coins', invoiced: 'file-text', paid: 'check' }) as const)[status]
