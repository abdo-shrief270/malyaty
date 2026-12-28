import type { Transaction, TransactionStatus, TransactionTotals, TransactionType } from '../types/transactions'

export const transactionTypes = ['expense', 'income', 'transfer'] as const satisfies readonly TransactionType[]
export const transactionStatuses = ['posted', 'pending', 'draft', 'void'] as const satisfies readonly TransactionStatus[]
export const transactionIcons: Record<TransactionType, string> = { expense: 'arrow-up-right', income: 'arrow-down-left', transfer: 'arrow-left-right' }

/** The limits of the contract. */
export const MAX_ENTRY_AMOUNT = 999_999_999_999_999
export const FIRST_ENTRY_DAY = '1900-01-01'
export const LAST_ENTRY_DAY = '2200-12-31'
export const MAX_ENTRY_LINES = 50
export const MAX_BULK = 100

export const isEntryDay = (day: string): boolean => /^\d{4}-\d{2}-\d{2}$/.test(day) && day >= FIRST_ENTRY_DAY && day <= LAST_ENTRY_DAY

/** The days of a list as they come, each with its transactions. */
export function groupByDay(transactions: Transaction[]): { day: string; transactions: Transaction[] }[] {
  const groups: { day: string; transactions: Transaction[] }[] = []
  for (const transaction of transactions) {
    const last = groups.at(-1)
    if (last?.day === transaction.occurred_on) last.transactions.push(transaction)
    else groups.push({ day: transaction.occurred_on, transactions: [transaction] })
  }
  return groups
}

export const dayBefore = (day: string): string => new Date(Date.parse(`${day}T00:00:00Z`) - 86_400_000).toISOString().slice(0, 10)

/** The categories of a transaction, each once; null stands for a part without one. */
export function categoriesOf(transaction: Transaction): ({ id: string; name: string; icon: string | null; color: string | null } | null)[] {
  return [...new Map(transaction.lines.map(({ category }) => [category?.id ?? '', category])).values()]
}

/** `planned`: it waits, and its day has not come yet. */
export type ShownStatus = TransactionStatus | 'planned'
export const shownStatus = ({ status, occurred_on: day }: Pick<Transaction, 'status' | 'occurred_on'>, today: string): ShownStatus => (status === 'pending' && day > today ? 'planned' : status)

/** Both accounts of a transfer in the order the money went; null is one that is hidden from who looks. */
export function transferSides({ direction, account, amount, counterpart }: Transaction) {
  const [own, other] = [{ account, amount }, { account: counterpart?.account ?? null, amount: counterpart?.amount ?? null }]
  return direction === 'out' ? { from: own, to: other } : { from: other, to: own }
}

export const isNothing = (totals: TransactionTotals): boolean => !totals.income.amount && !totals.expense.amount

/**
 * What one unit cost in a transfer between two currencies: both ways round, the one with the number that is not below 1
 * first. Worked out on integers and only for show.
 */
export function unitCost(out: { amount: number; currency: string }, arrived: { amount: number; currency: string }) {
  if (out.currency === arrived.currency || out.amount <= 0 || arrived.amount <= 0) return null
  const worth = ({ amount }: typeof out, other: string): bigint => BigInt(amount) * 10n ** BigInt(currencyExponent(other))
  const [a, b] = [worth(out, arrived.currency), worth(arrived, out.currency)]
  // Enough decimals for a tiny amount against the largest one.
  const per = (unit: string, currency: string, above: bigint, below: bigint) => ({ unit, currency, number: formatDecimal(pointAt(divide(above * 10n ** 24n, below), 24)) })
  const sides = [per(out.currency, arrived.currency, b, a), per(arrived.currency, out.currency, a, b)] as const
  return b >= a ? sides[0] : sides[1]
}
