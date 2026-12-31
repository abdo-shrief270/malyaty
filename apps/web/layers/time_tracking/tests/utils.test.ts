import { describe, expect, it } from 'vitest'
import { readDuration, timeDays, unbilledByProject } from '../app/utils/time'
import * as data from './fixtures/time'

describe('time as it is typed', () => {
  it.each([['3', '30', 210], ['', '45', 45], ['2', '', 120], ['', '90', 90], ['٣', '٣٠', 210], ['24', '0', 1440]])('%s h %s min is %i minutes', (hours, minutes, all) => {
    expect(readDuration(hours, minutes)).toEqual({ minutes: all, problem: null })
  })
  it.each([['', '', 'missing'], ['0', '0', 'missing'], ['1.5', '', 'hours'], ['-1', '', 'hours'], ['1', '60', 'minutes'], ['1', 'x', 'minutes'], ['24', '1', 'long'], ['', '1441', 'long']])('%s h %s min is refused: %s', (hours, minutes, problem) => {
    expect(readDuration(hours, minutes)).toEqual({ minutes: null, problem })
  })
})

describe('entries by day', () => {
  it('adds up each day, but not one that may go on', () => {
    expect(timeDays(data.entries, false).map(({ day, minutes }) => [day, minutes])).toEqual([['2026-12-22', 255], ['2026-12-20', 180], ['2026-12-19', 60], ['2026-12-14', 90]])
    expect(timeDays(data.entries, true).at(-1)!.minutes).toBeNull()
  })
  it('knows how much each project has', () => {
    expect(unbilledByProject(data.entries.filter((entry) => entry.billable && !entry.is_invoiced)).map(({ name, minutes }) => [name, minutes])).toEqual([['Website redesign', 300], ['Menu app', 180]])
  })
})
