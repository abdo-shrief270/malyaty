import { onRelease } from '#layers/attachments/app/utils/releases'

/**
 * Keeps what somebody typed from going away without a word: asks before the page is left or a dialog is closed, and
 * says so afterwards where nobody can be asked (another workspace was opened).
 *
 *   const guard = useUnsavedGuard(() => dirty.value)
 *   <UnsavedQuestion :guard="guard" />
 *   guard.attempt(() => (open.value = false))      // at once, or after the person said so
 */
export function useUnsavedGuard(isDirty: () => boolean) {
  const { t } = useI18n()
  const toasts = useToasts()
  const asking = ref(false)
  let answer: ((leave: boolean) => void) | null = null
  let off = false

  function ask(): Promise<boolean> {
    answer?.(false)
    asking.value = true
    return new Promise((resolve) => (answer = resolve))
  }

  function settle(leave: boolean): void {
    const resolve = answer
    answer = null
    asking.value = false
    resolve?.(leave)
  }

  async function attempt(action: () => void): Promise<void> {
    if (!isDirty() || (await ask())) action()
  }

  onBeforeRouteLeave(async () => {
    if (off || !isDirty()) return true
    const leave = await ask()
    off = leave
    return leave
  })

  // The browser has its own words for closing the tab.
  function onUnload(event: BeforeUnloadEvent): void {
    if (!off && isDirty()) event.preventDefault()
  }
  onMounted(() => window.addEventListener('beforeunload', onUnload))

  onRelease(() => {
    window.removeEventListener('beforeunload', onUnload)
    if (off) return
    if (isDirty()) toasts.push(t('contacts.unsaved.gone'), 'attention')
    off = true
    settle(false)
  })

  return { asking: readonly(asking), attempt, leave: () => settle(true), stay: () => settle(false) }
}

export type UnsavedGuard = ReturnType<typeof useUnsavedGuard>
