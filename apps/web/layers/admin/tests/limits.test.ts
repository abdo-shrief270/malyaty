import { describe, expect, it } from 'vitest'
import { isolate } from '../app/utils/isolate'
import { parseCount, parseSize, splitSize } from '../app/utils/limits'
import { adminSectionOf } from '../app/utils/sections'

describe('limits', () => {
  it('reads whole numbers only, 0 included', () => {
    expect(parseCount('0')).toBe(0)
    expect(parseCount(' 1200 ')).toBe(1200)
    expect(parseCount('١٢٠')).toBe(120)
    for (const text of ['', '-1', '1.5', '1,200', '1e3', 'ten', '99999999999999999999']) expect(parseCount(text)).toBeNull()
  })

  it('turns a size into whole bytes', () => {
    expect(parseSize('1.5', 'gigabyte')).toBe(1610612736)
    expect(parseSize('٢٫٥', 'kilobyte')).toBe(2560)
    expect(parseSize('0', 'terabyte')).toBe(0)
    expect(Number.isInteger(parseSize('0.1', 'megabyte'))).toBe(true)
    for (const text of ['', '-1', '1,5', '.']) expect(parseSize(text, 'megabyte')).toBeNull()
  })

  it.each([0, 1, 1000, 1023, 1024, 1536, 157286400, 1073741824, 1610612736, 10737418241, 5497558138880])('shows %i bytes so that saving gives the same number', (bytes) => {
    const { text, unit } = splitSize(bytes)
    expect(parseSize(text, unit)).toBe(bytes)
  })

  it('says a size in MB and GB alone without losing a byte', () => {
    const units = ['megabyte', 'gigabyte'] as const
    expect(splitSize(1610612736, units)).toEqual({ text: '1.5', unit: 'gigabyte' })
    for (const bytes of [52428800, 1048577, 1000]) {
      const { text, unit } = splitSize(bytes, units)
      expect(unit).toBe('megabyte')
      expect(parseSize(text, unit)).toBe(bytes)
    }
  })

  it('picks a unit people read', () => {
    expect(splitSize(157286400)).toEqual({ text: '150', unit: 'megabyte' })
    expect(splitSize(1610612736)).toEqual({ text: '1.5', unit: 'gigabyte' })
    expect(splitSize(1000)).toEqual({ text: '1000', unit: 'byte' })
  })
})

describe('sections and names', () => {
  it('knows the section of a path in both languages', () => {
    expect(adminSectionOf('/admin/audit-log')).toBe('audit_log')
    expect(adminSectionOf('/en/admin/users/1')).toBe('users')
    expect(adminSectionOf('/admin')).toBeNull()
    expect(adminSectionOf('/admin/usersx')).toBeNull()
  })

  it('isolates a name, and nothing when there is none', () => {
    expect(isolate('Sara')).toBe('\u2068Sara\u2069')
    expect(isolate(null)).toBe('')
  })
})
