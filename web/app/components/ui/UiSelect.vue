<script setup lang="ts">
import { ChevronDown } from '@lucide/vue'

// A labelled native select: the platform's own picker on phones and full keyboard support for free.
const model = defineModel<string>({ default: '' })

withDefaults(
  defineProps<{
    label: string
    options: { value: string; label: string; disabled?: boolean }[]
    /** Text of an empty first choice ("Choose a role"). */
    placeholder?: string
    name?: string
    hint?: string
    error?: string | null
    required?: boolean
    disabled?: boolean
    hideLabel?: boolean
  }>(),
  { placeholder: undefined, name: undefined, hint: undefined, error: undefined, required: false, disabled: false, hideLabel: false },
)
</script>

<template>
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="hint" :error="error" :required="required" :hide-label="hideLabel">
    <div class="relative">
      <select
        :id="id"
        v-model="model"
        :name="name"
        :required="required"
        :disabled="disabled"
        :aria-describedby="describedBy"
        :aria-invalid="invalid || undefined"
        class="min-h-12 w-full appearance-none rounded-button border bg-ground ps-4 pe-11 text-body text-ink disabled:bg-surface disabled:text-muted"
        :class="invalid ? 'border-danger' : 'border-muted/70'"
      >
        <option v-if="placeholder !== undefined" value="" :disabled="required">{{ placeholder }}</option>
        <option v-for="option in options" :key="option.value" :value="option.value" :disabled="option.disabled">{{ option.label }}</option>
      </select>
      <ChevronDown :size="20" :stroke-width="1.75" aria-hidden="true" class="pointer-events-none absolute end-3.5 top-1/2 -translate-y-1/2 text-muted" />
    </div>
  </UiField>
</template>
