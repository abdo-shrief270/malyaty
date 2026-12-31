<script setup lang="ts">
// The photo the member sent with a message. Always as high as this, so that the chat does not jump when it comes.
const props = defineProps<{ load: () => Promise<Blob> | Blob }>()

const { t } = useI18n()
const photo = useLoad(async () => props.load())
const url = useObjectUrl(photo.data)
// It is kept for 30 days.
const isGone = computed(() => isApiError(photo.error.value) && photo.error.value.status === 404)
</script>

<template>
  <img v-if="url" :src="url" :alt="t('assistant.photo.sent')" class="h-48 max-w-full rounded-tile object-cover" data-testid="photo" >
  <div v-else-if="photo.error.value" class="flex h-48 w-40 max-w-full flex-col items-center justify-center gap-2 rounded-tile bg-surface p-3 text-center text-caption text-muted" data-testid="photo-missing">
    {{ t(isGone ? 'assistant.photo.gone' : 'assistant.photo.failed') }}
    <UiButton v-if="!isGone" variant="secondary" size="sm" @click="photo.reload()">{{ t('states.retry') }}</UiButton>
  </div>
  <div v-else role="status" class="skeleton h-48 w-36 rounded-tile"><span class="sr-only">{{ t('states.loading') }}</span></div>
</template>
