/** The month of a page about branches or departments, which its address has: this one or an earlier one. */
export function useUnitMonth() {
  const { today } = useExchangeRates()
  const { filters } = useQueryFilters(['month'])
  const now = computed(() => budgetMonthOf(today.value))
  const month = computed(() => (isBudgetMonth(filters.month) && filters.month <= now.value ? filters.month : now.value))
  watch(month, () => void keepFocusOn('[data-testid="month-before"]', '[data-testid="month-after"]'))
  return { now, month }
}
