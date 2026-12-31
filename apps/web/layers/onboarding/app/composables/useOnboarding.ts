import type { ApiData, Workspace } from '~/types/api'
import type { DraftAccount, OnboardingAccount, OnboardingAnswers, OnboardingStep, Purpose } from '../types/onboarding'
import type { AccountTile } from '../utils/onboarding'

const useDraft = () => useState('onboarding:draft', newOnboardingDraft)
let accounts = 0

/** What empties the answers, for registerStateReset() in the layer's plugin. */
export function useOnboardingReset(): () => void {
  const draft = useDraft()
  return () => (draft.value = newOnboardingDraft())
}

/**
 * The answers of somebody who starts, held here until they approve them (packages/contracts/openapi/onboarding.yaml).
 * They are shared state and not of the page: changing the language opens the page again.
 */
export function useOnboarding() {
  const { t, locale } = useI18n()
  const api = useApi()
  const session = useSession()
  const workspaces = useWorkspaces()
  const currencies = useCurrencies()
  const draft = useDraft()
  const once = createOnceKey()

  const steps = computed(() => stepsFor(draft.value))
  const open = computed(() => openStep(draft.value))
  /** The likely main currency, before it is chosen. */
  const usual = computed(() => session.user.value?.display_currency ?? 'EGP')
  const main = computed(() => draft.value.currency ?? usual.value)

  function currencyOf(account: DraftAccount): string {
    if (!account.isForeign) return main.value
    // One that was given stays, also when it becomes the main one.
    return account.currency ?? (main.value === 'USD' ? 'EUR' : 'USD')
  }
  const defaultName = (account: DraftAccount): string =>
    account.isForeign ? t('onboarding.accounts.foreign_name', { currency: currencies.nameOf(currencyOf(account)) }) : t(`onboarding.accounts.${account.type}`)
  const nameOf = (account: DraftAccount): string => account.name ?? defaultName(account)
  /** As the API has it: what is owed on a credit card is negative. */
  const balanceOf = (account: DraftAccount): number | null => (account.amount && account.type === 'credit_card' ? -account.amount : account.amount)

  function choosePurpose(purpose: Purpose): void {
    draft.value.purpose = purpose
  }

  function toggle(tile: AccountTile): void {
    const others = draft.value.accounts.filter((account) => tileOf(account) !== tile)
    if (others.length < draft.value.accounts.length) draft.value.accounts = others
    else if (others.length < MAX_ACCOUNTS) {
      const added: DraftAccount = { id: ++accounts, type: typeOfTile(tile), name: null, isForeign: tile === 'foreign', currency: null, amount: null, isAsked: false }
      // In the order of the tiles, whatever was tapped first.
      const place = (account: DraftAccount) => accountTiles.findIndex((item) => item.key === tileOf(account))
      draft.value.accounts = [...others, added].sort((a, b) => place(a) - place(b))
    }
  }

  function chooseCurrency(code: string): void {
    const before = draft.value.accounts.map((account) => ({ account, exponent: currencies.exponentOf(currencyOf(account)) }))
    draft.value.currency = code
    // "1,500" stays 1,500 in dinars, which have three decimals. What does not fit is asked again.
    for (const { account, exponent } of before) {
      if (account.amount === null) continue
      account.amount = sameNumber(account.amount, exponent, currencies.exponentOf(currencyOf(account)))
      if (account.amount === null) account.isAsked = false
    }
  }

  // --- what was typed --------------------------------------------------------------------------------------------
  function toApi(account: DraftAccount): OnboardingAccount {
    const [currency, amount] = [currencyOf(account), balanceOf(account)]
    return { type: account.type, name: nameOf(account).trim(), currency, ...(amount === null ? {} : { balance: { amount, currency } }) }
  }

  function fill(answers: OnboardingAnswers): void {
    const base = answers.currency ?? main.value
    const before = draft.value
    draft.value = {
      purpose: answers.purpose,
      name: answers.name ?? '',
      currency: answers.currency,
      accountsAsked: before.accountsAsked,
      wasTyped: true,
      accounts: [],
    }
    draft.value.accounts = answers.accounts.map((account) => {
      const isForeign = account.currency !== base
      const next: DraftAccount = {
        id: ++accounts,
        type: account.type,
        name: null,
        isForeign,
        currency: isForeign ? account.currency : null,
        amount: account.balance ? Math.abs(account.balance.amount) : null,
        isAsked: false,
      }
      if (account.type !== 'credit_card' && account.balance) next.amount = account.balance.amount
      // Names of ours stay names of ours, so that they follow the language and the currency.
      next.name = account.name === defaultName(next) ? null : account.name
      next.isAsked = before.accounts.some((old) => old.isAsked && nameOf(old) === account.name)
      return next
    })
  }

  /** Claude reads `text` and the answers follow. Nothing changes when it fails. */
  async function interpret(question: OnboardingStep, text: string): Promise<void> {
    const { purpose, name, currency } = draft.value
    const { data } = await api.post<ApiData<OnboardingAnswers>>('/onboarding/interpret', {
      question,
      text,
      answers: { purpose, name: name.trim() || null, currency, accounts: draft.value.accounts.map(toApi) },
    })
    fill(data)
  }

  // --- the end ---------------------------------------------------------------------------------------------------
  /** Makes the workspace with its accounts, and opens it. */
  async function complete(): Promise<void> {
    const body = {
      purpose: draft.value.purpose,
      name: draft.value.purpose === 'business' ? draft.value.name.trim() : null,
      currency: draft.value.currency,
      accounts: draft.value.accounts.map(toApi),
      was_typed: draft.value.wasTyped,
    }
    const { data } = await api.post<ApiData<Workspace>>('/onboarding/complete', body, { headers: { 'Idempotency-Key': once.keyFor(body) } })
    workspaces.upsert(data)
    await workspaces.switchTo(data.id)
  }

  return { draft, steps, open, usual, main, locale, currencyOf, nameOf, balanceOf, choosePurpose, toggle, chooseCurrency, interpret, complete }
}
