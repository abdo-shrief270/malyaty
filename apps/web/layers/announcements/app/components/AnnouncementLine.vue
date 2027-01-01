<script setup lang="ts">
import { Megaphone } from '@lucide/vue'

// An announcement as somebody in the app sees it. In the panel it is a picture of that: nothing in it can be used.
defineProps<{ text: string; to?: string | null; closable?: boolean; preview?: boolean }>()

defineEmits<{ close: [] }>()

const { t } = useI18n()
</script>

<template>
  <div class="flex items-center gap-3 rounded-tile bg-primary-soft px-4 py-3 text-ink lg:px-[18px]">
    <UiIcon :icon="Megaphone" :size="21" class="text-primary-strong" />
    <p class="min-w-0 flex-1 text-body font-semibold break-words" dir="auto">{{ text }}</p>
    <div v-if="to || closable" class="flex shrink-0 items-center gap-3" :inert="preview">
      <UiButton v-if="to" variant="link" :to="to" data-testid="announcement-open">{{ t('announcements.see') }}</UiButton>
      <UiIconButton v-if="closable" icon="x" :label="t('announcements.close')" data-testid="announcement-close" @click="$emit('close')" />
    </div>
  </div>
</template>
