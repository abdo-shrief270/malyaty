export const ADMIN_RANGES = [7, 30, 90] as const
export type AdminRange = (typeof ADMIN_RANGES)[number]

/**
 * The range of the numbers about people, in the address (`?days=90`): this many days, today included; 30 without it. A page
 * with more filters gives its own, with `days` among them.
 */
export function useAdminRange(filters: { days: string } = useQueryFilters(['days']).filters) {
  const { t } = useI18n()

  const days = computed<AdminRange>(() => ADMIN_RANGES.find((range) => String(range) === filters.days) ?? 30)
  const options = computed(() => ADMIN_RANGES.map((range) => ({ value: String(range), label: t(`admin.range.d${range}`) })))
  /** For <AdminChips v-model>. */
  const chosen = computed({ get: () => String(days.value), set: (value) => (filters.days = value === '30' ? '' : value) })
  /** `30 days`, to stand in a sentence. */
  const name = computed(() => t(`admin.range.d${days.value}`))

  return { days, chosen, options, name }
}
