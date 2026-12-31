<script setup lang="ts">
// An on/off switch (role="switch"). The knob moves with a logical margin, so it mirrors in right-to-left. The
// state is the knob's position and a spoken "on/off", never colour alone.
//
// The parent owns the value: with `v-model` it changes at once; with a one-way `:model-value` and `@toggle` it
// changes only when the parent says so, for example after the API accepted it. (defineModel would keep a value of
// its own in the one-way case and show a change that was refused.)
const props = withDefaults(defineProps<{ modelValue?: boolean; label: string; disabled?: boolean; loading?: boolean; hideLabel?: boolean }>(), {
  modelValue: false,
  disabled: false,
  loading: false,
  hideLabel: false,
})

const emit = defineEmits<{ 'update:modelValue': [value: boolean]; toggle: [value: boolean] }>()

const id = useId()

function onClick(): void {
  if (props.disabled || props.loading) return
  emit('update:modelValue', !props.modelValue)
  emit('toggle', !props.modelValue)
}
</script>

<template>
  <span class="inline-flex min-h-11 items-center gap-3">
    <button
      type="button"
      role="switch"
      :aria-checked="modelValue"
      :aria-labelledby="`${id}-label`"
      :aria-busy="loading || undefined"
      :disabled="disabled"
      class="inline-flex h-8 w-[52px] shrink-0 items-center rounded-full transition-colors disabled:cursor-not-allowed disabled:opacity-50"
      :class="modelValue ? 'bg-primary' : 'bg-muted/70'"
      @click="onClick"
    >
      <span class="size-6 rounded-full bg-white transition-[margin] motion-reduce:transition-none" :class="modelValue ? 'ms-6' : 'ms-1'" />
    </button>
    <span :id="`${id}-label`" class="text-body text-ink" :class="{ 'sr-only': hideLabel }">{{ label }}</span>
  </span>
</template>
