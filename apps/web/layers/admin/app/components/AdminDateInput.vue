<script setup lang="ts">
// A day, with the browser's own calendar. The value is `YYYY-MM-DD`, or empty.
const model = defineModel<string>({ default: '' })

withDefaults(defineProps<{ label: string; name: string; min?: string; max?: string; hint?: string; error?: string }>(), { min: undefined, max: undefined, hint: undefined, error: undefined })
</script>

<template>
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="hint" :error="error">
    <input :id="id" v-model="model" type="date" :name="name" :min="min || undefined" :max="max || undefined" :aria-describedby="describedBy" :aria-invalid="invalid || undefined" class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink" :class="invalid ? 'border-danger' : 'border-muted/70'">
  </UiField>
</template>
