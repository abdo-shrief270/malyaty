import type { Metal, MetalPrice } from '../types/holdings'

/** What a gram of gold and silver costs today in the open workspace (GET /metal-prices), by metal and karat. */
export function useMetalPrices() {
  const api = useWorkspaceApi()
  const { can } = useCapabilities()
  const prices = useRecord<MetalPrice[]>(async () => (can('holdings.view') ? (await api.get<{ data: MetalPrice[] }>('/metal-prices')).data : []))

  const of = (metal: Metal, karat: number): MetalPrice | null => prices.data.value?.find((price) => price.metal === metal && price.karat === karat) ?? null
  /** The price that was just typed, or the one that counts again. */
  const put = (now: MetalPrice): void => prices.set((prices.data.value ?? []).map((price) => (price.metal === now.metal && price.karat === now.karat ? now : price)))

  return { ...prices, of, put }
}
