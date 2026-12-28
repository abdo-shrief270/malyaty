<script setup lang="ts">
// A labelled text input. `error` takes the message of a field from useFormSubmit().fieldError('name').
const model = defineModel<string>({ default: '' })

withDefaults(
  defineProps<{
    label: string
    type?: 'text' | 'email' | 'password' | 'tel' | 'search' | 'url'
    name?: string
    hint?: string
    error?: string | null
    required?: boolean
    disabled?: boolean
    readonly?: boolean
    autocomplete?: string
    inputmode?: 'text' | 'numeric' | 'decimal' | 'email' | 'tel' | 'url' | 'search'
    placeholder?: string
    maxlength?: number
    /** `ltr` for values that are always left to right (email, codes), also inside an Arabic page. */
    dir?: 'ltr' | 'rtl' | 'auto'
    hideLabel?: boolean
  }>(),
  {
    type: 'text',
    name: undefined,
    hint: undefined,
    error: undefined,
    required: false,
    disabled: false,
    readonly: false,
    autocomplete: undefined,
    inputmode: undefined,
    placeholder: undefined,
    maxlength: undefined,
    dir: undefined,
    hideLabel: false,
  },
)
</script>

<template>
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="hint" :error="error" :required="required" :hide-label="hideLabel">
    <input
      :id="id"
      v-model="model"
      :type="type"
      :name="name"
      :required="required"
      :disabled="disabled"
      :readonly="readonly"
      :autocomplete="autocomplete"
      :inputmode="inputmode"
      :placeholder="placeholder"
      :maxlength="maxlength"
      :dir="dir"
      :aria-describedby="describedBy"
      :aria-invalid="invalid || undefined"
      class="min-h-12 w-full rounded-button border bg-ground px-4 text-body text-ink disabled:bg-surface disabled:text-muted read-only:bg-surface"
      :class="[invalid ? 'border-danger' : 'border-muted/70', dir === 'ltr' ? 'text-start' : '']"
    >
  </UiField>
</template>
