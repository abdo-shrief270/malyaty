import { describe, expect, it } from 'vitest'

describe('what Claude costs, in words', () => {
  it('writes millionths as dollars', () => {
    expect([0, 41_800_000, 1_234_567_890, 12_081, 99_999, 995_000, 300].map((micros) => formatMicros(micros))).toEqual(['$0.00', '$41.80', '$1,234.57', '$0.012', '$0.100', '$1.00', '<$0.001'])
    expect([60_000_000, 62_500_000, 2000, 0].map(plainMicros)).toEqual(['60', '62.50', '0.002', '0'])
  })

  it('reads dollars as people type them', () => {
    expect(['60', ' $1,250.5 ', '٦٠٫٢٥', '0.01'].map(parseDollars)).toEqual([60_000_000, 1_250_500_000, 60_250_000, 10_000])
    expect(['', 'a lot', '1.234', '-5', '1e3'].map(parseDollars)).toEqual([null, null, null, null, null])
  })

  it('takes a comma for thousands only between groups of three', () => {
    expect(['1,000', '1,234,567', '١٬٠٠٠', '1 000', '١،٠٠٠٫٥', '\u200e1,000.50'].map(parseDollars)).toEqual([1_000_000_000, 1_234_567_000_000, 1_000_000_000, 1_000_000_000, 1_000_500_000, 1_000_500_000])
    expect(['7,5', '7,50', '7,', '٧،٥', '12,34', '1,0000', '1000,000', '0,500', '1,25,000', '1,000 000', '1.000,50'].map(parseDollars)).toEqual(Array(11).fill(null))
  })

  it('finds round steps for the axis', () => {
    expect(costTicks(2_840_000)).toEqual([0, 1_000_000, 2_000_000, 3_000_000])
    for (const most of [0, 1, 999, 7_000, 52_000, 480_000, 4_000_000, 333_000_000]) {
      const ticks = costTicks(most)
      expect(ticks.at(-1)).toBeGreaterThanOrEqual(most)
      expect(ticks.length).toBeGreaterThan(1)
      expect(ticks.length).toBeLessThanOrEqual(5)
    }
  })

  it('counts months in Cairo', () => {
    expect(cairoMonth(new Date('2026-12-31T21:59:00Z'))).toBe('2026-12')
    expect(cairoMonth(new Date('2026-12-31T22:00:00Z'))).toBe('2027-01')
    expect([monthBeside('2026-12', 1), monthBeside('2026-01', -1)]).toEqual(['2027-01', '2025-12'])
    expect([daysOfMonth('2026-02'), daysOfMonth('2026-12')]).toEqual([28, 31])
  })
})
