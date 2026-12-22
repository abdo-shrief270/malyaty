// Numbers as people type them, and decimal strings for show. No floats anywhere: digits stay strings, and what has to
// be calculated is a bigint.

export interface TypedNumber {
  negative: boolean
  /** Without leading zeros: `0`, `1250`. */
  whole: string
  /** The digits after the decimal sign, all that were typed: `1.250` has three. */
  fraction: string
  /** There was a comma in it, which can be read in two ways: say which one was taken. */
  comma: boolean
  /** The other way to read one comma that was taken for thousands: `12.505` for `12,505`. Null when there is none. */
  asDecimal: string | null
}

// Direction marks that come along when an amount is copied from a page.
const MARKS = /[\u061C\u200E\u200F\u202A-\u202E\u2066-\u2069]/g

const latinDigits = (text: string): string =>
  text.replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - 0x0660)).replace(/[۰-۹]/g, (digit) => String(digit.charCodeAt(0) - 0x06f0))

/**
 * Reads a number the way people write it: Western, Arabic and Persian digits, `.` or `٫` for the decimals, and `,`,
 * `٬`, `'` or a space between thousands. A single comma that cannot stand between thousands is a decimal comma
 * (`12,5`, `0,500`): the number keys of a phone set to some countries of the region have no other sign.
 * Null when it is no number, and when it could be read in more than one way (`1.250,50`, `1,25,000`).
 * The mobile app reads the same way (features/currency/domain/typed_number.dart): keep the two alike.
 */
export function readNumber(text: string): TypedNumber | null {
  const tidy = latinDigits(text.normalize('NFKC').replace(MARKS, ''))
    .replace(/[−–]/g, '-')
    .replace(/٫/g, '.')
    .replace(/،/g, ',')
    .replace(/’/g, "'")
    .trim()
  if (tidy.length > 60) return null
  const [, sign = '', body = ''] = /^([+-]?)\s*(.*)$/.exec(tidy) ?? []

  const grouped = /^([1-9]\d{0,2}(?:([,٬' ])\d{3})(?:\2\d{3})*)(?:\.(\d*))?$/.exec(body)
  const plain = /^(\d*)(?:\.(\d*))?$/.exec(body) ?? /^(\d*),(\d*)$/.exec(body)
  const [whole, fraction] = grouped ? [grouped[1]!.replace(/\D/g, ''), grouped[3]] : [plain?.[1], plain?.[2]]
  if (!whole && !fraction) return null
  return {
    negative: sign === '-',
    whole: (whole ?? '').replace(/^0+/, '') || '0',
    fraction: fraction ?? '',
    comma: body.includes(','),
    asDecimal: /^[1-9]\d{0,2},\d{3}$/.test(body) ? (sign === '-' ? '-' : '') + body.replace(',', '.') : null,
  }
}

/** `1234567` to `1,234,567`, whatever its length. */
const group = (digits: string): string => digits.replace(/\B(?=(\d{3})+$)/g, ',')

/** `54.23000000` to `54.23`, `2.000` to `2`. */
export function trimZeros(value: string): string {
  return value.includes('.') ? value.replace(/\.?0+$/, '') : value
}

/** The integer `units` with its decimal point `decimals` places from the end; `decimals` may be negative. */
export function pointAt(units: bigint, decimals: number): string {
  if (decimals <= 0) return String(units * 10n ** BigInt(-decimals))
  const digits = String(units).padStart(decimals + 1, '0')
  return trimZeros(`${digits.slice(0, -decimals)}.${digits.slice(-decimals)}`)
}

/** Division of two positive integers, rounded half up. */
export const divide = (above: bigint, below: bigint): bigint => (2n * above + below) / (2n * below)

function round(value: string, decimals: number): string {
  const [whole = '0', fraction = ''] = value.split('.')
  if (fraction.length <= decimals) return trimZeros(value)
  return pointAt(divide(BigInt(whole + fraction), 10n ** BigInt(fraction.length - decimals)), decimals)
}

/**
 * A positive decimal string for show, with Western digits. `all` keeps every digit; otherwise a large number gets two
 * decimals, one below ten gets four, and one below 1 four digits that count, so a tiny one never becomes zero.
 */
export function formatDecimal(value: string, digits: 'sensible' | 'all' = 'sensible'): string {
  const [whole = '0', fraction = ''] = value.split('.')
  const zeros = /^0*/.exec(fraction)![0].length
  const decimals = /[1-9]/.test(whole) ? (whole.length > 1 ? 2 : 4) : zeros + 4
  const [shownWhole = '0', shownFraction] = (digits === 'all' ? trimZeros(value) : round(value, decimals)).split('.')
  return group(shownWhole) + (shownFraction ? `.${shownFraction}` : '')
}
