import type { Attachment, AttachmentKind, AttachmentTarget } from '../types/attachments'

export type AttachmentDraftStatus =
  /** Chosen, not sent. */
  | 'ready'
  /** Never sent: too large, empty, or a type the API does not take. `error` says which. */
  | 'refused'
  /** Its turn comes when one before it is done. */
  | 'waiting'
  | 'sending'
  /** All of it is out, and the API has not answered yet. */
  | 'saving'
  /** The API did not take it, or was not reached. */
  | 'failed'
  /** The answer got lost: the file may be there. The API cannot tell a repeated upload from a second file. */
  | 'unsure'

/** A file on its way to a record. */
export interface AttachmentDraft {
  key: number
  file: File
  kind: AttachmentKind
  /** `YYYY-MM-DD` or empty; sent for a warranty and a contract only. */
  expiresOn: string
  /** Something is typed for it that is no date. Such a file is not sent. */
  isDateHalfTyped: boolean
  status: AttachmentDraftStatus
  /** 0 to 1 while it is sent. */
  progress: number
  error: string | null
  /** An object URL of an image, until the draft goes away. */
  preview: string | null
}

export type AttachmentUploads = ReturnType<typeof useAttachmentUploads>

// Several at once, without taking the whole line on a phone.
const atOnce = 3
let nextKey = 1

/**
 * Files a person chose, and their way to a record. <AttachmentsPanel> has one of its own; a form makes one to collect
 * files before its record exists, and sends them when it has an id:
 *
 *   const files = useAttachmentUploads()          // in setup
 *   <AttachmentPicker :uploads="files" />
 *
 *   const { data: due } = await api.post<ApiData<Due>>('/dues', input)
 *   const { left } = await files.upload({ type: 'due', id: due.id })
 *   if (!left) await navigateTo(...)
 *
 * The record is saved by then, so never save it again because of a file. When something is `left` (refused by the API,
 * or its answer got lost), show <AttachmentsPanel :uploads="files" ...> for the new record in place of the form: it
 * shows what has arrived, and the rest with "Try again".
 *
 * upload() rejects with an AbortError when the person leaves before it is done, so nothing after it runs. Files that
 * are not sent by then are given up.
 */
export function useAttachmentUploads(options: { defaultKind?: AttachmentKind } = {}) {
  const { t, locale } = useI18n()
  const { currentId } = useWorkspaces()
  const toasts = useToasts()
  const send = useAttachmentRequest()
  const errors = useAttachmentErrors()

  const drafts = ref<AttachmentDraft[]>([])
  const busy = computed(() => drafts.value.some(isMoving))
  /** How many upload() would send. */
  const sendable = computed(() => drafts.value.filter(isSendable).length)

  let target: AttachmentTarget | null = null
  let workspaceId: string | null = null
  const running = new Map<number, AbortController>()
  const uploadedHandlers = new Set<(attachment: Attachment) => void>()
  const unsureHandlers = new Set<() => void>()
  /** Files whose end date was typed half in a form that is gone. */
  const leftHalf = new Set<number>()
  let isHalfTyped: ((key: number) => boolean) | null = null
  let waiters: { resolve: () => void; reject: (cause: unknown) => void }[] = []

  function isMoving(draft: AttachmentDraft): boolean {
    return ['waiting', 'sending', 'saving'].includes(draft.status)
  }
  function isSendable(draft: AttachmentDraft): boolean {
    return draft.status === 'ready' || draft.status === 'failed'
  }
  const find = (key: number): AttachmentDraft | undefined => drafts.value.find((draft) => draft.key === key)

  function add(files: Iterable<File>): void {
    for (const file of files) {
      const problem = fileProblem(file)
      drafts.value.push({
        key: nextKey++,
        file,
        kind: options.defaultKind ?? 'receipt',
        expiresOn: '',
        isDateHalfTyped: false,
        status: problem ? 'refused' : 'ready',
        progress: 0,
        error: problem ? t(`attachments.errors.${problem}`, { size: formatBytes(maxAttachmentBytes, locale.value) }) : null,
        preview: !problem && isShowableImage(file.type) ? URL.createObjectURL(file) : null,
      })
    }
  }

  function drop(draft: AttachmentDraft): void {
    if (draft.preview) URL.revokeObjectURL(draft.preview)
    drafts.value = drafts.value.filter((item) => item.key !== draft.key)
  }

  /** Takes a file off the list. One that is on its way is cancelled first: see cancel(). */
  function remove(key: number): void {
    const draft = find(key)
    if (draft && !isMoving(draft)) drop(draft)
  }

  /** Stops an upload; the file stays on the list. Once all of it is out, nobody can tell whether it was kept. */
  function cancel(key: number): void {
    const draft = find(key)
    if (draft?.status === 'waiting') {
      draft.status = 'ready'
      next()
    } else running.get(key)?.abort()
  }

  function isUnsure(error: unknown): boolean {
    if (!isApiError(error)) return false
    return error.is('network_error', 'invalid_response') || (error.status >= 500 && !error.is('service_unavailable'))
  }

  async function run(draft: AttachmentDraft, to: AttachmentTarget): Promise<void> {
    const controller = new AbortController()
    running.set(draft.key, controller)
    draft.status = 'sending'
    draft.progress = 0
    draft.error = null

    const form = new FormData()
    form.append('attachable_type', to.type)
    form.append('attachable_id', to.id)
    form.append('kind', draft.kind)
    if (canExpire(draft.kind) && draft.expiresOn) form.append('expires_on', draft.expiresOn)
    form.append('file', draft.file, draft.file.name)

    let started = false
    let allOut = false
    try {
      const attachment = await send(form, {
        workspaceId,
        signal: controller.signal,
        started: () => {
          started = true
        },
        progress: (share) => {
          draft.progress = share
          allOut = share >= 1
          draft.status = allOut ? 'saving' : 'sending'
        },
      })
      if (controller !== running.get(draft.key)) return
      drop(draft)
      uploadedHandlers.forEach((handle) => handle(attachment))
    } catch (cause) {
      // Let go of: the page is gone.
      if (controller !== running.get(draft.key)) return
      const cancelled = controller.signal.aborted
      if (cancelled ? allOut : started && isUnsure(cause)) {
        draft.status = 'unsure'
        unsureHandlers.forEach((handle) => handle())
      } else if (cancelled) draft.status = 'ready'
      else fail(draft, cause)
    } finally {
      if (controller === running.get(draft.key)) {
        running.delete(draft.key)
        next()
      }
    }
  }

  function fail(draft: AttachmentDraft, cause: unknown): void {
    const same = isApiError(cause) && cause.is('rate_limited', 'forbidden') ? drafts.value.filter((item) => item.status === 'waiting') : []
    // The ones that wait would only be told the same.
    for (const item of [draft, ...same]) {
      item.status = 'failed'
      item.error = errors.ofUpload(cause)
    }
  }

  function next(): void {
    for (const draft of drafts.value) {
      if (running.size >= atOnce || !target) break
      if (draft.status === 'waiting') void run(draft, target)
    }
    if (busy.value || running.size) return
    waiters.forEach((waiter) => waiter.resolve())
    waiters = []
  }

  function settled(): Promise<void> {
    return new Promise((resolve, reject) => {
      waiters.push({ resolve, reject })
      next()
    })
  }

  /**
   * Whether its end date is a date, or none. A field that is typed half looks empty to the page; only the browser knows, so
   * it is asked at the moment of sending.
   */
  function hasWholeDate(draft: AttachmentDraft): boolean {
    // Both, so that what the form before left counts once: an empty field after that is meant to be empty.
    const [wasHalf, isHalf] = [leftHalf.delete(draft.key), isHalfTyped?.(draft.key) ?? false]
    draft.isDateHalfTyped = wasHalf || isHalf
    return !draft.isDateHalfTyped
  }

  /** <AttachmentPicker>, which has the fields: whether the end date of this file is typed half. */
  function onAskDate(ask: (key: number) => boolean): void {
    isHalfTyped = ask
    onScopeDispose(() => {
      // A form makes room for the panel before the files are sent, and what is in its fields goes with it. Said once.
      for (const { key, isDateHalfTyped } of drafts.value) if (!isDateHalfTyped && ask(key)) leftHalf.add(key)
      if (isHalfTyped === ask) isHalfTyped = null
    })
  }

  /** Sends every file that is not there yet, but none with half a date. One whose answer got lost waits for retry(): a person has to look first. */
  async function upload(to: AttachmentTarget): Promise<{ left: number }> {
    target = { ...to }
    workspaceId = currentId.value
    for (const draft of drafts.value) if (isSendable(draft) && hasWholeDate(draft)) draft.status = 'waiting'
    await settled()
    return { left: drafts.value.filter((draft) => draft.status !== 'refused').length }
  }

  /** Sends one again after it failed. */
  function retry(key: number): void {
    const draft = find(key)
    if (!draft || !target || !['failed', 'unsure'].includes(draft.status) || !hasWholeDate(draft)) return
    draft.status = 'waiting'
    next()
  }

  function release(): void {
    const controllers = [...running.values()]
    // First, so that what the cancelled ones still answer finds nothing to do.
    running.clear()
    controllers.forEach((controller) => controller.abort())
    for (const draft of drafts.value) if (draft.preview) URL.revokeObjectURL(draft.preview)
    drafts.value = []
    target = null
    waiters.forEach((waiter) => waiter.reject(new DOMException('The page was left.', 'AbortError')))
    waiters = []
  }

  onRelease(() => {
    if (busy.value) toasts.push(t('attachments.given_up'), 'attention')
    release()
  })

  /** Runs for every file that arrived, for as long as the caller is on screen. */
  function onUploaded(handle: (attachment: Attachment) => void): void {
    uploadedHandlers.add(handle)
    onScopeDispose(() => uploadedHandlers.delete(handle))
  }

  /** Runs when an answer got lost: time to load the record's files again. */
  function onUnsure(handle: () => void): void {
    unsureHandlers.add(handle)
    onScopeDispose(() => unsureHandlers.delete(handle))
  }

  return { drafts, busy, sendable, add, remove, cancel, retry, upload, onUploaded, onUnsure, onAskDate }
}
