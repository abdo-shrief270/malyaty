import type { Draft, DraftAccount, FirstAccountType, OnboardingStep } from '../types/onboarding'

export const MAX_ACCOUNTS = 10

/** The tiles of the question where the money is. `foreign` is an account at a bank in another currency. */
export const accountTiles = [
  { key: 'cash', icon: 'banknote' },
  { key: 'bank', icon: 'landmark' },
  { key: 'wallet', icon: 'smartphone' },
  { key: 'credit_card', icon: 'credit-card' },
  { key: 'foreign', icon: 'circle-dollar-sign' },
] as const
export type AccountTile = (typeof accountTiles)[number]['key']

export const tileOf = (account: Pick<DraftAccount, 'type' | 'isForeign'>): AccountTile => (account.isForeign ? 'foreign' : account.type)
export const typeOfTile = (tile: AccountTile): FirstAccountType => (tile === 'foreign' ? 'bank' : tile)
export const iconOfAccount = (account: Pick<DraftAccount, 'type' | 'isForeign'>): string => accountTiles.find((tile) => tile.key === tileOf(account))!.icon

export const newOnboardingDraft = (): Draft => ({ purpose: null, name: '', currency: null, accounts: [], accountsAsked: false, wasTyped: false })

/** The questions for these answers, in order. Only a company is asked for its name. */
export function stepsFor(draft: Draft): OnboardingStep[] {
  return ['purpose', ...(draft.purpose === 'business' ? (['name'] as const) : []), 'accounts', 'currency', 'balances', 'review']
}

/** The first question without an answer, or the review. */
export function openStep(draft: Draft): OnboardingStep {
  if (!draft.purpose) return 'purpose'
  if (draft.purpose === 'business' && !draft.name.trim()) return 'name'
  if (!draft.accounts.length && !draft.accountsAsked) return 'accounts'
  if (!draft.currency) return 'currency'
  if (draft.accounts.some((account) => account.amount === null && !account.isAsked)) return 'balances'
  return 'review'
}

/** Whether a question can be on the screen: everything before it has an answer. */
export function canShow(draft: Draft, step: OnboardingStep): boolean {
  const steps = stepsFor(draft)
  return steps.includes(step) && steps.indexOf(step) <= steps.indexOf(openStep(draft)) && (step !== 'balances' || draft.accounts.length > 0)
}

/** The same number of pounds in a currency with other decimals, or null when it does not fit there. */
export function sameNumber(amount: number, from: number, to: number): number | null {
  const next = to >= from ? amount * 10 ** (to - from) : amount / 10 ** (from - to)
  return Number.isSafeInteger(next) ? next : null
}
