import type { ApiData } from '~/types/api'
import type { CardSuggestion } from '../types/cards'

/**
 * What the bank has probably added to a card, without what somebody said no to. The API has no place for a no, so it is remembered
 * on this device, for this person and workspace.
 */
export function useCardSuggestions(accountId: string, asks: () => boolean) {
  const api = useWorkspaceApi()
  const { user } = useSession()
  const { currentId } = useWorkspaces()
  const { today } = useExchangeRates()
  const place = `cards:no:${user.value?.id}:${currentId.value}:${accountId}`

  function remembered(): string[] {
    try {
      const kept: unknown = JSON.parse(window.localStorage.getItem(place) ?? '[]')
      return Array.isArray(kept) ? kept.map(String) : []
    } catch {
      return []
    }
  }
  const refused = ref(remembered())
  const list = useRecord(async () => (asks() ? (await api.get<ApiData<CardSuggestion[]>>(`/accounts/${accountId}/card/suggestions`)).data : []))
  const suggestions = computed(() => (list.data.value ?? []).filter((one) => !refused.value.includes(suggestionKey(one, today.value))))

  function refuse(suggestion: CardSuggestion): void {
    // The last few are enough: older ones are not suggested any more.
    refused.value = [...refused.value, suggestionKey(suggestion, today.value)].slice(-20)
    try {
      window.localStorage.setItem(place, JSON.stringify(refused.value))
    } catch {
      // Storage is blocked (private mode): it is asked again on the next visit.
    }
  }

  return { suggestions, refuse, refresh: list.refresh }
}
