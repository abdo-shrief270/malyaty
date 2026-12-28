<script setup lang="ts">
// Label, hint and error around one control. The slot gets the ids to wire up: `id` for the control,
// `describedBy` for aria-describedby, `invalid` for aria-invalid. <UiInput> and <UiSelect> use it; use it
// directly around a custom control.
const props = withDefaults(defineProps<{ label: string; hint?: string; error?: string | null; required?: boolean; hideLabel?: boolean }>(), {
  hint: undefined,
  error: undefined,
  required: false,
  hideLabel: false,
})

const id = useId()
const hintId = `${id}-hint`
const errorId = `${id}-error`
const describedBy = computed(() => [props.error ? errorId : null, props.hint ? hintId : null].filter(Boolean).join(' ') || undefined)
</script>

<template>
  <div class="flex flex-col gap-1.5">
    <label :for="id" class="text-body font-semibold text-ink" :class="{ 'sr-only': hideLabel }">
      {{ label }}
      <span v-if="required" aria-hidden="true" class="text-danger">*</span>
    </label>
    <slot :id="id" :described-by="describedBy" :invalid="!!error" />
    <p v-if="hint" :id="hintId" class="text-caption text-muted">{{ hint }}</p>
    <p v-if="error" :id="errorId" class="text-caption font-semibold text-danger" role="alert">{{ error }}</p>
  </div>
</template>
