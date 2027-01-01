/**
 * useAdminAction() for a change to what the page shows. When its answer got lost, nobody knows whether it was saved: it
 * says so, and what is there now is asked for behind the page (`refresh` of useRecord()), so nothing typed goes away.
 *
 *   const record = useRecord(...)
 *   const change = useAdminChange(record.refresh)
 *   const { ok, value } = await change.run(() => api.put(...), t('...'))
 *   if (ok) record.set(value.data)
 *   // change.isLost: the last one got no answer
 */
export function useAdminChange(refresh: () => Promise<unknown>) {
  const { t } = useI18n()
  const action = useAdminAction()
  const isLost = ref(false)

  async function run<T>(request: () => Promise<T>, about?: string) {
    isLost.value = false
    const result = await action.run(async () => {
      try {
        return await request()
      } catch (cause) {
        isLost.value = isAnswerLost(cause)
        throw cause
      }
    }, about)
    if (isLost.value) {
      action.error.value = t('admin.errors.lost')
      await refresh()
    }
    return result
  }

  function clear(): void {
    isLost.value = false
    action.clear()
  }

  return { ...action, run, clear, isLost }
}
