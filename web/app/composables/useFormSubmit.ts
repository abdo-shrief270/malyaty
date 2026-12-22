/**
 * What every form needs around its API call: a pending flag for the button, one sentence when the call fails, and
 * the messages per field of a `422 validation_failed` answer (`details.fields`).
 *
 *   const form = useFormSubmit()
 *   async function save() {
 *     const { ok } = await form.run(() => api.patch('/me', { name: name.value }))
 *     if (ok) toasts.success(t('common.saved'))
 *   }
 *   // <UiInput v-model="name" :error="form.fieldError('name')" />  <UiNotice v-if="form.error.value" ...>
 */
export function useFormSubmit() {
  const describe = useApiErrorMessage()
  const pending = ref(false)
  const error = ref<string | null>(null)
  /** The code of the failure (`invalid_credentials`), for a screen that reacts to specific refusals. */
  const errorCode = ref<string | null>(null)
  const fieldErrors = ref<Record<string, string[]>>({})

  function clear(): void {
    error.value = null
    errorCode.value = null
    fieldErrors.value = {}
  }

  /** Shows a failure as if run() had caught it. */
  function fail(cause: unknown): void {
    error.value = describe(cause)
    errorCode.value = isApiError(cause) ? cause.code : 'unknown'
    fieldErrors.value = isApiError(cause) ? cause.fields : {}
  }

  /**
   * Runs the action. `ok` tells whether it went through, and `value` is what it returned; after a failure the
   * form shows why.
   */
  async function run<T>(action: () => Promise<T>): Promise<{ ok: true; value: T } | { ok: false; value: undefined }> {
    if (pending.value) return { ok: false, value: undefined }
    pending.value = true
    clear()
    try {
      return { ok: true, value: await action() }
    } catch (cause) {
      fail(cause)
      return { ok: false, value: undefined }
    } finally {
      pending.value = false
    }
  }

  /** The first message for a field, for an input's `error` prop. */
  const fieldError = (name: string): string | undefined => fieldErrors.value[name]?.[0]

  return { pending, error, errorCode, fieldErrors, fieldError, run, fail, clear }
}
