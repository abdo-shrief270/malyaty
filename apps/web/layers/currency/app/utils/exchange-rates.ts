import type { ExchangeRate, PairRate } from '../types/currency'
import { divide, formatDecimal, pointAt, readNumber, trimZeros } from './decimals'

// Exchange rates for show. The API's rate is a decimal string with eight decimals, rounded; everything here works on
// its digits. Nothing of it may become an amount that is stored: converting is the API's work.

/** Between these the API takes a rate (packages/contracts/openapi/currency.yaml). */
export const RATE_DECIMALS = 8
const MAX_RATE = 100_000_000n * 10n ** BigInt(RATE_DECIMALS)
/** The first day the API knows. */
export const FIRST_RATE_DAY = '2000-01-01'

/** `54.23` as 5423000000 steps of 0.00000001. */
function steps(rate: string): bigint {
  const [whole = '0', fraction = ''] = rate.split('.')
  return BigInt(whole + fraction.slice(0, RATE_DECIMALS).padEnd(RATE_DECIMALS, '0'))
}

export type RateProblem = 'number' | 'zero' | 'decimals' | 'large'

/** What somebody typed as a rate, as the string the API takes, or why it takes none. */
export function readRate(text: string): { rate: string; problem: null } | { rate: null; problem: RateProblem } {
  const number = readNumber(text)
  // Zeros at the end say nothing in a rate.
  const typed = number && { ...number, fraction: number.fraction.replace(/0+$/, '') }
  const refused = (problem: RateProblem) => ({ rate: null, problem })
  if (!typed) return refused('number')
  if (typed.fraction.length > RATE_DECIMALS) return refused('decimals')
  const rate = typed.fraction ? `${typed.whole}.${typed.fraction}` : typed.whole
  if (typed.negative || steps(rate) === 0n) return refused('zero')
  if (typed.whole.length > 9 || steps(rate) > MAX_RATE) return refused('large')
  return { rate, problem: null }
}

/**
 * The same rate the other way round. A rate is rounded to eight decimals, so a tiny one leaves room for several
 * answers: 0.00001117 is anything from 1/89,485 to 1/89,566. The one with the fewest digits is taken, 89,500, which is
 * the number somebody typed or a bank wrote, not 89,525.51. `approximate` when there was room for more than the last
 * digits to differ.
 */
export function invertRate(rate: string): { rate: string; approximate: boolean } {
  const n = steps(rate)
  if (n <= 0n) throw new TypeError('A rate is above zero.')
  // From hundreds of millions down to as many decimals as it takes: the first that lies between 1/(n + 1/2) and
  // 1/(n - 1/2).
  for (let decimals = -RATE_DECIMALS; ; decimals++) {
    const one = 10n ** BigInt(RATE_DECIMALS + decimals)
    const candidate = divide(one, n)
    if (candidate > 0n && candidate * (2n * n + 1n) >= 2n * one && candidate * (2n * n - 1n) <= 2n * one) {
      return { rate: pointAt(candidate, decimals), approximate: n < 100_000n }
    }
  }
}

/** 1 divided by a number that is exact, such as one being typed. */
export function invertExact(rate: string): string {
  return pointAt(divide(10n ** 24n, steps(rate)), 16)
}

/** "1 `unit` = `number` `currency`". */
export interface RateSide {
  unit: string
  currency: string
  /** The digits alone, to put into a field. */
  rate: string
  /** For show: grouped, with as many decimals as say something. */
  number: string
  approximate: boolean
}

/**
 * A rate said both ways round, the way people say it first: as it was typed when it is the workspace's own, else with
 * the number that is not below 1 ("1 USD = 89,500 LBP", not "1 LBP = 0.00001117 USD").
 */
export function rateSides(rate: Pick<PairRate, 'base' | 'quote' | 'rate' | 'derived' | 'source'> & { approximate?: boolean }): [RateSide, RateSide] {
  const own = rate.source === 'override'
  const turned = invertRate(rate.rate)
  const given: RateSide = {
    unit: rate.base,
    currency: rate.quote,
    rate: trimZeros(rate.rate),
    number: formatDecimal(rate.rate, own && !rate.derived ? 'all' : 'sensible'),
    approximate: rate.approximate ?? false,
  }
  const other: RateSide = {
    unit: rate.quote,
    currency: rate.base,
    rate: turned.rate,
    number: formatDecimal(turned.rate, own && rate.derived ? 'all' : 'sensible'),
    approximate: turned.approximate,
  }
  const givenFirst = own ? !rate.derived : steps(rate.rate) >= 10n ** BigInt(RATE_DECIMALS)
  return givenFirst ? [given, other] : [other, given]
}

/** Whether one is at least three times the other: more likely the wrong way round, or a slip, than a price. */
export function farApart(a: string, b: string): boolean {
  const [low, high] = [steps(a), steps(b)].sort((x, y) => (x < y ? -1 : 1)) as [bigint, bigint]
  return high >= 3n * low
}

/** 1 divided by the rate, at the eight decimals the API keeps. */
const rounded = (rate: string): string => pointAt(divide(10n ** BigInt(2 * RATE_DECIMALS), steps(rate)), RATE_DECIMALS)

/** The row of a list against `base` turned round, as the API would give it for the opposite direction. */
function turnRound(row: ExchangeRate): PairRate {
  const { rate, approximate } = invertRate(row.rate)
  const fits = (rate.split('.')[1] ?? '').length <= RATE_DECIMALS
  return { base: row.quote, quote: row.base, rate: fits ? rate : rounded(row.rate), rate_on: row.rate_on, source: row.source, derived: row.source === 'override' ? !row.derived : true, approximate }
}

/** A saved rate as a row of the list, which has the workspace's base currency on the right. */
export function asRowAgainst(base: string, saved: ExchangeRate): ExchangeRate {
  if (saved.quote === base) return saved
  return { ...saved, base: saved.quote, quote: saved.base, rate: rounded(saved.rate), derived: !saved.derived }
}

/**
 * What one `from` is in `to`, out of the rates of a day against `base`. Null when that is not known. Between two
 * foreign currencies only the feed counts: a rate the workspace set is for its own pair, and the feed's, which counts
 * for the others, is not in the list then.
 */
export function pairRate(day: { on: string; base: string; rates: ExchangeRate[] }, from: string, to: string): PairRate | null {
  if (from === to) return { base: from, quote: to, rate: '1', rate_on: day.on, source: 'same', derived: false, approximate: false }
  const row = (code: string) => day.rates.find((item) => item.base === code)
  if (to === day.base) {
    const found = row(from)
    return found ? { base: from, quote: to, rate: trimZeros(found.rate), rate_on: found.rate_on, source: found.source, derived: found.derived, approximate: false } : null
  }
  if (from === day.base) {
    const found = row(to)
    return found ? turnRound(found) : null
  }
  const [a, b] = [row(from), row(to)]
  if (!a || !b || a.source === 'override' || b.source === 'override') return null
  const rate = divide(steps(a.rate) * 10n ** BigInt(RATE_DECIMALS), steps(b.rate))
  if (rate === 0n) return null
  return {
    base: from,
    quote: to,
    rate: pointAt(rate, RATE_DECIMALS),
    rate_on: a.rate_on < b.rate_on ? a.rate_on : b.rate_on,
    source: 'feed',
    derived: true,
    approximate: [a, b].some((item) => steps(item.rate) < 100_000n),
  }
}

/** The date it is now in a timezone, `YYYY-MM-DD`. */
export function todayIn(timeZone: string | undefined, now = new Date()): string {
  const parts = (zone?: string) => new Intl.DateTimeFormat('en-CA', { timeZone: zone, calendar: 'gregory', numberingSystem: 'latn', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(now)
  let found
  try {
    found = parts(timeZone)
  } catch {
    // A timezone this browser does not know: the API has the last word about the day anyway.
    found = parts()
  }
  const part = (type: string) => found.find((item) => item.type === type)?.value
  return `${part('year')}-${part('month')}-${part('day')}`
}
