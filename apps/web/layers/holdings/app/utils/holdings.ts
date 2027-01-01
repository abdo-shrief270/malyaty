import type { Money } from '~/types/api'
import { divide, readNumber } from '../../../currency/app/utils/decimals'
import { daysBetween } from '../../../projects/app/utils/work'
import { MAX_ENTRY_AMOUNT } from '../../../transactions/app/utils/transactions'
import type { HoldingType, PayoutFrequency } from '../types/holdings'

// What a holding is and comes to, by the rules in /packages/contracts/openapi/holdings.yaml. What is worked out here is only shown while
// somebody types; the answer of the API takes its place.

export const GOLD_KARATS = [18, 21, 22, 24] as const

/** The choices of the form for something new; two of them stand for two types each. */
export const holdingGroups = ['gold', 'savings', 'vehicle', 'property', 'else'] as const
export type HoldingGroup = (typeof holdingGroups)[number]
export const typesOfGroup: Record<HoldingGroup, readonly HoldingType[]> = { gold: ['gold'], savings: ['certificate', 'deposit'], vehicle: ['vehicle'], property: ['property'], else: ['other', 'equipment'] }
export const groupOfHolding = (type: HoldingType): HoldingGroup => holdingGroups.find((group) => typesOfGroup[group].includes(type)) ?? 'else'
export const isHoldingType = (value: string): value is HoldingType => Object.values(typesOfGroup).flat().includes(value as HoldingType)
export const isSavingsHolding = (type: HoldingType): boolean => type === 'certificate' || type === 'deposit'

const icons: Record<'accounts' | HoldingType, string> = { accounts: 'wallet', gold: 'gem', certificate: 'landmark', deposit: 'landmark', vehicle: 'car', property: 'house', equipment: 'wrench', other: 'package' }
export const holdingIcon = (kind: string): string => icons[kind as HoldingType] ?? 'package'

/** The digits of a number as somebody types it, when it has no more of them than asked for: `12.5`. Null otherwise. */
function plainDecimal(text: string, whole: number, decimals: number): string | null {
  const typed = readNumber(text)
  if (!typed || typed.negative) return null
  const fraction = typed.fraction.replace(/0+$/, '')
  return typed.whole.length > whole || fraction.length > decimals ? null : typed.whole + (fraction ? `.${fraction}` : '')
}
/** Grams as the API takes them, above zero with up to four decimals. Null when what is typed is anything else. */
export function readGrams(text: string): string | null {
  const grams = plainDecimal(text, 7, 4)
  return grams && /[1-9]/.test(grams) ? grams : null
}
/** A yearly rate in percent as the API takes it. */
export const readReturnRate = (text: string): string | null => plainDecimal(text, 3, 4)

const units = (decimal: string): bigint => {
  const [whole = '0', fraction = ''] = decimal.split('.')
  return BigInt(whole + fraction.padEnd(4, '0'))
}
/** An amount that still is one: a result out of all bounds is none. */
const asAmount = (amount: bigint, currency: string): Money | null => (amount > 0n && amount <= BigInt(MAX_ENTRY_AMOUNT) ? { amount: Number(amount), currency } : null)

/** What gold costs: grams × the price of a gram, rounded half up. */
export const goldWorth = (grams: string, perGram: Money): Money | null => asAmount(divide(units(grams) * BigInt(perGram.amount), 10_000n), perGram.currency)

/** From the first day to the last in parts of a year: whole months when it is that, or else days. */
function termOf(first: string, last: string): [number, number] | null {
  if (!first || !last || last <= first) return null
  const months = (Number(last.slice(0, 4)) - Number(first.slice(0, 4))) * 12 + Number(last.slice(5, 7)) - Number(first.slice(5, 7))
  return months > 0 && addHoldingMonths(first, months) === last ? [months, 12] : [daysBetween(first, last), 365]
}
/** The same day some months on, or the last of a shorter month. */
export function addHoldingMonths(day: string, count: number): string {
  const [year, month] = [Number(day.slice(0, 4)), Number(day.slice(5, 7)) - 1 + count]
  const longest = new Date(Date.UTC(year, month + 1, 0)).getUTCDate()
  return new Date(Date.UTC(year, month, Math.min(Number(day.slice(8, 10)), longest))).toISOString().slice(0, 10)
}

const TIMES: Record<Exclude<PayoutFrequency, 'at_end'>, number> = { monthly: 12, quarterly: 4, yearly: 1 }

/** What a certificate or a deposit pays each time: simple interest, rounded half up. Null when something is missing for it. */
export function holdingPayoutOf({ put, rate, frequency, first, last }: { put: Money; rate: string; frequency: PayoutFrequency; first: string; last: string }): Money | null {
  const [parts, whole] = frequency === 'at_end' ? (termOf(first, last) ?? [0, 1]) : [1, TIMES[frequency]]
  return asAmount(divide(BigInt(put.amount) * units(rate) * BigInt(parts), BigInt(whole) * 1_000_000n), put.currency)
}
