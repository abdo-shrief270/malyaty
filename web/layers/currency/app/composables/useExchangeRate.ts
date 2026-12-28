import type { MaybeRefOrGetter } from 'vue'
import type { PairRate } from '../types/currency'

/**
 *   idle      a currency or the day is not chosen yet
 *   loading   on its way
 *   ready     `rate` has it
 *   missing   nobody knows one for that day or before it, or not between these two: let the person type it
 *   off       the module is off, or the role does not include rates: show nothing about them
 *   error     no answer; retry() asks again
 */
export type ExchangeRateStatus = 'idle' | 'loading' | 'ready' | 'missing' | 'off' | 'error'

/**
 * The rate between two currencies on a day, for a form. Follows what is given, and shows the workspace's own rate as
 * soon as somebody sets one.
 *
 *   const fx = useExchangeRate(() => form.currency, () => base, () => form.occurredOn)   // no day: today
 *   fx.status.value                          // see ExchangeRateStatus
 *   fx.rate.value?.rate                      // '54.23': one `from` in `to`, a decimal string
 *   fx.rate.value?.source                    // 'override' (the workspace's own), 'feed' or 'same'
 *   fx.isOlder.value                         // the rate is of an earlier day: rate.rate_on
 *   <ExchangeRateText v-if="fx.rate.value" v-bind="rateSides(fx.rate.value)[0]" />        // 1 USD = 54.23 EGP
 *
 * The rate is rounded and for showing. Send it to the API only when the person typed it; else let the API look it up.
 */
export function useExchangeRate(from: MaybeRefOrGetter<string | null | undefined>, to: MaybeRefOrGetter<string | null | undefined>, on: MaybeRefOrGetter<string | null | undefined> = null) {
  const rates = useExchangeRates()

  const wanted = computed(() => {
    const [base, quote, day] = [toValue(from), toValue(to), toValue(on) || null]
    // A day that is half typed.
    if (!base || !quote || (day && !/^[1-9]\d{3}-\d{2}-\d{2}$/.test(day))) return null
    return { base, quote, day }
  })
  const tooEarly = computed(() => !!wanted.value?.day && wanted.value.day < FIRST_RATE_DAY)
  const same = computed(() => !!wanted.value && wanted.value.base === wanted.value.quote)
  const day = computed(() => (wanted.value ? rates.ratesOf(wanted.value.day) : null))
  const error = computed(() => (wanted.value ? rates.errorOf(wanted.value.day) : null))

  const rate = computed<PairRate | null>(() => {
    if (!wanted.value) return null
    const { base, quote } = wanted.value
    if (same.value) return pairRate({ on: wanted.value.day ?? rates.today.value, base, rates: [] }, base, quote)
    return day.value && !tooEarly.value && rates.canView.value ? pairRate(day.value, base, quote) : null
  })

  const status = computed<ExchangeRateStatus>(() => {
    if (!wanted.value) return 'idle'
    if (rate.value) return 'ready'
    if (!rates.canView.value) return 'off'
    if (tooEarly.value || day.value) return 'missing'
    if (!error.value) return 'loading'
    return isApiError(error.value) && error.value.status === 403 ? 'off' : 'error'
  })
  const isOlder = computed(() => !!rate.value && !!day.value && !same.value && rate.value.rate_on < day.value.on)

  const needed = computed(() => !!wanted.value && !same.value && !tooEarly.value && rates.canView.value)
  watch(
    [needed, () => wanted.value?.day],
    () => {
      if (needed.value) void rates.load(wanted.value!.day)
    },
    { immediate: true },
  )

  const retry = (): Promise<void> => (needed.value ? rates.refresh(wanted.value!.day) : Promise.resolve())

  return { status, rate, isOlder, error, retry }
}
