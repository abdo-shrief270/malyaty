/**
 * Background and timed work in words, by the keys of the API: names of commands and of classes. A module that came later may
 * bring one without a text here; it is shown as it is.
 */
export function useTaskNames() {
  const { t, te } = useI18n()

  /** As part of a message key, which has no `:` and no `-`. */
  const plain = (key: string): string => key.replace(/\W+/g, '_')
  const asItIs = (key: string): string => `\u2066${key}\u2069`

  function failedTask(key: string): string {
    const [job = '', email] = key.split(':')
    if (job === 'send_queued_notifications') {
      if (!email) return t('operations.emails.some')
      return te(`operations.emails.${plain(email)}`) ? t(`operations.emails.${plain(email)}`) : t('operations.emails.other', { name: asItIs(email) })
    }
    return te(`operations.tasks.${plain(key)}`) ? t(`operations.tasks.${plain(key)}`) : asItIs(key)
  }
  const timedTask = (key: string): string => (te(`operations.timed.${plain(key)}`) ? t(`operations.timed.${plain(key)}`) : asItIs(key))

  return { failedTask, timedTask }
}
