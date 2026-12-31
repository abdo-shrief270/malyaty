import type { ExchangeRate } from '#layers/currency/app/types/currency'
import * as shell from '../../../../tests/fixtures/data'
import { FakeApi, fail, noContent, ok, type FakeHandler } from '../../../../tests/support/fake-api'
import { currenciesIn, perDollar, today } from '../fixtures/currency'

// The routes of /packages/contracts/openapi/currency.yaml over one feed: a new rate every working day, the workspace's own
// rates in either direction, and eight decimals, rounded.

const step = 10n ** 8n
const steps = (value: string): bigint => {
  const [whole = '0', fraction = ''] = value.split('.')
  return BigInt(whole + fraction.padEnd(8, '0'))
}
const divided = (above: string, below: string): string => {
  const digits = String((2n * steps(above) * step + steps(below)) / (2n * steps(below))).padStart(9, '0')
  return `${digits.slice(0, -8)}.${digits.slice(-8)}`
}

interface Own {
  on: string
  base: string
  quote: string
  rate: string
}

export class CurrencyApi extends FakeApi {
  own: Own[] = []
  feed = { ...perDollar }
  /** Currencies the feed stopped having on a day: their last rate is of then. */
  lastSeen: Record<string, string> = { SYP: '2026-12-15' }
  isOff = false

  constructor(keys: string[] = ['multi_currency.view', 'multi_currency.manage']) {
    super()
    for (const workspace of [shell.ids.personal, shell.ids.shop]) {
      const before = this.capabilities[workspace]!
      this.capabilities[workspace] = { ...before, permissions: [...before.permissions, ...keys] }
    }
    const on = (answer: FakeHandler): FakeHandler => (request, params) => (this.isOff ? fail(403, 'module_disabled') : answer(request, params))
    const badDay = (day: string | null) => (day && (day > today || day < '2000-01-01') ? fail(422, 'validation_failed', { fields: { on: ['Choose a day until today.'] } }) : null)

    this.on('GET', '/currencies', ({ headers }) => (this.user ? ok({ data: currenciesIn(headers['accept-language'] ?? 'en') }) : fail(401, 'unauthenticated')))
    this.on('GET', '/exchange-rates', on(({ query }) => {
      const day = query.get('on') ?? today
      return badDay(day) ?? ok({ data: this.rates(day), meta: { on: day, base_currency: 'EGP' } })
    }))
    this.on('PUT', '/exchange-rates/override', on(({ body }) => {
      const { base, quote, rate, on: day } = body as unknown as Own
      if (base !== 'EGP' && quote !== 'EGP') return fail(422, 'validation_failed', { fields: { quote: ['One of the two currencies must be the base currency of the workspace, EGP.'] } })
      const without = this.own.filter((item) => item.on !== day || ![item.base, item.quote].includes(base === 'EGP' ? quote : base))
      this.own = [...without, { on: day, base, quote, rate }]
      return badDay(day) ?? ok({ data: { base, quote, rate: divided(rate, '1'), rate_on: day, source: 'override', provider: null, derived: false } })
    }))
    this.on('DELETE', '/exchange-rates/override', on(({ query }) => {
      const pair = [query.get('base'), query.get('quote')]
      const found = this.own.find((item) => item.on === query.get('on') && pair.includes(item.base) && pair.includes(item.quote))
      if (!found) return fail(404, 'not_found')
      this.own = this.own.filter((item) => item !== found)
      return noContent()
    }))
  }

  rates(on: string): ExchangeRate[] {
    // No new rates at the weekend, and none at all before 2010.
    const weekday = new Date(`${on}T00:00:00Z`).getUTCDay()
    const published = new Date(Date.parse(`${on}T00:00:00Z`) - (weekday === 0 ? 2 : weekday === 6 ? 1 : 0) * 86_400_000).toISOString().slice(0, 10)
    return currenciesIn('en').flatMap(({ code }): ExchangeRate[] => {
      if (code === 'EGP') return []
      const own = this.own.find((item) => item.on === on && [item.base, item.quote].includes(code))
      if (own) {
        const derived = own.base === 'EGP'
        return [{ base: code, quote: 'EGP', rate: derived ? divided('1', own.rate) : divided(own.rate, '1'), rate_on: on, source: 'override', provider: null, derived }]
      }
      const value = this.feed[code]
      if (!value || on < '2010-01-01') return []
      const last = this.lastSeen[code]
      return [{ base: code, quote: 'EGP', rate: divided(this.feed.EGP!, value), rate_on: last && last < published ? last : published, source: 'feed', provider: 'frankfurter', derived: code !== 'USD' }]
    })
  }
}

/** A member who may only look. */
export const viewer = (): CurrencyApi => new CurrencyApi(['multi_currency.view'])
