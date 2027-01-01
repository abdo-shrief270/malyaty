<script setup lang="ts">
import type { UnsavedGuard } from '../composables/useUnsavedGuard'

// A dialog with a form in it: with something typed, Escape and a press beside it ask first (useUnsavedGuard()).
const open = defineModel<boolean>('open', { default: false })
const props = withDefaults(defineProps<{ title: string; description?: string; guard: UnsavedGuard; dirty: boolean; pending?: boolean }>(), { description: undefined, pending: false })

const close = (): void => void props.guard.attempt(() => (open.value = false))
const isAsking = computed(() => props.dirty && !props.pending)
defineExpose({ close })
</script>

<template>
  <div class="contents">
    <UiDialog v-model:open="open" :title="title" :description="description" :locked="pending || dirty" @cancel.self="isAsking && close()" @click.self="isAsking && close()">
      <slot />
      <template #actions><slot name="actions" :close="close" /></template>
    </UiDialog>
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
