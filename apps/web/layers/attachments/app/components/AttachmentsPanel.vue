<script setup lang="ts">
import type { AttachmentUploads } from '../composables/useAttachmentUploads'
import type { Attachment, AttachmentKind } from '../types/attachments'

// The files of a record, on that record's page: see, open, add and delete them. The first list is the one the record's
// own answer carries; `load` gets it again and is called after a lost connection and when a file turns out to be gone.
//
//   <AttachmentsPanel
//     v-model:attachments="due.attachments"
//     type="due"
//     :record-id="due.id"
//     :can="due.can"
//     :load="async () => (await api.get<ApiData<Due>>(`/dues/${due.id}`)).data.attachments"
//   />
//
//   type          the `attachable_type` the record's module registered
//   can.update    whether the member may change the record; the `attachments.*` permissions are looked at here
//   defaultKind   what a new file is unless the person says otherwise (default `receipt`)
//   uploads       files a form collected before the record existed (useAttachmentUploads()), to go on with them here
//
// `load` must not take the panel off the screen while it runs: that would give up the uploads.
const attachments = defineModel<Attachment[]>('attachments', { required: true })

const props = defineProps<{
  type: string
  recordId: string
  can: { update: boolean }
  load: () => Promise<Attachment[]>
  title?: string
  defaultKind?: AttachmentKind
  uploads?: AttachmentUploads
}>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { can: holds } = useCapabilities()
const toasts = useToasts()
const errors = useAttachmentErrors()
const files = props.uploads ?? useAttachmentUploads({ defaultKind: props.defaultKind })

const root = ref<HTMLElement | null>(null)
const canView = computed(() => holds('attachments.view'))
const canAdd = computed(() => props.can.update && holds('attachments.create'))
const canDelete = computed(() => props.can.update && holds('attachments.delete'))

// --- the list -------------------------------------------------------------------------------------------------------
// Kept here as well: two files can arrive before the parent has handed back the first change.
const list = shallowRef<Attachment[]>(attachments.value)
watch(attachments, (value) => (list.value = value))
let changes = 0

function put(value: Attachment[]): void {
  list.value = value
  attachments.value = value
}

function change(value: Attachment[]): void {
  changes += 1
  put(value)
}

/** The button somebody used, or the file it belonged to, is gone, and the focus with it. */
async function takeFocus(): Promise<void> {
  await nextTick()
  const held = document.activeElement
  if (!held || held === document.body || held.matches(':disabled') || held.closest('dialog:not([open])')) root.value?.focus()
}

const checking = ref(false)
const checkFailed = ref(false)
let onScreen = true
onBeforeUnmount(() => (onScreen = false))

/** Asks for the record's files again, once more when one came or went meanwhile. */
async function check(): Promise<void> {
  if (checking.value) {
    changes += 1
    return
  }
  checking.value = true
  checkFailed.value = false
  try {
    for (;;) {
      const before = changes
      const value = await props.load()
      if (!onScreen) return
      if (before !== changes) continue
      put(value)
      break
    }
  } catch {
    checkFailed.value = true
  } finally {
    checking.value = false
  }
}

function checkAgain(): void {
  void check()
  void takeFocus()
}

// --- adding ---------------------------------------------------------------------------------------------------------
let arrived = 0
files.onUploaded((attachment) => {
  arrived += 1
  if (!list.value.some((item) => item.id === attachment.id)) change([...list.value, attachment])
})
files.onUnsure(() => void check())
watch(files.busy, (busy) => {
  if (busy || !arrived) return
  toasts.success(t('attachments.added', { count: arrived }))
  arrived = 0
})
// A form went before: some files may have arrived already.
if (props.uploads) onMounted(check)

async function upload(): Promise<void> {
  // Rejects when the page is left, which is nobody's concern then.
  files.upload({ type: props.type, id: props.recordId }).catch(() => undefined)
  await nextTick()
  // A date that is typed half.
  const wrong = root.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong) wrong.focus()
  else await takeFocus()
}

// --- viewing --------------------------------------------------------------------------------------------------------
const images = computed(() => list.value.filter((item) => isShowableImage(item.mime)))
const shown = ref<string | null>(null)

/** Somebody else deleted it, or the member may not see it any more. */
function gone(attachment: Attachment): void {
  if (shown.value === attachment.id) shown.value = null
  change(list.value.filter((item) => item.id !== attachment.id))
  toasts.push(t('attachments.errors.gone'), 'attention')
  void check()
  void takeFocus()
}

// --- deleting -------------------------------------------------------------------------------------------------------
const target = ref<Attachment | null>(null)
const askOpen = ref(false)
const deleting = ref(false)
const refusal = ref<string | null>(null)

function question(attachment: Attachment): void {
  target.value = attachment
  refusal.value = null
  askOpen.value = true
}

async function remove(): Promise<void> {
  const attachment = target.value
  if (!attachment || deleting.value) return
  deleting.value = true
  refusal.value = null
  try {
    await api.delete(`/attachments/${attachment.id}`)
    change(list.value.filter((item) => item.id !== attachment.id))
    toasts.success(t('attachments.deleted'))
  } catch (cause) {
    if (!isApiError(cause) || cause.code !== 'not_found') {
      refusal.value = errors.ofChange(cause)
      return
    }
    gone(attachment)
  } finally {
    deleting.value = false
  }
  askOpen.value = false
  await takeFocus()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="rounded-card" data-testid="attachments-panel">
    <UiCard :title="title ?? t('attachments.title')">
      <p v-if="!canView" class="text-body text-muted" data-testid="attachments-no-access">{{ t('attachments.no_access') }}</p>
      <div v-else class="flex flex-col gap-4">
        <UiList v-if="list.length" data-testid="attachments">
          <AttachmentRow v-for="item in list" :key="item.id" :attachment="item" :can-delete="canDelete" @view="shown = item.id" @remove="question(item)" @gone="gone(item)" />
        </UiList>
        <p v-else class="text-body text-muted" data-testid="attachments-empty">{{ canAdd ? t('attachments.empty_add') : t('attachments.empty') }}</p>

        <UiNotice v-if="checkFailed" kind="attention" data-testid="check-failed">
          {{ t('attachments.check_failed') }}
          <template #action>
            <UiButton variant="secondary" size="sm" @click="checkAgain">{{ t('attachments.check_again') }}</UiButton>
          </template>
        </UiNotice>

        <template v-if="canAdd">
          <AttachmentPicker :uploads="files" listed :check="checking ? 'running' : checkFailed ? 'failed' : null" />
          <div v-if="files.sendable.value">
            <UiButton icon="upload" data-testid="upload" @click="upload">{{ t('attachments.upload', { count: files.sendable.value }) }}</UiButton>
          </div>
        </template>
      </div>
    </UiCard>

    <AttachmentViewer v-model:current="shown" :images="images" @gone="gone" />
    <UiConfirmDialog
      v-model:open="askOpen"
      class="wrap-anywhere"
      :title="t('attachments.delete_title', { name: target?.original_name ?? '' })"
      :message="t('attachments.delete_text')"
      :confirm-label="t('common.delete')"
      danger
      :pending="deleting"
      :error="refusal"
      @confirm="remove"
    />
  </div>
</template>
