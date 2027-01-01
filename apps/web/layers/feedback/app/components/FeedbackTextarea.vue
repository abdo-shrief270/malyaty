<script setup lang="ts">
// A labelled text over several lines.
const model = defineModel<string>({ default: '' })

withDefaults(defineProps<{ label: string; name: string; rows?: number; maxlength?: number; hint?: string; error?: string }>(), { rows: 3, maxlength: 2000, hint: undefined, error: undefined })
</script>

<template>
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="hint" :error="error">
    <textarea
      :id="id"
      v-model="model"
      :name="name"
      :rows="rows"
      :maxlength="maxlength"
      :dir="model ? 'auto' : undefined"
      :aria-describedby="describedBy"
      :aria-invalid="invalid || undefined"
      class="w-full rounded-field border bg-ground px-4 py-3 text-body text-ink"
      :class="invalid ? 'border-danger' : 'border-muted/70'"
    />
  </UiField>
</template>
