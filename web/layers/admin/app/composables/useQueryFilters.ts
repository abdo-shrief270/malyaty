/**
 * The filters of a list, kept in the address: a filtered list can be linked to, and "back" from a detail page
 * returns to it. Each filter is a writable string, empty when it is not set.
 *
 *   const { filters, reset, active } = useQueryFilters(['search', 'suspended', 'sort'])
 *   // <UiSelect v-model="filters.suspended" ...>
 */
export function useQueryFilters<K extends string>(keys: readonly K[]) {
  const route = useRoute()
  const router = useRouter()
  // Changes the address does not show yet. They stay until their navigation is done, so that a second filter chosen
  // meanwhile is added to the first instead of replacing it.
  let waiting: Partial<Record<K, string>> = {}
  let latest = 0

  const read = (key: K): string => {
    const value = route.query[key]
    return typeof value === 'string' ? value : ''
  }

  async function write(changes: Partial<Record<K, string>>): Promise<void> {
    waiting = { ...waiting, ...changes }
    const call = ++latest
    await nextTick()
    if (call !== latest) return
    const query = { ...route.query } as Record<string, unknown>
    for (const [key, value] of Object.entries(waiting)) query[key] = value || undefined
    await router.replace({ query: query as typeof route.query, hash: route.hash })
    if (call === latest) waiting = {}
  }

  const filters = reactive(
    Object.fromEntries(keys.map((key) => [key, computed({ get: () => read(key), set: (value: string) => void write({ [key]: value } as Partial<Record<K, string>>) })])),
  ) as unknown as Record<K, string>

  const active = computed(() => keys.some((key) => read(key) !== ''))

  function reset(): void {
    void write(Object.fromEntries(keys.map((key) => [key, ''])) as Partial<Record<K, string>>)
  }

  return { filters, active, reset }
}

/** The value when it is one of the allowed ones: an address typed by hand must not turn into a refused request. */
export function oneOf<T extends string>(value: string, allowed: readonly T[]): T | undefined {
  return allowed.find((item) => item === value)
}
