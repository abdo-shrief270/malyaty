<script setup lang="ts">
// Free text over several lines, for the notes of a contact and of an amount.
const model = defineModel<string>({ default: '' })

defineProps<{ label: string; hint?: string; error?: string | null }>()
</script>

<template>
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="hint" :error="error">
    <textarea
      :id="id"
      v-model="model"
      name="notes"
      rows="3"
      autocomplete="off"
      :maxlength="2000"
      :aria-describedby="describedBy"
      :aria-invalid="invalid || undefined"
      class="w-full rounded-button border bg-ground px-4 py-3 text-body text-ink"
      :class="invalid ? 'border-danger' : 'border-muted/70'"
    />
  </UiField>
</template>
