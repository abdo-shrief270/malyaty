<script setup lang="ts">
import type { Attachment } from '../types/attachments'

// The pictures of a record, large, one at a time. `current` is the id of the one on screen, null when closed. Arrow
// keys go to the next and the one before, Escape closes, and the focus goes back to what opened it (<UiDialog>).
const current = defineModel<string | null>('current', { default: null })

const props = defineProps<{ images: Attachment[] }>()
const emit = defineEmits<{ gone: [attachment: Attachment] }>()

const { t, localeProperties } = useI18n()
const files = useAttachmentFile()
const errors = useAttachmentErrors()

const index = computed(() => props.images.findIndex((image) => image.id === current.value))
const image = computed(() => props.images[index.value] ?? null)
const title = ref('')

const link = ref<string | null>(null)
const state = ref<'loading' | 'shown' | 'failed'>('loading')
const failure = ref<string | null>(null)
let latest = 0

async function load(): Promise<void> {
  const call = ++latest
  const wanted = image.value
  link.value = null
  failure.value = null
  state.value = 'loading'
  if (!wanted) return
  title.value = wanted.original_name
  try {
    const { download_url: url } = await files.fresh(wanted.id)
    if (call === latest) link.value = url
  } catch (cause) {
    if (call !== latest) return
    if (isApiError(cause) && cause.code === 'not_found') emit('gone', wanted)
    else fail(errors.ofOpening(cause))
  }
}

function fail(message: string): void {
  link.value = null
  failure.value = message
  state.value = 'failed'
}

watch(() => image.value?.id, load, { immediate: true })

function close(): void {
  current.value = null
}

function step(by: 1 | -1): void {
  const count = props.images.length
  if (count > 1) current.value = props.images[(index.value + by + count) % count]!.id
}

function onKeydown(event: KeyboardEvent): void {
  const forward = localeProperties.value.dir === 'rtl' ? 'ArrowLeft' : 'ArrowRight'
  if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return
  event.preventDefault()
  step(event.key === forward ? 1 : -1)
}

// --- download -------------------------------------------------------------------------------------------------------
const saving = ref(false)

async function download(): Promise<void> {
  const wanted = image.value
  if (!wanted) return
  saving.value = true
  try {
    await files.download(wanted.id)
  } catch (cause) {
    if (isApiError(cause) && cause.code === 'not_found') emit('gone', wanted)
    else if (isApiError(cause)) failure.value = errors.ofOpening(cause)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <UiDialog
    :open="!!image"
    :title="title"
    class="wrap-anywhere w-[min(64rem,calc(100vw-2rem))]!"
    data-testid="viewer"
    @update:open="(open: boolean) => open || close()"
    @keydown="onKeydown"
  >
    <template v-if="image">
      <div class="flex h-[60dvh] items-center justify-center rounded-tile bg-surface">
        <img
          v-if="link"
          v-show="state === 'shown'"
          :key="image.id"
          :src="link"
          :alt="t('attachments.viewer.alt', { kind: t(`attachments.kinds.${image.kind}`), name: image.original_name })"
          referrerpolicy="no-referrer"
          class="max-h-full max-w-full rounded-nav object-contain"
          @load="state = 'shown'"
          @error="fail(t('attachments.viewer.failed'))"
        >
        <p v-if="state === 'loading'" role="status" class="text-body text-muted">{{ t('states.loading') }}</p>
        <UiButton v-else-if="state === 'failed'" variant="secondary" size="sm" data-testid="viewer-retry" @click="load">{{ t('states.retry') }}</UiButton>
      </div>
      <p v-if="failure" role="alert" class="text-body text-ink">{{ failure }}</p>
    </template>
    <template #actions>
      <div v-if="images.length > 1" class="me-auto flex items-center gap-2">
        <UiIconButton icon="chevron-left" class="rtl:-scale-x-100" :label="t('attachments.viewer.previous')" data-testid="viewer-previous" @click="step(-1)" />
        <p class="text-caption text-muted" aria-live="polite">{{ t('attachments.viewer.position', { index: index + 1, count: images.length }) }}</p>
        <UiIconButton icon="chevron-right" class="rtl:-scale-x-100" :label="t('attachments.viewer.next')" data-testid="viewer-next" @click="step(1)" />
      </div>
      <UiButton variant="secondary" size="sm" icon="download" :loading="saving" data-testid="viewer-download" @click="download">{{ t('attachments.download') }}</UiButton>
      <UiButton variant="secondary" size="sm" data-testid="viewer-close" @click="close">{{ t('attachments.viewer.close') }}</UiButton>
    </template>
  </UiDialog>
</template>
