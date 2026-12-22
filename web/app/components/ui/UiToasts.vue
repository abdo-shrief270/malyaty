<script setup lang="ts">
// Where toasts appear (useToasts()): a live region at the bottom of the screen, announced by screen readers.
// Each layout that can show them renders this once.
const { toasts, dismiss } = useToasts()
const { t } = useI18n()

const icons = { info: 'info', positive: 'circle-check', attention: 'circle-alert', danger: 'circle-alert' } as const
</script>

<template>
  <div class="pointer-events-none fixed inset-x-0 bottom-0 z-50 flex flex-col items-center gap-2 p-4" aria-live="polite" aria-atomic="false" data-testid="toasts">
    <div
      v-for="toast in toasts"
      :key="toast.id"
      class="pointer-events-auto flex w-full max-w-md items-start gap-3 rounded-button bg-ink px-4 py-3 text-white"
      :role="toast.kind === 'danger' ? 'alert' : 'status'"
      :data-kind="toast.kind"
    >
      <UiIcon :name="icons[toast.kind]" :size="22" class="mt-0.5" />
      <p class="text-body min-w-0 flex-1 break-words">{{ toast.message }}</p>
      <button type="button" class="-my-2 -me-2 inline-flex size-11 shrink-0 items-center justify-center rounded-full hover:bg-white/15 focus-visible:outline-white" :aria-label="t('common.dismiss')" @click="dismiss(toast.id)">
        <UiIcon name="x" :size="20" />
      </button>
    </div>
  </div>
</template>
