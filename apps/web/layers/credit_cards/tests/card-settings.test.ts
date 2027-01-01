import { describe, expect, it } from 'vitest'
import { cardFieldsOf, cardLimitParts, cardSettingsInput, readCardDay, readCardPercent, suggestionKey } from '../app/utils/card-settings'
import * as data from './fixtures/cards'

describe('what the bank agreed on', () => {
  it('comes through the form as it was', () => {
    for (const settings of [data.settings(), data.settings({ reward_type: 'cashback', reward_rate: '1.2345', annual_fee: data.egp(0), annual_fee_month: null })]) expect(cardSettingsInput(cardFieldsOf(settings), 'EGP')).toEqual(settings)
  })
  it('is zero where nothing is written, and forgets the month of a fee there is none of', () => {
    const fields = { ...cardFieldsOf(null), limit: 100, statementDay: '٣١', dueDay: '5', annualMonth: '3' }
    expect(cardSettingsInput(fields, 'KWD')).toEqual({
      limit: { amount: 100, currency: 'KWD' }, statement_day: 31, due_day: 5, min_payment_percent: '5', monthly_interest_rate: '0', annual_fee: { amount: 0, currency: 'KWD' }, annual_fee_month: null,
      late_fee: { amount: 0, currency: 'KWD' }, cash_advance_fee_percent: '0', reward_type: 'none', reward_rate: '0',
    })
  })
  it('has the percentages the API takes', () => {
    expect(readCardPercent('', 'interest')).toBe('0')
    expect(readCardPercent('', 'least')).toBeNull()
    expect(readCardPercent('0', 'least')).toBeNull()
    expect(readCardPercent('100', 'least')).toBe('100')
    expect(readCardPercent('100', 'interest')).toBeNull()
    expect(readCardPercent('3.255', 'cashFee')).toBeNull()
  })
  it('has days of a month', () => expect(['1', '31', '0', '32', '1.5', 'x'].map(readCardDay)).toEqual([1, 31, null, null, null, null]))
})

describe('the bar of the limit', () => {
  const of = (used: number, kept: number) => cardLimitParts({ used: data.egp(used), kept: data.egp(kept), settings: data.settings({ limit: data.egp(1000) }) })
  it('has whole percents', () => expect(of(168, 360)).toEqual({ used: 16, kept: 36 }))
  it('is never longer than it is', () => expect([of(900, 360), of(1200, 360)]).toEqual([{ used: 90, kept: 10 }, { used: 100, kept: 0 }]))
})

it('asks about a yearly fee again the year after', () => {
  const [interest, annual] = data.suggestions
  expect(suggestionKey(interest!, '2026-12-22')).toBe(`interest:${data.ids.november}`)
  expect(suggestionKey(annual!, '2026-12-22')).not.toBe(suggestionKey(annual!, '2027-01-02'))
})
