import type { Owed } from '../utils/contacts'

/**
 * What stays owed, in one sentence that names what waits of it: `after` a payment that is not sent yet, or `now` that it is
 * saved. The only place that says so, so that both name the same number.
 */
export function useOwedText() {
  const { t, locale } = useI18n()
  return ({ remaining, waiting }: Owed, when: 'after' | 'now'): string => {
    const state = !remaining.amount ? 'none' : !waiting.amount ? 'some' : waiting.amount < remaining.amount ? 'part_waits' : 'all_waits'
    const [left, waits] = [remaining, waiting].map(({ amount, currency }) => isolate(formatMoney(amount, currency, locale.value)))
    return t(`dues.owed.${when}.${state}`, { left, waiting: waits })
  }
}
