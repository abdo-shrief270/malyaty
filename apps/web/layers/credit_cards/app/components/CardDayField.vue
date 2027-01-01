<script setup lang="ts">
// A day that has come, in the dialogs of a card.
const model = defineModel<string>({ required: true })
defineProps<{ label: string; name: string; max: string; error?: string }>()
</script>

<template>
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :error="error" required>
    <input
      :id="id"
      v-model="model"
      type="date"
      :name="name"
      :min="FIRST_ENTRY_DAY"
      :max="max"
      required
      :aria-describedby="describedBy"
      :aria-invalid="invalid || undefined"
      class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
      :class="invalid ? 'border-danger' : 'border-muted/70'"
    >
  </UiField>
</template>
