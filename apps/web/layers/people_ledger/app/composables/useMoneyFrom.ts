import type { TypedRate } from '#layers/transactions/app/types/transactions'

/**
 * The account and the day of money that is recorded with a loan or a split, and the rate of an account in another currency.
 * It starts with the account somebody recorded in last, today. The API records neither of the two for a day to come.
 */
export function useMoneyFrom(start: { account?: boolean } = {}) {
  const { t } = useI18n()
  const { today } = useExchangeRates()
  const { current: workspace } = useWorkspaces()
  const { capabilities } = useCapabilities()
  const accounts = useAccounts()
  const lastAccount = useLastAccount()

  const base = computed(() => workspace.value?.base_currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')
  const from = reactive({ account: null as string | null, day: today.value, rate: null as TypedRate | null })
  const filled = reactive({ account: null as string | null, day: today.value })
  const invalidRate = ref(false)
  const isIncomplete = ref(false)

  // Which day it is in the workspace is the API's to say, and it can take a moment.
  watch(today, (now) => {
    if (from.day === filled.day) from.day = now
    filled.day = now
  })
  watch(
    () => accounts.active.value.length > 0,
    (isThere) => {
      if (!isThere || from.account || start.account === false) return
      from.account = filled.account = lastAccount.first()
    },
    { immediate: true },
  )
  onMounted(() => void accounts.load())
  watch(() => from.day, () => (isIncomplete.value = false))

  const account = computed(() => accounts.find(from.account))
  const currency = computed(() => account.value?.currency ?? null)
  const takesRate = computed(() => !!currency.value && currency.value !== base.value)
  watch(currency, () => {
    from.rate = null
    invalidRate.value = false
  })
  /** The API has no rate for this currency and day. */
  const missingFor = ref('')
  const rateKey = computed(() => `${currency.value} ${from.day}`)

  const dayProblem = computed(() => {
    if (isIncomplete.value || !isEntryDay(from.day)) return t('transactions.form.missing.day')
    return from.day > today.value ? t('people.form.day_ahead') : null
  })
  const isDirty = computed(() => from.account !== filled.account || from.day !== filled.day || !!from.rate || invalidRate.value)

  /** What the browser keeps to itself: a day that is typed only in part. */
  function readDay(form: HTMLElement | null): void {
    isIncomplete.value = form?.querySelector<HTMLInputElement>('[name="occurred_on"]')?.validity?.badInput ?? false
  }
  const input = () => ({ account_id: from.account!, occurred_on: from.day, ...(takesRate.value && from.rate ? { fx_typed: from.rate } : {}) })

  return { from, account, currency, base, takesRate, invalidRate, missingFor, rateKey, dayProblem, isDirty, readDay, input }
}
