<script setup lang="ts">
// An inline notice inside a screen: a refusal explained, a reminder, a confirmation that stays. The icon and the
// words carry the meaning; the colour only supports them. Errors and warnings are announced at once (role="alert").
const props = withDefaults(defineProps<{ kind?: 'info' | 'positive' | 'attention' | 'danger'; title?: string }>(), { kind: 'info', title: undefined })

const icons = { info: 'info', positive: 'circle-check', attention: 'circle-alert', danger: 'circle-alert' } as const
const colours = { info: 'text-primary-strong', positive: 'text-positive', attention: 'text-attention', danger: 'text-danger' } as const
const urgent = computed(() => props.kind === 'danger' || props.kind === 'attention')
</script>

<template>
  <div :role="urgent ? 'alert' : 'status'" class="flex items-start gap-3 rounded-tile bg-surface p-4" :data-kind="kind">
    <span :class="colours[kind]" class="mt-0.5"><UiIcon :name="icons[kind]" :size="22" /></span>
    <div class="min-w-0 flex-1">
      <p v-if="title" class="text-body font-bold" :class="colours[kind]">{{ title }}</p>
      <div class="text-body break-words text-ink"><slot /></div>
      <div v-if="$slots.action" class="mt-2 flex flex-wrap gap-2"><slot name="action" /></div>
    </div>
  </div>
</template>
