import type { Rhythm } from '../utils/scheduled'

/** How often something repeats, in words: "every month", "every 3 weeks". */
export function useScheduleText() {
  const { t, locale } = useI18n()

  function rhythm({ frequency, interval }: Rhythm): string {
    // Arabic has a word of its own for two, and counts 3 to 10 differently from 11.
    const form = new Intl.PluralRules(locale.value).select(interval)
    return t(`scheduled.rhythm.${frequency}.${form}`, { count: interval })
  }

  return { rhythm }
}
