/**
 * What every change made in the panel goes through: a pending flag, the second factor when the API asks for it, and
 * the refusal in words a super-admin understands. The same shape as the shell's useFormSubmit().
 *
 *   const action = useAdminAction()
 *   const { ok, value } = await action.run(() => api.post<ApiData<AdminUserDetail>>(`/users/${id}/restore`))
 *   if (ok) toasts.success(...)
 *   // A second argument says in words what the change is; the dialog that asks for the code shows it.
 *   // <UiConfirmDialog :pending="action.pending.value" :error="action.error.value" ...>
 */
export function useAdminAction() {
  const form = useFormSubmit()
  const secondFactor = useSecondFactor()
  const describe = useAdminErrorMessage()

  async function run<T>(request: () => Promise<T>, about?: string) {
    let failure: { cause: unknown } | null = null as { cause: unknown } | null
    const result = await form.run(async () => {
      try {
        return await secondFactor.confirmed(request, about)
      } catch (cause) {
        failure = { cause }
        throw cause
      }
    })
    if (failure) form.error.value = describe(failure.cause)
    return result
  }

  return { ...form, run }
}
