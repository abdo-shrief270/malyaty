<script setup lang="ts">
import type { AttachmentDraft, AttachmentUploads } from '../composables/useAttachmentUploads'

// Choose files, drop them here or take a photo, say what each one is, and follow it on its way. The files live in
// `uploads` (useAttachmentUploads(), which also says how a form sends them once its record exists).
//
//   <AttachmentPicker :uploads="files" />
//
//   listed      the record's files are on screen above this, which is where to look when an answer got lost
//   check       those are being loaded again, or that failed: trying again waits until a person can look
//
// Inside a <form> it submits nothing by itself. <AttachmentsPanel> has one of these already.
const props = withDefaults(defineProps<{ uploads: AttachmentUploads; listed?: boolean; check?: 'running' | 'failed' | null }>(), { listed: false, check: null })

const { t, locale } = useI18n()
const id = useId()
const root = ref<HTMLElement | null>(null)
const chooser = ref<HTMLInputElement | null>(null)
const camera = ref<HTMLInputElement | null>(null)

const drafts = computed(() => props.uploads.drafts.value)
const kinds = computed(() => attachmentKinds.map((value) => ({ value, label: t(`attachments.kinds.${value}`) })))
const percent = (share: number): number => Math.floor(share * 100)

function onChosen(event: Event): void {
  const input = event.target as HTMLInputElement
  props.uploads.add(input.files ?? [])
  // So that the same file can be chosen again.
  input.value = ''
}

// --- an end date that is typed half -------------------------------------------------------------------------------------
props.uploads.onAskDate((key) => isDateHalfTyped(root.value?.querySelector(`[data-draft-key="${key}"]`), 'expires_on'))
function onDate(event: Event, draft: AttachmentDraft): void {
  if (!(event.target as HTMLInputElement).validity?.badInput) draft.isDateHalfTyped = false
}

// --- drop -----------------------------------------------------------------------------------------------------------
const over = ref(false)

const hasFiles = (event: DragEvent): boolean => event.dataTransfer?.types.includes('Files') ?? false

function onDragOver(event: DragEvent): void {
  if (!hasFiles(event)) return
  event.preventDefault()
  over.value = true
}

function onDragLeave(event: DragEvent): void {
  if (!root.value?.contains(event.relatedTarget as Node | null)) over.value = false
}

function onDrop(event: DragEvent): void {
  if (!event.dataTransfer || !hasFiles(event)) return
  event.preventDefault()
  over.value = false
  // A folder comes along as a file that cannot be read.
  const folders = [...event.dataTransfer.items].map((item) => item.webkitGetAsEntry?.()?.isDirectory ?? false)
  props.uploads.add([...event.dataTransfer.files].filter((_file, index) => !folders[index]))
}

// --- the focus --------------------------------------------------------------------------------------------------------
// A file has other buttons in each state, and none once it is there or taken off. When the one in use goes away, the
// focus stays with its file, on no button: a second press of the key must not do something else. Without the file it
// goes to the start of the picker.
watch(
  () => drafts.value.map((draft) => `${draft.key} ${draft.status}`).join(),
  async () => {
    // Before the page shows the change.
    const file = document.activeElement?.closest<HTMLElement>('[data-draft]')
    if (!file || !root.value?.contains(file)) return
    const held = document.activeElement
    await nextTick()
    if (held?.isConnected && !held.matches(':disabled')) return
    const next = file.isConnected ? file : root.value?.querySelector('button')
    next?.focus()
  },
)
</script>

<template>
  <div
    ref="root"
    class="flex flex-col gap-4 rounded-tile border border-dashed p-4"
    :class="over ? 'border-primary bg-primary-soft' : 'border-muted/70'"
    data-testid="attachment-picker"
    @dragenter="onDragOver"
    @dragover="onDragOver"
    @dragleave="onDragLeave"
    @drop="onDrop"
  >
    <div class="flex flex-wrap items-center gap-3">
      <UiButton variant="soft" size="sm" icon="paperclip" :aria-describedby="`${id}-hint`" data-testid="choose-files" @click="chooser?.click()">{{ t('attachments.choose') }}</UiButton>
      <!-- Only where there is a camera to point: a phone or a tablet. -->
      <span class="hidden pointer-coarse:contents">
        <UiButton variant="soft" size="sm" icon="camera" data-testid="take-photo" @click="camera?.click()">{{ t('attachments.photo') }}</UiButton>
      </span>
      <p :id="`${id}-hint`" class="min-w-48 flex-1 text-caption text-muted">
        <span class="pointer-coarse:hidden">{{ t('attachments.drop') }}{{ ' ' }}</span>{{ t('attachments.accepted', { size: formatBytes(maxAttachmentBytes, locale) }) }}
      </p>
      <input ref="chooser" type="file" multiple hidden :accept="attachmentAccept" data-testid="file-input" @change="onChosen">
      <input ref="camera" type="file" hidden accept="image/*" capture="environment" data-testid="camera-input" @change="onChosen">
    </div>

    <ul v-if="drafts.length" class="flex flex-col gap-3" :aria-label="t('attachments.chosen')" data-testid="drafts">
      <li v-for="draft in drafts" :key="draft.key" tabindex="-1" class="flex flex-col gap-3 rounded-tile bg-ground p-4" :data-draft="draft.file.name" :data-draft-key="draft.key" :data-status="draft.status">
        <div class="flex items-center gap-3">
          <img v-if="draft.preview" :src="draft.preview" alt="" class="size-12 shrink-0 rounded-nav object-cover">
          <span v-else class="inline-flex size-12 shrink-0 items-center justify-center rounded-nav bg-surface text-muted"><UiIcon :name="fileIcon(draft.file.type)" /></span>
          <div class="min-w-0 flex-1">
            <p class="text-row wrap-anywhere text-ink"><bdi>{{ draft.file.name }}</bdi></p>
            <p class="text-caption text-muted">{{ formatBytes(draft.file.size, locale) }}</p>
          </div>
          <UiButton
            v-if="['waiting', 'sending', 'saving'].includes(draft.status)"
            variant="secondary"
            size="sm"
            :aria-label="t('attachments.cancel_of', { name: draft.file.name })"
            data-testid="cancel-upload"
            @click="uploads.cancel(draft.key)"
          >
            {{ t('common.cancel') }}
          </UiButton>
          <UiIconButton v-else-if="draft.status !== 'unsure'" icon="x" :label="t('attachments.take_off', { name: draft.file.name })" data-testid="remove-draft" @click="uploads.remove(draft.key)" />
        </div>

        <div v-if="draft.status === 'ready' || draft.status === 'failed'" class="grid gap-3 sm:grid-cols-2">
          <UiSelect v-model="draft.kind" :label="t('attachments.kind')" :options="kinds" name="kind" />
          <UiField v-if="canExpire(draft.kind)" v-slot="{ id: field, describedBy, invalid }" :label="t('attachments.expires_on')" :hint="t('attachments.expires_hint')" :error="draft.isDateHalfTyped ? t('attachments.errors.half_date') : undefined">
            <input :id="field" v-model="draft.expiresOn" type="date" name="expires_on" min="1900-01-01" max="2200-12-31" :aria-describedby="describedBy" :aria-invalid="invalid || undefined" class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink" :class="invalid ? 'border-danger' : 'border-muted/70'" @input="onDate($event, draft)" @blur="onDate($event, draft)">
          </UiField>
        </div>

        <p v-if="draft.status === 'waiting'" class="text-caption text-muted">{{ t('attachments.waiting') }}</p>
        <div v-else-if="draft.status === 'sending' || draft.status === 'saving'" class="flex flex-col gap-1.5">
          <div
            role="progressbar"
            :aria-label="t('attachments.progress_of', { name: draft.file.name })"
            aria-valuemin="0"
            aria-valuemax="100"
            :aria-valuenow="percent(draft.progress)"
            :aria-valuetext="draft.status === 'saving' ? t('attachments.saving') : undefined"
            class="h-2 overflow-hidden rounded-full bg-line"
          >
            <div class="h-full rounded-full bg-primary" :style="{ inlineSize: `${percent(draft.progress)}%` }" />
          </div>
          <p class="text-caption text-muted">{{ draft.status === 'saving' ? t('attachments.saving') : t('attachments.sending', { percent: percent(draft.progress) }) }}</p>
        </div>
        <template v-else-if="draft.status === 'unsure'">
          <p role="alert" class="text-body text-ink">{{ listed ? t('attachments.unsure_listed') : t('attachments.unsure') }}</p>
          <div class="flex flex-wrap gap-3">
            <UiButton variant="secondary" size="sm" data-testid="arrived" @click="uploads.remove(draft.key)">{{ t('attachments.arrived') }}</UiButton>
            <UiButton variant="secondary" size="sm" :loading="check === 'running'" :disabled="check === 'failed'" :aria-label="t('attachments.retry_of', { name: draft.file.name })" data-testid="retry-upload" @click="uploads.retry(draft.key)">{{ t('states.retry') }}</UiButton>
          </div>
        </template>
        <template v-else-if="draft.error">
          <p role="alert" class="text-body font-semibold text-danger">{{ draft.error }}</p>
          <div v-if="draft.status === 'failed'">
            <UiButton variant="secondary" size="sm" :aria-label="t('attachments.retry_of', { name: draft.file.name })" data-testid="retry-upload" @click="uploads.retry(draft.key)">{{ t('states.retry') }}</UiButton>
          </div>
        </template>
      </li>
    </ul>
  </div>
</template>
