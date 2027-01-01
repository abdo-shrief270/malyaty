import type { Money } from '~/types/api'
import type { ZakatCalculation, ZakatCalendar, ZakatEstimate } from '../types/zakat'

// How the zakat of a year stands, by the rules in /packages/contracts/openapi/zakat.yaml.

/**
 * The zakat that is fixed: something was paid of it, so it does not move with the prices any more. Null while it follows
 * today, also when its figures were kept and nothing was paid yet: they are worked out again with the first payment.
 */
export function fixedZakat({ calculation, due_on: dueOn }: Pick<ZakatEstimate, 'calculation' | 'due_on'>): ZakatCalculation | null {
  if (!calculation?.due.amount || !calculation.payments.length) return null
  // Without a day it is the latest one: what was paid in full is of the time before.
  return dueOn || openZakat(calculation).amount > 0 || calculation.waiting.amount > 0 ? calculation : null
}

/** What can still be paid of it: without what waits for an approval. */
export const openZakat = ({ left, waiting }: Pick<ZakatCalculation, 'left' | 'waiting'>): Money => ({ ...left, amount: Math.max(0, left.amount - waiting.amount) })

export const zakatRate = (calendar: ZakatCalendar): string => (calendar === 'hijri' ? '2.5' : '2.577')
/** What the nisab is the price of. */
export const NISAB_METALS = { gold: { grams: 85, karat: 21 }, silver: { grams: 595, karat: 24 } } as const
