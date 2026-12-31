<script setup lang="ts" generic="T extends string">
// One of a few, as round buttons. The parent owns the value and decides whether it changes.
defineProps<{ label: string; choices: { value: T; label: string }[]; modelValue: T; disabled?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [value: T] }>()
</script>

<template>
  <div role="group" :aria-label="label" class="flex flex-wrap gap-2">
    <button
      v-for="choice in choices"
      :key="choice.value"
      type="button"
      class="inline-flex min-h-11 items-center rounded-full border border-transparent px-4 text-button transition-colors disabled:cursor-not-allowed lg:min-h-10"
      :class="choice.value === modelValue ? 'bg-primary-soft text-primary-strong' : 'bg-quiet text-ink hover:bg-line disabled:opacity-60'"
      :aria-pressed="choice.value === modelValue"
      :disabled="disabled"
      :data-choice="choice.value"
      @click="emit('update:modelValue', choice.value)"
    >
      {{ choice.label }}
    </button>
  </div>
</template>
