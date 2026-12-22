/**
 * A name, an email address or a key inside a translated sentence. The invisible isolate marks (U+2068, U+2069) keep
 * a Latin name in an Arabic sentence, or the other way round, from pulling the words and marks beside it out of
 * order.
 */
export function isolate(text: string | null | undefined): string {
  return text ? `\u2068${text}\u2069` : ''
}
