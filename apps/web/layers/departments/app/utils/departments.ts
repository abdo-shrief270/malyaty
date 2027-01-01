import type { Department } from '../types/departments'

/** `Sales › Marketing` for a part, in either direction of writing. */
export function departmentPath(one: Department, all: readonly Department[]): string {
  const parent = one.parent_id && all.find(({ id }) => id === one.parent_id)
  return parent ? `${parent.name} › ${one.name}` : one.name
}

/** How long the bar of an amount is beside the largest one, 0 to 100. What there is at all can be seen. */
export const departmentShare = (amount: number, largest: number): number => (amount <= 0 || largest <= 0 ? 0 : Math.max(1, Math.round((amount / largest) * 100)))
