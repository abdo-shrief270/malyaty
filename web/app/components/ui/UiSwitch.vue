<script setup lang="ts">
// An on/off switch (role="switch"). The knob moves with a logical margin, so it mirrors in right-to-left. The
// state is the knob's position and a spoken "on/off", never colour alone.
const model = defineModel<boolean>({ default: false })

const props = withDefaults(defineProps<{ label: string; disabled?: boolean; loading?: boolean; hideLabel?: boolean }>(), {
  disabled: false,
  loading: false,
  hideLabel: false,
})

// The parent decides whether the change sticks (it may need the API's answer first): listen to `toggle` and set
// the model, or just use v-model.
const emit = defineEmits<{ toggle: [value: boolean] }>()

const id = useId()

function onClick(): void {
  if (props.disabled || props.loading) return
  // With a one-way `:model-value` the parent stays in charge, so the new value is worked out here.
  const next = !model.value
  model.value = next
  emit('toggle', next)
}
</script>

<template>
  <span class="inline-flex min-h-11 items-center gap-3">
    <button
      type="button"
      role="switch"
      :aria-checked="model"
      :aria-labelledby="`${id}-label`"
      :aria-busy="loading || undefined"
      :disabled="disabled"
      class="inline-flex h-8 w-[52px] shrink-0 items-center rounded-full transition-colors disabled:cursor-not-allowed disabled:opacity-50"
      :class="model ? 'bg-primary' : 'bg-muted/70'"
      @click="onClick"
    >
      <span class="size-6 rounded-full bg-white transition-[margin] motion-reduce:transition-none" :class="model ? 'ms-6' : 'ms-1'" />
    </button>
    <span :id="`${id}-label`" class="text-body text-ink" :class="{ 'sr-only': hideLabel }">{{ label }}</span>
  </span>
</template>
