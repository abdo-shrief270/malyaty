import type { Money } from '~/types/api'
import { readNumber } from '../../../currency/app/utils/decimals'
import type { LoanMethod, PlanKind, PlanTerms, ScheduledDirection, ScheduledItem, ScheduledKind, ScheduleInput, SchedulePreview } from '../types/scheduled'

// What is paid in parts: a loan, instalments and a gam'eya (packages/contracts/openapi/scheduled.yaml).

/** What somebody chooses in the form. On a credit card instalments are a kind of their own, which the account says. */
export const planChoices = ['loan', 'installment', 'gameya'] as const satisfies readonly PlanKind[]

/** The most payments there can be, those of before included. */
export const MAX_PAYMENTS = 600

export const isPlanKind = (kind: ScheduledKind): kind is PlanKind => kind === 'card_installment' || (planChoices as readonly string[]).includes(kind)
/** It is recorded in categories of its own, so there is none to choose. */
export const hasOwnCategories = (kind: ScheduledKind): boolean => kind === 'loan' || kind === 'gameya'

/** A purchase that is on a card already. */
export interface CardPurchase {
  id: string
  title: string
  day: string
  amount: Money
}

/** The fields of a form about something paid in parts, beside the name and the account. */
export interface PlanFields {
  /** Of a loan: borrowed goes out, lent comes back in. */
  way: ScheduledDirection
  principal: number | null
  rate: string
  method: LoanMethod
  /** The whole price, which only helps to work out a payment: the API has no place for it. */
  price: number | null
  amount: number | null
  count: number | null
  before: number | null
  turn: number | null
  fee: number | null
  /** What is on the card already is paid in parts from now on. */
  usesPurchase: boolean
  purchase: CardPurchase | null
}

export const planFieldsOf = (item: ScheduledItem | null): Omit<PlanFields, 'amount'> => ({
  way: item?.plan?.loan ? item.direction : 'outflow',
  principal: item?.plan?.loan?.principal.amount ?? null,
  rate: item?.plan?.loan?.annual_rate ?? '',
  method: item?.plan?.loan?.method ?? 'reducing',
  price: null,
  count: item?.plan?.count ?? null,
  before: item?.plan?.paid_before ?? 0,
  turn: item?.plan?.gameya?.turn ?? null,
  fee: item?.plan?.fee?.amount ?? null,
  usesPurchase: false,
  purchase: null,
})

/** One of the same payments something is divided into: the whole minor units, as the API divides. The last one takes the rest. */
export const evenPart = (whole: number, count: number): number => Number(BigInt(whole) / BigInt(count))

/** A percentage as the API takes it (`18.5`), read as people type it. Null when it is none, or has more decimals or digits. */
export function readDecimalPercent(text: string, decimals: number): string | null {
  const typed = readNumber(text.replace(/[%٪]/g, ''))
  if (!typed || typed.negative || typed.whole.length > 3) return null
  const fraction = typed.fraction.replace(/0+$/, '')
  if (fraction.length > decimals) return null
  return fraction ? `${typed.whole}.${fraction}` : typed.whole
}

/** The terms of a request, of complete fields. */
export function planTerms(kind: PlanKind, fields: PlanFields, currency: string): PlanTerms {
  const money = (amount: number): Money => ({ amount, currency })
  const before = fields.before ?? 0
  const purchase = kind === 'card_installment' && fields.usesPurchase ? fields.purchase : null
  if (kind === 'loan') return { direction: fields.way, loan: { principal: money(fields.principal!), annual_rate: readDecimalPercent(fields.rate, 4)!, method: fields.method }, paid_before: before }
  return {
    amount: money(purchase ? evenPart(purchase.amount.amount, fields.count!) : fields.amount!),
    paid_before: before,
    ...(kind === 'gameya' ? { turn: fields.turn! } : {}),
    // It comes with the first payment, so there is none once that one is paid.
    ...(kind === 'card_installment' ? { fee: fields.fee && !before ? money(fields.fee) : null } : {}),
  }
}

/** The days that are still to come. Terms nobody touched keep the schedule as it is, also one that ends on a day. */
export function planSchedule(item: ScheduledItem | null, fields: PlanFields, rhythm: Pick<ScheduleInput, 'frequency' | 'interval'>, startsOn: string): ScheduleInput {
  const before = fields.before ?? 0
  const own = item?.schedule
  const isSame = !!own && own.starts_on === startsOn && own.frequency === rhythm.frequency && own.interval === rhythm.interval && item.plan?.count === fields.count && item.plan.paid_before === before
  return { ...rhythm, starts_on: startsOn, ends_on: isSame ? own.ends_on : null, total_occurrences: isSame ? own.total_occurrences : (fields.count ?? 0) - before }
}

/**
 * The payments of something whose whole is known: the last one takes what the others leave over. The preview of the API knows only
 * the regular payment.
 */
export function withWholePrice(preview: SchedulePreview, whole: number, count: number): SchedulePreview {
  const { plan } = preview
  if (!plan) return preview
  const each = evenPart(whole, count)
  const last = whole - each * (count - 1)
  const rest = last - each
  if (!rest) return preview
  const more = (money: Money): Money => ({ ...money, amount: money.amount + rest })
  return {
    ...preview,
    plan: {
      ...plan,
      total: more(plan.total),
      payments: plan.payments.map((payment) => (payment.number === count ? { ...payment, amount: more(payment.amount), principal: payment.principal && more(payment.principal) } : payment)),
    },
  }
}
