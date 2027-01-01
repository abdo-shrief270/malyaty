import { describe, expect, it } from 'vitest'
import { addBudgetMonths, budgetMonthDays, budgetMonthName, isBudgetMonth } from '#layers/budgets/app/utils/budget-months'
import { commonSwitch, followPlan, limitRows, newPlanRow, suggestedRows, thresholdsWith } from '#layers/budgets/app/utils/budget-plan'
import { percentPart, readWholePercent, standingOf, sumUnits, toSpend, usedPart } from '#layers/budgets/app/utils/budget-usage'
import * as data from './fixtures/budgets'
import { BudgetsApi } from './support/budgets-api'

const LARGE = Number.MAX_SAFE_INTEGER
const rows = () => limitRows(new BudgetsApi().status(data.month).budgets)

describe('months', () => {
  it('goes over the end of a year, and knows the days of a month', () => {
    expect(addBudgetMonths('2026-12', 1)).toBe('2027-01')
    expect(addBudgetMonths('2027-01', -13)).toBe('2025-12')
    expect(budgetMonthDays('2028-02')).toEqual({ from: '2028-02-01', to: '2028-02-29' })
  })
  it('reads an address typed by hand', () => {
    expect(['2026-12', '2026-13', '2026-1', '1899-12', 'x', ''].map(isBudgetMonth)).toEqual([true, false, false, false, false, false])
  })
  it('has its name in both languages, with Western digits', () => {
    expect([budgetMonthName('2027-01', 'en'), budgetMonthName('2027-01', 'ar')]).toEqual(['January 2027', 'يناير 2027'])
  })
})

describe('what a budget comes to', () => {
  it('adds the largest amounts without losing a unit', () => {
    expect(sumUnits(LARGE, -1)).toBe(LARGE - 1)
    expect([sumUnits(LARGE, 5), sumUnits(-LARGE, -5), sumUnits()]).toEqual([LARGE, -LARGE, 0])
    expect(toSpend(data.usage(100, 0, -300)).amount).toBe(-200)
    expect(percentPart(LARGE, 100)).toBe(LARGE)
    expect(percentPart(2_200_001, 50)).toBe(1_100_000)
  })
  it('fills the bar by the percent of the API, never beyond its end', () => {
    expect([data.usage(200, 100), data.usage(100, 250), data.usage(0, 0), data.usage(0, 5), data.usage(100, 0, -100)].map(usedPart)).toEqual([50, 100, 0, 100, 0])
  })
  it('says how it stands', () => {
    expect(standingOf(data.usage(100, 120), [80, 100])).toBe('over')
    expect(standingOf(data.usage(100, 100), [80, 100])).toBe('used')
    expect(standingOf(data.usage(100, 85), [80])).toBe('near')
    expect(standingOf(data.usage(100, 20), [])).toBe('fine')
    expect(standingOf(data.usage(0, 0), [])).toBe('fine')
  })
  it('reads whole percents in any digits', () => {
    expect(['50', '٣٠', '20%', '20.0', '33.3', '101', '-5', '', 'x'].map(readWholePercent)).toEqual([50, 30, 20, 20, null, null, null, null, null])
  })
})

describe('a plan while somebody types', () => {
  it('starts with the main categories money went to', () => {
    expect(suggestedRows(data.allCategories, new Map([[data.ids.school, 1], ['01jcat00000000000000000002', 1]])).map((row) => row.category.name)).toEqual(['School'])
    expect(suggestedRows(data.allCategories, null)).toHaveLength(6)
  })
  it('keeps what else an alert was set to', () => {
    expect(thresholdsWith({ thresholds: [50, 80, 100] }, false, null)).toEqual([50, 100])
    expect(thresholdsWith({ thresholds: [] }, true, true)).toEqual([80, 100])
  })
  it('knows when the limits are not all set the same', () => {
    const all = rows()
    expect(commonSwitch(all, (row) => row.rollover, true)).toBe(false)
    all[0]!.rollover = true
    expect(commonSwitch(all, (row) => row.rollover, true)).toBeNull()
    expect(commonSwitch([newPlanRow(data.planned[0]!)], (row) => row.rollover, true)).toBe(true)
  })
  it('takes over a newer answer, except where something was typed', () => {
    const [typed, untouched, removed, gone] = rows()
    typed!.amount = 5
    const list = [typed!, untouched!, gone!]
    const now = rows().slice(0, 3).map((row) => ({ ...row, amount: 900, saved: 900 }))
    const added = followPlan(list, [removed!], [...now, { ...newPlanRow(data.planned[6]!), amount: 7, saved: 7 }])
    expect(added.map((row) => row.category.name)).toEqual(['Gifts'])
    expect(list.map((row) => [row.category.name, row.amount, row.saved])).toEqual([
      ['Weekly groceries', 5, 900],
      ['Eating out', 900, 900],
      ['School', null, null],
      ['Gifts', 7, 7],
    ])
  })
})
