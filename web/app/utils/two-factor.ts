import type { TwoFactorCodeInput } from '~/types/api'

/** Arabic-Indic (U+0660) and Persian (U+06F0) digits as 0-9, which is all the API reads. */
export function westernDigits(text: string): string {
  return text.replace(/[\u0660-\u0669\u06F0-\u06F9]/g, (digit) => String(digit.charCodeAt(0) & 0xf))
}

/**
 * What the two-factor routes take, from what was typed into <UiCodeInput>. Authenticator apps show and copy
 * "123 456", Arabic and Persian keyboards type their own digits, and text copied from a right-to-left page can carry
 * invisible direction marks.
 */
export function twoFactorAnswer(typed: string, recovery = false): TwoFactorCodeInput {
  const text = westernDigits(typed)
  return recovery ? { recovery_code: text.replace(/[\s\p{Cf}]/gu, '') } : { code: text.replace(/\D/g, '') }
}
