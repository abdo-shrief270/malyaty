// Reading and writing the limits of a plan. A limit is a whole number that the API counts against; storage is
// bytes, typed in a unit people use.

export const SIZE_UNITS = ['byte', 'kilobyte', 'megabyte', 'gigabyte', 'terabyte'] as const
export type SizeUnit = (typeof SIZE_UNITS)[number]

const bytesIn = (unit: SizeUnit): number => 1024 ** SIZE_UNITS.indexOf(unit)

/** Arabic keyboards type ٠-٩ (or ۰-۹) and ٫: the same number. */
function westernDigits(text: string): string {
  return text
    .trim()
    .replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - 0x0660))
    .replace(/[۰-۹]/g, (digit) => String(digit.charCodeAt(0) - 0x06f0))
    .replace('٫', '.')
}

/** A whole number from 0 up, or null when the text is not one. */
export function parseCount(text: string): number | null {
  const digits = westernDigits(text)
  if (!/^\d+$/.test(digits)) return null
  const value = Number(digits)
  return Number.isSafeInteger(value) ? value : null
}

/** `1.5` and `gigabyte` as whole bytes, or null when the text is not a number. */
export function parseSize(text: string, unit: SizeUnit): number | null {
  const digits = westernDigits(text)
  if (!/^\d+(\.\d+)?$/.test(digits)) return null
  const bytes = Math.round(Number(digits) * bytesIn(unit))
  return Number.isSafeInteger(bytes) ? bytes : null
}

/**
 * Bytes in the largest unit that says exactly the same with two decimals at most, so a plan that is opened and saved
 * keeps its limit to the byte.
 */
export function splitSize(bytes: number): { text: string; unit: SizeUnit } {
  if (bytes === 0) return { text: '0', unit: 'gigabyte' }
  for (const unit of [...SIZE_UNITS].reverse()) {
    const value = bytes / bytesIn(unit)
    if (value >= 1 && Number.isInteger(value * 100)) return { text: String(value), unit }
  }
  return { text: String(bytes), unit: 'byte' }
}
