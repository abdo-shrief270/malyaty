import type { ApiData } from '~/types/api'
import type { ExchangeRate, ExchangeRateInput, RatesOfDay } from '../types/currency'

// Today is asked for without a date: which day it is in the workspace is the API's to say.
const TODAY = 'today'
// The feed brings new rates once a day, and other members can set theirs: older answers are asked for again.
const FRESH_FOR = 10 * 60_000

// One request per day at a time; of several, only the newest may write.
const inFlight = new Map<string, Promise<void>>()
const latest = new Map<string, number>()
let calls = 0

const useRatesState = () => ({
  days: useState<Record<string, RatesOfDay>>('currency:days', () => ({})),
  failures: useState<Record<string, unknown>>('currency:day-failures', () => ({})),
})

/** What empties the shared rates, for registerStateReset() in the layer's plugin. */
export function useExchangeRatesReset(): () => void {
  const { days, failures } = useRatesState()
  return () => {
    inFlight.clear()
    latest.clear()
    days.value = {}
    failures.value = {}
  }
}

const without = <T>(record: Record<string, T>, key: string): Record<string, T> => Object.fromEntries(Object.entries(record).filter(([name]) => name !== key))

/** What is on screen may be out of date: the member may not see it any more, or the change was made after all. */
const isBehind = (cause: unknown): boolean => isAnswerLost(cause) || (isApiError(cause) && cause.status === 403)

/**
 * The exchange rates of the open workspace, day by day (GET /exchange-rates), shared by the rates page and every form
 * and emptied when the workspace or the user changes. For one pair of currencies use useExchangeRate().
 *
 * A `day` is `YYYY-MM-DD`; null, today and any later day are today. Setting and removing the workspace's own rate goes
 * through here, so nobody keeps showing the one before; a change that fails throws the ApiError.
 */
export function useExchangeRates() {
  const api = useWorkspaceApi()
  const { current, currentId } = useWorkspaces()
  const { can } = useCapabilities()
  const { days, failures } = useRatesState()

  const canView = computed(() => can('multi_currency.view'))
  const canManage = computed(() => can('multi_currency.manage'))
  /** Today in the workspace: as the API said, or by this device's clock until it has. */
  const today = computed(() => days.value[TODAY]?.on ?? todayIn(current.value?.timezone))

  const keyOf = (day: string | null): string => (!day || day >= today.value ? TODAY : day)
  const ratesOf = (day: string | null): RatesOfDay | null => days.value[keyOf(day)] ?? null
  /** Why there is nothing to show. A refresh that fails keeps what is on screen and says nothing. */
  const errorOf = (day: string | null): unknown => (ratesOf(day) ? null : (failures.value[keyOf(day)] ?? null))

  /** Asks the API again. Does not throw: errorOf() tells. */
  function refresh(day: string | null): Promise<void> {
    const workspaceId = currentId.value
    if (!workspaceId || !canView.value) return Promise.resolve()
    const key = keyOf(day)
    const call = ++calls
    latest.set(key, call)
    const newest = () => latest.get(key) === call && currentId.value === workspaceId
    failures.value = without(failures.value, key)
    const request = api
      .get<{ data: ExchangeRate[]; meta: { on: string; base_currency: string } }>('/exchange-rates', { workspaceId, query: { on: key === TODAY ? null : key } })
      .then(({ data, meta }) => {
        if (newest()) days.value = { ...days.value, [key]: { on: meta.on, base: meta.base_currency, rates: data, loadedAt: Date.now() } }
      })
      .catch((cause: unknown) => {
        if (!newest()) return
        // The module was switched off, or the role changed: what was loaded before must not stay either.
        if (isApiError(cause) && cause.status === 403) days.value = {}
        failures.value = { ...failures.value, [key]: cause }
      })
      .finally(() => {
        if (inFlight.get(key) === request) inFlight.delete(key)
      })
    inFlight.set(key, request)
    return request
  }

  /** Loads a day that is not there yet, or that was loaded a while ago. */
  function load(day: string | null): Promise<void> {
    const loaded = ratesOf(day)
    if (loaded && Date.now() - loaded.loadedAt < FRESH_FOR) return Promise.resolve()
    return inFlight.get(keyOf(day)) ?? refresh(day)
  }

  /** The workspace's own rate for one day; one of the two currencies has to be its base currency. */
  async function setOwn(input: ExchangeRateInput): Promise<ExchangeRate> {
    const workspaceId = currentId.value
    const key = keyOf(input.on)
    try {
      const { data } = await api.put<ApiData<ExchangeRate>>('/exchange-rates/override', input, { workspaceId })
      const day = days.value[key]
      if (currentId.value === workspaceId && day) {
        const row = asRowAgainst(day.base, data)
        days.value = { ...days.value, [key]: { ...day, rates: [...day.rates.filter((item) => item.base !== row.base), row] } }
        void refresh(input.on)
      }
      return data
    } catch (cause) {
      if (isBehind(cause) && currentId.value === workspaceId) void refresh(input.on)
      throw cause
    }
  }

  /** Takes the workspace's own rate away; which rate counts then is the API's to say, so this waits for it. */
  async function removeOwn(on: string, base: string, quote: string): Promise<void> {
    const workspaceId = currentId.value
    const key = keyOf(on)
    try {
      await api.delete('/exchange-rates/override', { workspaceId, query: { on, base, quote } })
    } catch (cause) {
      // Somebody else removed it already: that is what was wanted.
      if (!isApiError(cause) || !cause.is('not_found')) {
        if (isBehind(cause) && currentId.value === workspaceId) void refresh(on)
        throw cause
      }
    }
    if (currentId.value !== workspaceId) return
    await refresh(on)
    // No answer: better none than the one that was removed.
    if (failures.value[key]) days.value = without(days.value, key)
  }

  return { canView, canManage, today, ratesOf, errorOf, load, refresh, setOwn, removeOwn }
}
