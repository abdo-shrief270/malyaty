/** The model of a field for a day that lives somewhere else. It is taken over after a pause, because it is typed a digit at a time. */
export function useTypedDay(get: () => string, set: (day: string) => void): Ref<string> {
  const read = (): string => (isReportDay(get()) ? get() : '')
  const value = ref(read())
  let timer: number | undefined
  watch(value, (now) => {
    window.clearTimeout(timer)
    // Halfway through a year it is a day of the year 2.
    if (now === get() || (now && !isReportDay(now))) return
    timer = window.setTimeout(() => set(now), 400)
  })
  watch(get, () => {
    window.clearTimeout(timer)
    value.value = read()
  })
  onBeforeUnmount(() => window.clearTimeout(timer))
  return value
}
