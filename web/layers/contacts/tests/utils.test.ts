import { describe, expect, it } from 'vitest'
import { changedFields, emailHref, followRecord, isDueDay, owedAfter, phoneHref } from '../app/utils/contacts'

describe('phoneHref', () => {
  it.each([
    ['0100 123 4567', 'tel:01001234567'],
    ['+20 (100) 123-4567', 'tel:+201001234567'],
    ['0100 123 4567 / 02 1234567', 'tel:01001234567'],
    ['2700 x12', 'tel:2700'],
    ['*100#', 'tel:*100%23'],
    ['ask Mona', null],
    ['12', null],
  ])('%s', (phone, href) => expect(phoneHref(phone)).toBe(href))
})

it('emailHref lets nothing in the address add to the letter', () => {
  expect(emailHref('mona@example.com')).toBe('mailto:mona@example.com')
  expect(emailHref('mona?bcc=x@example.com')).toBe('mailto:mona%3Fbcc%3Dx@example.com')
})

it('isDueDay knows the days the API takes', () => {
  expect(['2026-12-22', '1900-01-01', '2200-12-31'].every(isDueDay)).toBe(true)
  expect(['', '0002-12-22', '2201-01-01', '2026-12'].some(isDueDay)).toBe(false)
})

it('owedAfter counts from all that is owed, and only what counts', () => {
  const egp = (amount: number) => ({ amount, currency: 'EGP' })
  const due = { remaining: egp(45050), waiting: egp(10000) }
  expect(owedAfter(due, 5000, true)).toEqual({ remaining: egp(40050), waiting: egp(10000) })
  expect(owedAfter(due, 35050, true)).toEqual({ remaining: egp(10000), waiting: egp(10000) })
  expect(owedAfter(due, 5000, false)).toEqual({ remaining: egp(45050), waiting: egp(15000) })
  expect(owedAfter({ ...due, waiting: egp(0) }, 45050, true).remaining).toEqual(egp(0))
})

describe('a form over a record', () => {
  it('sends what is different, whatever is in it', () => {
    const saved = { title: 'Dinner', amount: { amount: 5, currency: 'EGP' }, day: null as string | null }
    expect(changedFields({ ...saved, amount: { amount: 5, currency: 'EGP' } }, saved)).toEqual({})
    expect(changedFields({ ...saved, amount: { amount: 5, currency: 'USD' }, day: '2026-12-22' }, saved)).toEqual({ amount: { amount: 5, currency: 'USD' }, day: '2026-12-22' })
  })

  it('takes over what somebody else changed, and keeps what was typed', () => {
    const draft = { title: 'Typed', notes: '' }
    followRecord(draft, { title: 'Before', notes: '' }, { title: 'Now', notes: 'New' })
    expect(draft).toEqual({ title: 'Typed', notes: 'New' })
  })
})
