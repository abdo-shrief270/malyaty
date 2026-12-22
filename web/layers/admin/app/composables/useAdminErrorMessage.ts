/**
 * An error as a sentence for a super-admin. The panel's own texts are `admin.errors.<code>`: the shell's texts talk
 * to a user about their own plan and workspace, and must not change because this layer exists. Everything without a
 * text here reads as it does in the rest of the app (useApiErrorMessage()).
 */
export function useAdminErrorMessage() {
  const { t, te } = useI18n()
  const describe = useApiErrorMessage()

  return (error: unknown): string => {
    if (!isApiError(error)) return describe(error)

    if (error.code === 'plan_in_use') {
      const count = Number(error.details.workspaces ?? 0)
      return count > 0 ? t('admin.errors.plan_in_use_now', { count }) : t('admin.errors.plan_in_use')
    }
    if (error.code === 'module_unavailable') {
      const key = `admin.errors.module_unavailable_${String(error.details.reason ?? '')}`
      return te(key) ? t(key) : t('admin.errors.module_unavailable')
    }

    const key = `admin.errors.${error.code}`
    return te(key) ? t(key) : describe(error)
  }
}
