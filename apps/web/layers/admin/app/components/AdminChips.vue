<script setup lang="ts">
// One of a few, as chips (docs/06 section 6: chips are for filters). `label` names the group for screen readers.
const model = defineModel<string>({ required: true })

defineProps<{ label: string; name: string; options: { value: string; label: string }[] }>()
</script>

<template>
  <div role="group" :aria-label="label" class="flex flex-wrap gap-2" :data-testid="name">
    <button
      v-for="option in options"
      :key="option.value"
      type="button"
      class="touch-area inline-flex min-h-[34px] items-center rounded-full border px-[13px] text-button transition-colors"
      :class="option.value === model ? 'border-transparent bg-primary-soft text-primary-strong forced-colors:border-[Highlight]' : 'border-transparent bg-quiet font-medium text-ink hover:bg-line'"
      :aria-pressed="option.value === model"
      :data-value="option.value"
      @click="model = option.value"
    >
      {{ option.label }}
    </button>
  </div>
</template>
