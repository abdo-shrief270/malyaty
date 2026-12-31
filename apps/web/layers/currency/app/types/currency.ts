// Shapes of /packages/contracts/openapi/currency.yaml. Keep them in step with the contract (tests/contract.test.ts).

export interface Currency {
  /** ISO 4217. */
  code: string
  /** In the language of the request. */
  name: string
  symbol: string
  /** Decimals of an amount in minor units: EGP 2, KWD 3, JPY 0. */
  minor_unit: number
}

/** One unit of `base` costs `rate` of `quote`. The rate is a decimal string: never read it into a float. */
export interface ExchangeRate {
  base: string
  quote: string
  rate: string
  /** The day the rate is of; before the day asked for when that day has none. */
  rate_on: string
  source: 'override' | 'feed'
  provider: string | null
  /** Calculated from the opposite direction, or from two rows of the feed. */
  derived: boolean
}

export interface ExchangeRateInput {
  on: string
  base: string
  quote: string
  rate: string
}

/** The rates of one day against the workspace's base currency. */
export interface RatesOfDay {
  on: string
  base: string
  rates: ExchangeRate[]
  loadedAt: number
}

/** The rate between any two currencies (useExchangeRate()). */
export interface PairRate extends Pick<ExchangeRate, 'base' | 'quote' | 'rate' | 'rate_on' | 'derived'> {
  /** `same`: a currency to itself, always 1. */
  source: ExchangeRate['source'] | 'same'
  /** Turned round from a rate with few digits: good for showing, a little off. */
  approximate: boolean
}
