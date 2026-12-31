<script setup lang="ts">
// Text of several lines, as it is printed on an invoice or goes into its mail. It grows with what is typed.
const model = defineModel<string>({ default: '' })
withDefaults(defineProps<{ label: string; name: string; max: number; rows?: number; hint?: string; error?: string | null; readonly?: boolean }>(), { rows: 3, hint: undefined, error: undefined, readonly: false })
</script>

<template>
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="hint" :error="error">
    <textarea
      :id="id"
      v-model="model"
      :name="name"
      :rows="rows"
      autocomplete="off"
      :maxlength="max"
      :readonly="readonly"
      :aria-describedby="describedBy"
      :aria-invalid="invalid || undefined"
      dir="auto"
      class="field-sizing-content min-h-11 w-full rounded-field border bg-ground px-4 py-2.5 text-body text-ink read-only:bg-surface"
      :class="invalid ? 'border-danger' : 'border-muted/70'"
    />
  </UiField>
</template>
