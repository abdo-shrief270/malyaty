<script setup lang="ts">
import type { Attachment } from '../types/attachments'

// One file of a record: its picture or an icon, what it is, and Open, Download, Delete. <AttachmentsPanel> uses it.
const props = withDefaults(defineProps<{ attachment: Attachment; canDelete?: boolean }>(), { canDelete: false })

const emit = defineEmits<{ view: []; remove: []; gone: [] }>()

const { t, locale } = useI18n()
const files = useAttachmentFile()
const errors = useAttachmentErrors()

const isImage = computed(() => isShowableImage(props.attachment.mime))
const isPdf = computed(() => props.attachment.mime === 'application/pdf')
const facts = computed(() => [
  t(`attachments.kinds.${props.attachment.kind}`),
  t(`attachments.types.${fileTypeKey(props.attachment.mime)}`),
  formatBytes(props.attachment.size, locale.value),
  formatDate(props.attachment.created_at, locale.value),
])

// --- the picture ----------------------------------------------------------------------------------------------------
// The link that came with the record. Later answers bring other links to the same picture, which stays as it is. Its
// time may be over before the picture scrolls into view: then a fresh one is asked for, once.
const thumbnail = ref<string | null>(isImage.value ? props.attachment.download_url : null)
let asked = false

async function onThumbnailError(): Promise<void> {
  thumbnail.value = null
  if (asked) return
  asked = true
  thumbnail.value = await files.fresh(props.attachment.id).then(
    (attachment) => attachment.download_url,
    () => null,
  )
}

// --- open and download ----------------------------------------------------------------------------------------------
const busy = ref(false)
const failure = ref<string | null>(null)

async function run(action: (id: string) => Promise<void>): Promise<void> {
  if (busy.value) return
  busy.value = true
  failure.value = null
  try {
    await action(props.attachment.id)
  } catch (cause) {
    if (isApiError(cause) && cause.code === 'not_found') emit('gone')
    else if ((cause as { name?: string } | null)?.name !== 'AbortError') failure.value = errors.ofOpening(cause)
  } finally {
    busy.value = false
  }
}

// A picture opens here, a PDF in a tab of its own; the browser cannot show the rest, so it saves it.
function open(): void {
  if (isImage.value) emit('view')
  else void run(isPdf.value ? files.openPdf : files.download)
}

const openLabel = computed(() => t(isImage.value ? 'attachments.open_of' : isPdf.value ? 'attachments.open_tab_of' : 'attachments.download_of', { name: props.attachment.original_name }))
</script>

<template>
  <li class="flex flex-col gap-1 py-3" :data-attachment-id="attachment.id">
    <div class="flex items-center gap-2">
      <button type="button" class="flex min-h-14 min-w-0 flex-1 items-center gap-3 rounded-nav text-start hover:bg-line" :aria-label="openLabel" :aria-describedby="`facts-${attachment.id}`" :disabled="busy" data-testid="open-file" @click="open">
        <img v-if="thumbnail" :src="thumbnail" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer" class="size-14 shrink-0 rounded-nav bg-line object-cover" @error="onThumbnailError">
        <span v-else class="inline-flex size-14 shrink-0 items-center justify-center rounded-nav bg-ground text-muted" data-testid="file-tile"><UiIcon :name="fileIcon(attachment.mime)" /></span>
        <span class="min-w-0 flex-1">
          <span class="line-clamp-2 text-row wrap-anywhere text-ink"><bdi>{{ attachment.original_name }}</bdi></span>
          <span :id="`facts-${attachment.id}`" class="block text-caption text-muted">
            <span v-for="(fact, index) in facts" :key="index">{{ index ? ' · ' : '' }}<bdi class="whitespace-nowrap">{{ fact }}</bdi></span>
            <span v-if="attachment.expires_on" class="block">{{ t('attachments.ends_on', { date: formatDate(attachment.expires_on, locale) }) }}</span>
          </span>
        </span>
      </button>
      <UiIconButton icon="download" :label="t('attachments.download_of', { name: attachment.original_name })" :disabled="busy" data-testid="download-file" @click="run(files.download)" />
      <UiIconButton v-if="canDelete" icon="trash" :label="t('attachments.delete_of', { name: attachment.original_name })" :disabled="busy" data-testid="delete-file" @click="emit('remove')" />
    </div>
    <p v-if="busy" role="status" class="text-caption text-muted">{{ t('attachments.fetching') }}</p>
    <p v-if="failure" role="alert" class="text-caption font-semibold text-danger">{{ failure }}</p>
  </li>
</template>
