/**
 * Push in this browser for a page that shows it: looks when the page opens and when somebody comes back to it, since it may have
 * been allowed or blocked in the settings of the browser meanwhile.
 */
export function usePushHere() {
  const { t } = useI18n()
  const push = usePush()
  const toasts = useToasts()
  const describe = useApiErrorMessage()
  const { phone } = useInstall()
  const pending = ref(false)

  const look = (): void => {
    if (!pending.value) void push.load()
  }
  onMounted(() => {
    look()
    window.addEventListener('focus', look)
  })
  onBeforeUnmount(() => window.removeEventListener('focus', look))

  /** Answers whether it is on now. */
  async function turnOn(): Promise<boolean> {
    if (pending.value) return false
    pending.value = true
    try {
      const device = await push.turnOn()
      if (!device) return false
      toasts.success(device.is_lasting ? t('notifications.push.on') : `${t('notifications.push.on')} ${t('notifications.push.not_lasting')}`)
      return true
    } catch (cause) {
      if (isApiError(cause) && cause.is('push_unavailable')) push.status.value = 'none'
      toasts.error(isApiError(cause) ? describe(cause) : t('notifications.push.failed'))
      return false
    } finally {
      pending.value = false
    }
  }

  /** How to allow it again: an app on an iPhone has its place in the settings of the phone. */
  const howToAllow = computed(() => t(`notifications.push.blocked.${phone === 'apple' ? 'apple' : 'browser'}`, { app: t('app.name') }))

  return { ...push, pending, turnOn, howToAllow }
}
