import type { ApiData } from '~/types/api'
import type { Card } from '../types/cards'

/**
 * One card. It is looked up among all of them, which also says whether there is a list to go back to; an archived one is not in the
 * list and has its own address.
 */
export function useCardRecord(id: string) {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  const canView = computed(() => can('credit_cards.view'))
  const record = useRecord<{ card: Card; hasList: boolean } | null>(async () => {
    if (!canView.value) return null
    const { data: all } = await api.get<ApiData<Card[]>>('/cards')
    const found = all.find((card) => card.account.id === id)
    return found ? { card: found, hasList: all.length > 1 } : { card: (await api.get<ApiData<Card>>(`/accounts/${encodeURIComponent(id)}/card`)).data, hasList: all.length > 0 }
  })
  const card = computed(() => record.data.value?.card ?? null)
  const set = (now: Card): void => record.set({ card: now, hasList: record.data.value?.hasList ?? false })

  return { ...record, set, card, canView, hasList: computed(() => record.data.value?.hasList ?? false) }
}
