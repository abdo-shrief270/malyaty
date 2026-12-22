import type { ApiData } from '~/types/api'
import type { Currency } from '../types/currency'

// One request per language at a time; a second caller waits for the first.
const inFlight = new Map<string, Promise<void>>()
// Counts the changes of user: an answer for the user before is not kept.
let users = 0

const useCurrenciesState = () => ({
  // The names come in the language of the request, so there is a list per language.
  lists: useState<Record<string, Currency[]>>('currency:lists', () => ({})),
  failure: useState<unknown>('currency:failure', () => null),
})

/** What empties the shared list, for registerStateReset() in the layer's plugin. */
export function useCurrenciesReset(): () => void {
  const { lists, failure } = useCurrenciesState()
  return () => {
    users += 1
    inFlight.clear()
    lists.value = {}
    failure.value = null
  }
}

/**
 * Every currency an amount can be in (GET /currencies), loaded once per user and language and shared. It needs no
 * workspace and no permission, and works while the module is off.
 *
 *   const currencies = useCurrencies()
 *   onMounted(currencies.load)       // nothing to do when they are there
 *   currencies.list.value            // null until loaded, in the order of the codes
 *   currencies.nameOf('USD')         // "US Dollar" in the language of the page, also before the list is there
 *   currencies.exponentOf('KWD')     // 3: the decimals of an amount in minor units
 */
export function useCurrencies() {
  const api = useApi()
  // Not useI18n(), which works only in the setup of a component.
  const { locale } = useNuxtApp().$i18n
  const { lists, failure } = useCurrenciesState()

  const list = computed<Currency[] | null>(() => lists.value[locale.value] ?? null)
  const byCode = computed(() => new Map((list.value ?? []).map((currency) => [currency.code, currency])))
  const error = computed(() => (list.value ? null : failure.value))
  const pending = computed(() => !list.value && !failure.value)

  const find = (code: string | null | undefined): Currency | null => (code ? (byCode.value.get(code) ?? null) : null)
  const nameOf = (code: string): string => find(code)?.name ?? browserCurrencyName(code, locale.value)
  const exponentOf = (code: string): number => find(code)?.minor_unit ?? currencyExponent(code)

  /** Does not throw: `error` tells. Asks again after a failure. */
  function load(): Promise<void> {
    const language = locale.value
    if (lists.value[language]) return Promise.resolve()
    const running = inFlight.get(language)
    if (running) return running
    const asOf = users
    failure.value = null
    const request = api
      .get<ApiData<Currency[]>>('/currencies')
      .then(({ data }) => {
        if (asOf !== users) return
        for (const currency of data) setCurrencyExponent(currency.code, currency.minor_unit)
        lists.value = { ...lists.value, [language]: data }
      })
      .catch((cause: unknown) => {
        if (asOf === users) failure.value = cause
      })
      .finally(() => {
        if (inFlight.get(language) === request) inFlight.delete(language)
      })
    inFlight.set(language, request)
    return request
  }

  return { list, error, pending, load, find, nameOf, exponentOf }
}
