import type { Money } from '~/types/api'
import { westernDigits } from '../../../../app/utils/two-factor'
import { percentOf } from '../../../projects/app/utils/work'
import { readDecimalPercent } from '../../../scheduled/app/utils/schedule-plan'
import type { Card, CardSettings, CardSettingsInput, CardSuggestion } from '../types/cards'

/** The fields of the form about what the bank agreed on. Percentages and days as they are typed. */
export interface CardSettingsFields {
  limit: number | null
  statementDay: string
  dueDay: string
  least: string
  interest: string
  annualFee: number | null
  annualMonth: string
  lateFee: number | null
  cashFee: string
  reward: CardSettings['reward_type']
  rewardRate: string
}

/** How many decimals the API takes for each percentage, and the most it may be. */
export const cardPercents = {
  least: { decimals: 2, most: 100 },
  interest: { decimals: 4, most: 99.9999 },
  cashFee: { decimals: 2, most: 100 },
  rewardRate: { decimals: 4, most: 99.9999 },
} as const
export type CardPercentField = keyof typeof cardPercents

/** `0` is what an empty field of a cost means, so it is shown as one. */
const typedRate = (rate: string): string => (Number(rate) ? rate : '')
const typedFee = (fee: Money): number | null => fee.amount || null

export const cardFieldsOf = (settings: CardSettings | null): CardSettingsFields => ({
  limit: settings?.limit.amount ?? null,
  statementDay: settings ? String(settings.statement_day) : '',
  dueDay: settings ? String(settings.due_day) : '',
  least: settings?.min_payment_percent ?? '5',
  interest: settings ? typedRate(settings.monthly_interest_rate) : '',
  annualFee: settings ? typedFee(settings.annual_fee) : null,
  annualMonth: settings?.annual_fee_month ? String(settings.annual_fee_month) : '',
  lateFee: settings ? typedFee(settings.late_fee) : null,
  cashFee: settings ? typedRate(settings.cash_advance_fee_percent) : '',
  reward: settings?.reward_type ?? 'none',
  rewardRate: settings ? typedRate(settings.reward_rate) : '',
})

/** A percentage as the API takes it; an empty one is `0`. Null when it is none, or too much. */
export function readCardPercent(text: string, field: CardPercentField): string | null {
  if (!text.trim()) return field === 'least' ? null : '0'
  const { decimals, most } = cardPercents[field]
  const percent = readDecimalPercent(text, decimals)
  return percent === null || Number(percent) > most || (field === 'least' && !Number(percent)) ? null : percent
}

/** A day of the month. */
export function readCardDay(text: string): number | null {
  const digits = westernDigits(text).trim()
  return /^\d{1,2}$/.test(digits) && Number(digits) >= 1 && Number(digits) <= 31 ? Number(digits) : null
}

/** Everything is sent, as the API replaces all of it. Of complete fields. */
export function cardSettingsInput(fields: CardSettingsFields, currency: string): CardSettingsInput {
  const money = (amount: number | null): Money => ({ amount: amount ?? 0, currency })
  return {
    limit: money(fields.limit),
    statement_day: readCardDay(fields.statementDay)!,
    due_day: readCardDay(fields.dueDay)!,
    min_payment_percent: readCardPercent(fields.least, 'least')!,
    monthly_interest_rate: readCardPercent(fields.interest, 'interest')!,
    annual_fee: money(fields.annualFee),
    annual_fee_month: fields.annualFee && fields.annualMonth ? Number(fields.annualMonth) : null,
    late_fee: money(fields.lateFee),
    cash_advance_fee_percent: readCardPercent(fields.cashFee, 'cashFee')!,
    reward_type: fields.reward,
    reward_rate: fields.reward === 'none' ? '0' : readCardPercent(fields.rewardRate, 'rewardRate')!,
  }
}

/** The parts of the limit in whole percent of a bar. What is used can be more than the limit itself. */
export function cardLimitParts(card: Pick<Card, 'used' | 'kept' | 'settings'>): { used: number; kept: number } {
  const limit = card.settings?.limit.amount ?? 0
  const used = percentOf(card.used.amount, limit)
  return { used, kept: Math.min(100 - used, percentOf(card.kept.amount, limit)) }
}

/** What a hint is about, for remembering that somebody said no to it: a yearly fee has no statement. */
export const suggestionKey = (suggestion: CardSuggestion, today: string): string => `${suggestion.kind}:${suggestion.statement_id ?? today.slice(0, 4)}`
