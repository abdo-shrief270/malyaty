import type { ApiPage } from '~/types/api'
import type { Transaction } from '#layers/transactions/app/types/transactions'
import type { PlanKind } from '../types/scheduled'
import type { PlanFields } from '../utils/schedule-plan'

export type PlanField = 'principal' | 'rate' | 'price' | 'payment' | 'count' | 'before' | 'turn' | 'fee' | 'purchase'

/**
 * What a form about something paid in parts works out of its fields: which ones it asks for, what is wrong with them, and the
 * payment that follows from a whole price.
 *
 *   kind      what it is now; null for what simply repeats
 */
export function usePlanDraft(draft: PlanFields, kind: () => PlanKind | null) {
  const { t } = useI18n()
  /** What is typed in a field for money is none. */
  const invalid = reactive({ principal: false, price: false, payment: false, fee: false })
  const setInvalid = (field: keyof typeof invalid, isInvalid: boolean): void => void (invalid[field] = isInvalid)

  const isParts = computed(() => kind() === 'installment' || kind() === 'card_installment')
  const isCard = computed(() => kind() === 'card_installment')
  const takesPurchase = computed(() => isCard.value && draft.usesPurchase)
  const count = computed(() => (isWholeUpTo(draft.count, MAX_PAYMENTS) ? draft.count : null))

  // The payment follows from the price and from how many there are, until somebody writes what the shop or the bank really asks for.
  let derived: number | null = null
  watch([() => draft.price, count], ([price, payments]) => {
    if (price === null || payments === null || price < payments || (draft.amount !== null && draft.amount !== derived)) return
    draft.amount = derived = evenPart(price, payments)
  })

  const ofMoney = (amount: number | null, isInvalid: boolean): string | null =>
    isInvalid ? t('currency.money.number') : amount === null ? t('transactions.form.missing.amount') : amount <= 0 ? t('transactions.form.missing.zero') : amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null

  /** Only of the fields that are on screen. */
  const problems = computed<Record<PlanField, string | null>>(() => {
    const now = kind()
    const before = draft.before ?? 0
    const isGameya = now === 'gameya'
    return {
      principal: now === 'loan' ? ofMoney(draft.principal, invalid.principal) : null,
      rate: now !== 'loan' ? null : readDecimalPercent(draft.rate, 4) === null ? t('scheduled.plan.missing.rate') : null,
      price: isParts.value && !takesPurchase.value && invalid.price ? t('currency.money.number') : null,
      payment: (isParts.value && !takesPurchase.value) || isGameya ? ofMoney(draft.amount, invalid.payment) : null,
      count: now && count.value === null ? t('scheduled.form.missing.times', { most: MAX_PAYMENTS }) : null,
      before: !now || (Number.isInteger(before) && before >= 0 && (count.value === null || before < count.value)) ? null : t('scheduled.plan.missing.before'),
      turn: isGameya && !isWholeUpTo(draft.turn, count.value ?? MAX_PAYMENTS) ? t('scheduled.plan.missing.turn') : null,
      fee: isCard.value && !before && (invalid.fee || draft.fee !== null) ? (draft.fee === 0 ? null : ofMoney(draft.fee, invalid.fee)) : null,
      purchase: takesPurchase.value && !draft.purchase ? t('scheduled.plan.missing.purchase') : null,
    }
  })

  return { invalid, setInvalid, isParts, isCard, takesPurchase, problems }
}
export type PlanDraftForm = ReturnType<typeof usePlanDraft>

/**
 * What was bought on a card and can be paid in instalments instead: recorded, and the member may cancel it. Not one with a branch, a project or a
 * cost center: a payment has none, and the API refuses it.
 */
export function useCardPurchases(accountId: () => string | null) {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  return useCursorList<Transaction>(
    async (cursor) => {
      const account = accountId()
      if (!account || !can('transactions.view')) return { data: [], meta: { next_cursor: null } }
      const page = await api.get<ApiPage<Transaction>>('/transactions', { query: { cursor, limit: 25, filter: { account_id: account, type: 'expense', status: 'posted' } } })
      return { ...page, data: page.data.filter((one) => one.can.void && one.source !== 'scheduled' && !one.branch_id && one.lines.every((line) => !line.project_id && !line.cost_center_id && !line.department_id)) }
    },
    { watch: [accountId] },
  )
}
