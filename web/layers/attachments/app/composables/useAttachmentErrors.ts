/**
 * What went wrong with a file, as one sentence. The API's own sentence is used where it knows more (why it refused the
 * file); the rest gets the words that fit files here instead of the shell's general ones.
 */
export function useAttachmentErrors() {
  const { t, locale } = useI18n()
  const describe = useApiErrorMessage()

  function ofFile(error: unknown, forbidden: string): string {
    if (isApiError(error)) {
      if (error.code === 'not_found') return t('attachments.errors.gone')
      if (error.code === 'forbidden') return forbidden
    }
    return describe(error)
  }

  const ofOpening = (error: unknown): string => ofFile(error, t('attachments.errors.no_open'))
  /** Deleting, and what an upload shares with it. */
  const ofChange = (error: unknown): string => ofFile(error, t('attachments.errors.no_change'))

  function ofUpload(error: unknown): string {
    if (!isApiError(error)) return describe(error)
    switch (error.code) {
      case 'validation_failed': {
        const { file, attachable_id: record, attachable_type: type, expires_on: expires } = error.fields
        return file?.[0] ?? (record || type ? t('attachments.errors.record') : (expires?.[0] ?? describe(error)))
      }
      case 'payload_too_large':
        return t('attachments.errors.too_large', { size: formatBytes(maxAttachmentBytes, locale.value) })
      case 'quota_exceeded':
        return error.details.metric === 'storage_bytes' ? t('attachments.errors.quota') : describe(error)
      case 'rate_limited': {
        if (!error.retryAfter) return t('attachments.errors.too_many')
        const wait = new Intl.NumberFormat(locale.value, { style: 'unit', unit: 'second', unitDisplay: 'long', numberingSystem: 'latn' }).format(error.retryAfter)
        return t('attachments.errors.too_many_wait', { wait })
      }
      case 'service_unavailable':
        return t('attachments.errors.not_stored')
    }
    return ofChange(error)
  }

  return { ofOpening, ofChange, ofUpload }
}
