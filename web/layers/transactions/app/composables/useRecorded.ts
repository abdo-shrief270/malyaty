import type { Transaction, TransactionStatus } from '../types/transactions'

/**
 * What follows an answer about money that was recorded: the balances everybody shows are asked for again, and a word
 * says what happened. A rule of the workspace can keep something waiting that was to be recorded: that is no failure.
 */
export function useRecorded() {
  const { t } = useI18n()
  const toasts = useToasts()
  const accounts = useAccounts()

  function tell(transaction: Pick<Transaction, 'status'>, asked: TransactionStatus, done = 'transactions.done.posted'): void {
    if (asked === 'posted' && transaction.status !== 'posted') toasts.push(t('transactions.done.approval'), 'attention')
    else toasts.success(t(asked === 'posted' ? done : `transactions.done.${asked}`))
  }

  return { tell, balancesChanged: () => void accounts.balancesChanged() }
}
