import { describe, expect, it } from 'vitest'
import { formatBytes, formatCount, formatDate, formatDateTime, formatDuration, initial } from '../../app/utils/format'
import { currencyChoices, timezoneChoices, withCurrent } from '../../app/utils/intl-lists'

describe('format', () => {
  it('uses Western digits in Arabic too', () => {
    expect(formatCount(12400, 'ar')).toBe('12,400')
    expect(formatDate('2026-12-28', 'ar')).toBe('28 ديسمبر 2026')
    expect(formatBytes(1536, 'ar')).toMatch(/1\.5/)
  })

  it('says nothing at all in megabytes, not in bytes', () => {
    expect(formatBytes(0, 'en')).toBe('0 MB')
    expect(formatBytes(0, 'ar')).not.toContain('بايت')
    expect(formatBytes(12, 'en')).toBe('12 byte')
  })

  it('does not shift a business date by any timezone, and shifts a timestamp', () => {
    expect(formatDate('2026-12-28', 'en', 'America/Los_Angeles')).toBe('28 Dec 2026')
    expect(formatDate('2026-12-28T23:30:00Z', 'en', 'Africa/Cairo')).toBe('29 Dec 2026')
    expect(formatDateTime('2026-12-28T23:30:00Z', 'en', 'Africa/Cairo')).toContain('01:30')
  })

  it('shows nothing for a missing or broken value', () => {
    expect([formatDate(null, 'en'), formatDate('nope', 'en'), formatDateTime(undefined, 'en')]).toEqual(['', '', ''])
  })

  it('counts down in minutes, and in hours when there are any', () => {
    expect([formatDuration(65), formatDuration(3661), formatDuration(-3)]).toEqual(['1:05', '1:01:01', '0:00'])
  })

  it('takes the first letter, whatever the script', () => {
    expect([initial(' sara'), initial('عبده'), initial(''), initial(null)]).toEqual(['S', 'ع', '?', '?'])
  })
})

describe('choices', () => {
  it('names currencies, and keeps a saved value the browser does not list', () => {
    expect(currencyChoices('en').find((choice) => choice.value === 'EGP')?.label).toBe('EGP · Egyptian Pound')
    expect(timezoneChoices().some((choice) => choice.value === 'Africa/Cairo')).toBe(true)
    expect(withCurrent([{ value: 'a', label: 'A' }], 'b')[0]).toEqual({ value: 'b', label: 'b' })
    expect(withCurrent([{ value: 'a', label: 'A' }], 'a')).toHaveLength(1)
  })
})
