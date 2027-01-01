import { describe, expect, it } from 'vitest'
import { currenciesOf, draftOf, draftOfTemplate, emptyDraft, entryChanges, entryInput, followDraft, leftToSplit, newLine, sameDraft, templatePayload } from '../app/utils/entry-draft'
import { dayBefore, groupByDay, isEntryDay, shownStatus, transferSides, unitCost } from '../app/utils/transactions'
import * as data from './fixtures/transactions'

const { ids } = data
const find = (id: string) => data.transactions.find((item) => item.id === id)!

describe('the list', () => {
  it('has the days in their order, each once', () => {
    expect(groupByDay(data.transactions).map(({ day, transactions }) => [day, transactions.length])).toEqual([['2027-01-01', 1], ['2026-12-22', 3], ['2026-12-21', 2], ['2026-12-20', 3], ['2026-12-15', 1]])
  })

  it('knows the day before, also over the end of a year', () => {
    expect(dayBefore('2027-01-01')).toBe('2026-12-31')
  })

  it('calls one that waits for its day planned', () => {
    expect(shownStatus({ status: 'pending', occurred_on: '2026-12-23' }, data.today)).toBe('planned')
    expect(shownStatus({ status: 'pending', occurred_on: data.today }, data.today)).toBe('pending')
    expect(shownStatus({ status: 'draft', occurred_on: '2026-12-23' }, data.today)).toBe('draft')
  })

  it('takes only days the API takes', () => {
    expect(['2026-12-22', '0002-01-01', '2026-1-1', ''].map(isEntryDay)).toEqual([true, false, false, false])
  })
})

describe('a transfer', () => {
  it('has the same two sides whichever of them is looked at', () => {
    expect(transferSides(find(ids.toSavings))).toEqual(transferSides(find(ids.inSavings)))
    expect(transferSides(find(ids.toSavings)).from.account?.name).toBe('Salary')
  })

  it('says what one unit cost, with the number that is not below one', () => {
    expect(unitCost(data.usd(10_000), data.egp(542_300))).toEqual({ unit: 'USD', currency: 'EGP', number: '54.23' })
    expect(unitCost(data.egp(542_300), data.usd(10_000))).toEqual({ unit: 'USD', currency: 'EGP', number: '54.23' })
    // Three decimals against two.
    expect(unitCost({ amount: 1_000, currency: 'KWD' }, data.egp(17_660))).toEqual({ unit: 'KWD', currency: 'EGP', number: '176.6' })
    expect(unitCost(data.egp(1), { amount: 999_999_999_999_999, currency: 'USD' })?.unit).toBe('EGP')
    expect(unitCost(data.egp(100), data.egp(100))).toBeNull()
  })
})

describe('splitting', () => {
  it('counts what is left exactly, also beyond what a number holds', () => {
    expect(leftToSplit(10_000, [{ amount: 6_000 }, { amount: null }])).toBe(4_000n)
    expect(leftToSplit(10_000, [{ amount: 6_000 }, { amount: 5_000 }])).toBe(-1_000n)
    expect(leftToSplit(1, [{ amount: 9_007_199_254_740_991 }, { amount: 9_007_199_254_740_991 }])).toBe(-18_014_398_509_481_981n)
    expect(leftToSplit(null, [{ amount: 1 }])).toBeNull()
  })
})

describe('what is sent', () => {
  it('gives a transfer one amount in one currency and two in two', () => {
    const draft = { ...emptyDraft('transfer'), account: 'a', to: 'b', amount: 100, received: 5_000 }
    expect(entryInput(draft, 'USD', 'EGP')).toMatchObject({ from_account_id: 'a', to_account_id: 'b', amount: data.usd(100), received: data.egp(5_000) })
    expect(entryInput(draft, 'USD', 'USD')).not.toHaveProperty('received')
    expect(entryInput(draft, 'USD', 'EGP')).not.toHaveProperty('type')
  })

  it('sends only what changed, and the money of a transfer together', () => {
    const saved = entryInput(draftOf(find(ids.lunch)), 'EGP', null)
    expect(entryChanges({ ...saved, description: 'Dinner' }, saved)).toEqual({ description: 'Dinner' })
    const move = entryInput(draftOf(find(ids.toSavings)), 'EGP', 'EGP')
    expect(entryChanges({ ...move, amount: data.egp(1) }, move)).toEqual({ from_account_id: move.from_account_id, to_account_id: move.to_account_id, amount: data.egp(1) })
  })

  it('keeps the note of a part that is alone', () => {
    const [, lamps] = draftOf(find(ids.market)).lines
    expect(entryInput({ ...draftOf(find(ids.market)), lines: [lamps!] }, 'EGP', null).lines).toEqual([{ id: lamps!.id, category_id: lamps!.category, note: 'Two lamps' }])
  })

  it('follows the record in what nobody touched, also inside a part that was touched', () => {
    const units = { project: 'p', costCenter: 'c', department: 'd' }
    const filled = { ...emptyDraft('expense'), lines: [newLine({ id: 'a', ...units }), newLine({ id: 'b', ...units })], branch: 'x' }
    const draft = { ...filled, lines: [{ ...filled.lines[0]!, note: 'Mine', department: 'other' }, { ...filled.lines[1]! }, newLine(units)] }
    followDraft(draft, filled, { ...filled, lines: [newLine({ id: 'a' }), newLine({ id: 'b', project: 'q' })], branch: null })
    expect(draft.branch).toBeNull()
    expect(draft.lines.map(({ note, project, costCenter, department }) => [note, project, costCenter, department])).toEqual([['Mine', undefined, undefined, 'other'], ['', 'q', undefined, undefined], ['', 'p', 'c', 'd']])
  })

  it('leaves out of a template what is open', () => {
    expect(templatePayload(emptyDraft('expense'), 'EGP', null)).toEqual({ type: 'expense' })
    const { payload } = data.templates[2]!
    expect(templatePayload(draftOfTemplate(payload, null, []), 'EGP', null)).toEqual(payload)
  })

  it('knows the currencies of accounts a template names and nobody sees', () => {
    expect(currenciesOf({ type: 'transfer', from_account_id: 'a', to_account_id: 'b', amount: data.usd(1), received: data.egp(50) })).toEqual({ a: 'USD', b: 'EGP' })
    expect(currenciesOf({ type: 'expense', account_id: 'a' })).toEqual({})
  })

  it('takes two empty forms for the same', () => {
    expect(sameDraft(emptyDraft('expense'), emptyDraft('expense'))).toBe(true)
    expect(sameDraft([newLine({ note: 'a' })], [newLine()])).toBe(false)
  })
})
