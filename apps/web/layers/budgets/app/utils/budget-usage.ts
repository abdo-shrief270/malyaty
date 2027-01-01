import type { Money } from '~/types/api'
import type { BudgetUsage } from '../types/budgets'

// What the numbers of a budget come to on screen. Integers only; the API's answer is never worked out again.

const LARGEST = BigInt(Number.MAX_SAFE_INTEGER)

/** Adds amounts of one currency. More than can be shown stays the largest that can. */
export function sumUnits(...amounts: number[]): number {
  const sum = amounts.reduce((total, amount) => total + BigInt(amount), 0n)
  return Number(sum > LARGEST ? LARGEST : sum < -LARGEST ? -LARGEST : sum)
}

/** What there is to spend: what was planned, with what came from the month before. */
export const toSpend = ({ amount, carried_over: carried }: Pick<BudgetUsage, 'amount' | 'carried_over'>): Money => ({ ...amount, amount: sumUnits(amount.amount, carried.amount) })

/** How much of a bar is full, 0 to 100. Where there was nothing to spend, anything spent fills it. */
export function usedPart(usage: BudgetUsage): number {
  if (usage.percent !== null) return Math.min(100, Math.max(0, usage.percent))
  return usage.left.amount < 0 ? 100 : 0
}

/**
 *   over   more was spent than there is
 *   near   something is left, and a threshold was passed
 *   used   exactly all of it
 */
export type BudgetStanding = 'over' | 'near' | 'used' | 'fine'
export function standingOf({ left, percent }: BudgetUsage, passed: readonly number[]): BudgetStanding {
  if (left.amount < 0) return 'over'
  if (left.amount === 0) return percent === null ? 'fine' : 'used'
  return passed.length ? 'near' : 'fine'
}

/** The whole percent somebody typed, 0 to 100, in any digits. Null when it is none. */
export function readWholePercent(text: string): number | null {
  const typed = readNumber(text.replace(/[%٪]/g, ''))
  if (!typed || typed.negative || /[1-9]/.test(typed.fraction) || typed.whole.length > 3) return null
  const percent = Number(typed.whole)
  return percent <= 100 ? percent : null
}

/** So many percent of an amount, rounded down. */
export const percentPart = (amount: number, percent: number): number => Number((BigInt(amount) * BigInt(percent)) / 100n)
