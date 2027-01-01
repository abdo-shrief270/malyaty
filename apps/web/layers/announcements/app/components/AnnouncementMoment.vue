<script setup lang="ts">
// A day and a time of day, with the browser's own calendar, in the time zone of this browser (toMomentField()).
const model = defineModel<string>({ default: '' })

defineProps<{ label: string; name: string; hint?: string; error?: string }>()
</script>

<template>
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="hint" :error="error">
    <!-- The limits are the API's; they also keep the year at four digits. -->
    <input
      :id="id"
      v-model="model"
      type="datetime-local"
      :name="name"
      min="2020-01-02T00:00"
      max="2099-12-30T23:59"
      :aria-describedby="describedBy"
      :aria-invalid="invalid || undefined"
      class="min-h-11 w-full min-w-0 rounded-field border bg-ground px-4 text-body text-ink"
      :class="invalid ? 'border-danger' : 'border-muted/70'"
    >
  </UiField>
</template>
