import type { Money } from '~/types/api'

export type Purpose = 'personal' | 'freelance' | 'business'
export type FirstAccountType = 'cash' | 'bank' | 'wallet' | 'credit_card'
export type OnboardingStep = 'purpose' | 'name' | 'accounts' | 'currency' | 'balances' | 'review'

/** `OnboardingAccount` of packages/contracts/openapi/onboarding.yaml. */
export interface OnboardingAccount {
  type: FirstAccountType
  name: string
  currency: string
  balance?: Money | null
}

/** `OnboardingAnswers` of the contract: null is not answered yet. */
export interface OnboardingAnswers {
  purpose: Purpose | null
  name: string | null
  currency: string | null
  accounts: OnboardingAccount[]
}

/** An account while its questions are being answered. */
export interface DraftAccount {
  id: number
  type: FirstAccountType
  /** Null is a name of ours in the language of the page. */
  name: string | null
  /** In another currency than the main one. */
  isForeign: boolean
  /** Of a foreign account; null is the one we suggest. */
  currency: string | null
  /** Minor units. On a credit card what is owed, as a positive amount. */
  amount: number | null
  /** The question how much is in it was put, and may have been skipped. */
  isAsked: boolean
}

export interface Draft {
  purpose: Purpose | null
  name: string
  currency: string | null
  accounts: DraftAccount[]
  /** The question was put: having none is an answer. */
  accountsAsked: boolean
  wasTyped: boolean
}
