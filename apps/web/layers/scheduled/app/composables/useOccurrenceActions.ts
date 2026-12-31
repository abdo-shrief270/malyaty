import type { ScheduledOccurrence } from '../types/scheduled'

/**
 * Deciding about a day, for every list that shows some: which one is asked about, and what follows an answer. Put
 * <OccurrenceDialogs :actions="actions" /> beside the list.
 *
 *   refresh   asks for the lists again, also when somebody else decided first
 */
export function useOccurrenceActions(refresh: () => Promise<void>) {
  const { t } = useI18n()
  const api = useWorkspaceApi()
  const toasts = useToasts()
  const describe = useApiErrorMessage()
  const accounts = useAccounts()
  const stillHere = useStillHere()

  const asked = shallowRef<{ what: 'confirm' | 'skip'; occurrence: ScheduledOccurrence } | null>(null)
  const reopening = ref<string | null>(null)

  /** Something was decided, here or by somebody else. */
  async function changed(message?: string, kind: 'positive' | 'attention' = 'positive'): Promise<void> {
    void accounts.balancesChanged()
    if (!stillHere()) return
    if (message) toasts.push(message, kind)
    await refresh()
  }

  async function reopen(occurrence: ScheduledOccurrence): Promise<void> {
    if (reopening.value) return
    reopening.value = occurrence.id
    try {
      await api.post(`/scheduled-occurrences/${occurrence.id}/reopen`)
      await changed(t('scheduled.reopen.done'))
    } catch (cause) {
      if (stillHere()) toasts.error(describe(cause))
      if (isBehind(cause)) await changed()
    } finally {
      reopening.value = null
    }
  }

  return {
    asked,
    reopening,
    reopen,
    changed,
    confirm: (occurrence: ScheduledOccurrence) => (asked.value = { what: 'confirm', occurrence }),
    skip: (occurrence: ScheduledOccurrence) => (asked.value = { what: 'skip', occurrence }),
    close: () => (asked.value = null),
  }
}
export type OccurrenceActions = ReturnType<typeof useOccurrenceActions>
