import type { Money } from '~/types/api'
import type { TransactionType } from '../types/transactions'
import type { EntryDraft } from '../utils/entry-draft'

export type EntryField = 'account' | 'to' | 'amount' | 'received' | 'description' | 'contact' | 'tags' | 'lines'

/**
 * What a form about a transaction or a template works out of its draft: the currencies its amounts are in, who will see
 * it, what is still missing, and the request.
 *
 *   known   the currencies of accounts a record names, for who does not see those accounts
 *   open    a template: only what is wrong counts, not what is missing
 */
export function useEntryDraft(draft: EntryDraft, options: { known?: () => Record<string, string>; open?: boolean } = {}) {
  const { t } = useI18n()
  const { capabilities } = useCapabilities()
  const { current } = useWorkspaces()
  const accounts = useAccounts()

  const base = computed(() => current.value?.base_currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')
  const currencyOf = (id: string | null): string | null => (id ? (accounts.find(id)?.currency ?? options.known?.()[id] ?? null) : null)
  const account = computed(() => accounts.find(draft.account))
  const target = computed(() => (draft.type === 'transfer' ? accounts.find(draft.to) : null))
  const currency = computed(() => currencyOf(draft.account) ?? base.value)
  /** Of the account a transfer arrives in; null until it is chosen. */
  const arrives = computed(() => (draft.type === 'transfer' ? currencyOf(draft.to) : null))
  const asksReceived = computed(() => !!arrives.value && arrives.value !== currency.value)
  /** Its worth in the base currency takes a rate. Two amounts of which one is in the base currency are the rate. */
  const takesRate = computed(() => currency.value !== base.value && (draft.type !== 'transfer' || (!!arrives.value && arrives.value !== base.value)))

  /** `all`: nobody else sees it. `part`: a transfer of which the others see one side. */
  const privacy = computed<'all' | 'part' | null>(() => {
    const sides = [account.value, ...(draft.type === 'transfer' ? [target.value] : [])].filter((side) => side !== null)
    const hidden = sides.filter((side) => side.visibility === 'private').length
    return !hidden ? null : hidden === sides.length ? 'all' : 'part'
  })

  const isSplit = computed(() => draft.type !== 'transfer' && draft.lines.length > 1)
  const left = computed(() => (isSplit.value ? leftToSplit(draft.amount, draft.lines) : 0n))

  const ofAmount = (amount: number | null, isInvalid: boolean): string | null => {
    // <MoneyInput> says itself what is wrong with what is typed.
    if (isInvalid) return null
    if (amount === null) return options.open ? null : t('transactions.form.missing.amount')
    if (amount <= 0) return t('transactions.form.missing.zero')
    return amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null
  }

  const ofLines = computed(() => {
    if (!isSplit.value || draft.lines.some((line) => line.invalid)) return null
    if (draft.lines.some((line) => line.amount !== null && line.amount <= 0)) return t('transactions.split.zero')
    if (options.open && draft.lines.some((line) => line.amount === null && !line.category)) return t('transactions.split.says_nothing')
    if (options.open && draft.amount === null) return null
    if (draft.lines.some((line) => line.amount === null)) return t('transactions.split.amount_missing')
    return left.value === 0n ? null : t('transactions.split.not_zero')
  })

  /** What keeps the draft from being sent, by field. */
  const problems = computed<Partial<Record<EntryField, string>>>(() => {
    const isTransfer = draft.type === 'transfer'
    const found: Partial<Record<EntryField, string | null>> = {
      account: draft.account || options.open ? null : t(isTransfer ? 'transactions.form.missing.from' : 'transactions.form.missing.account'),
      to: !isTransfer ? null : draft.to ? (draft.to === draft.account ? t('transactions.form.same_account') : null) : options.open ? null : t('transactions.form.missing.to'),
      amount: ofAmount(draft.amount, draft.amountInvalid),
      received: asksReceived.value ? ofAmount(draft.received, draft.receivedInvalid) : null,
      lines: ofLines.value,
    }
    return Object.fromEntries(Object.entries(found).filter(([, problem]) => problem))
  })
  const hasInvalid = computed(() => draft.amountInvalid || (asksReceived.value && draft.receivedInvalid) || (isSplit.value && draft.lines.some((line) => line.invalid)))
  const isReady = computed(() => !hasInvalid.value && !Object.keys(problems.value).length)

  /** Another type: categories are of one kind, and what they say is gone with it. */
  let kind = kindOf(draft.type)
  function setType(type: TransactionType): void {
    draft.type = type
    const now = kindOf(type)
    if (now && kind && now !== kind) for (const line of draft.lines) line.category = null
    kind = now ?? kind
  }

  const input = () => entryInput(draft, currency.value, arrives.value)
  const payload = () => templatePayload(draft, currency.value, arrives.value)
  /** Both amounts of a transfer between two currencies, once they are there. */
  const amounts = computed<{ out: Money; arrived: Money } | null>(() =>
    asksReceived.value && draft.amount && draft.received && arrives.value ? { out: { amount: draft.amount, currency: currency.value }, arrived: { amount: draft.received, currency: arrives.value } } : null,
  )

  return { base, currency, arrives, asksReceived, takesRate, privacy, isSplit, left, problems, isReady, amounts, setType, input, payload }
}

export type EntryDraftForm = ReturnType<typeof useEntryDraft>
