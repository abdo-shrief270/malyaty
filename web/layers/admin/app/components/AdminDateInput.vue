<script setup lang="ts">
// A day, with the browser's own calendar. The value is `YYYY-MM-DD`, or empty.
const model = defineModel<string>({ default: '' })

defineProps<{ label: string; name: string; min?: string; max?: string }>()
</script>

<template>
  <UiField v-slot="{ id, describedBy }" :label="label">
    <input :id="id" v-model="model" type="date" :name="name" :min="min || undefined" :max="max || undefined" :aria-describedby="describedBy" class="min-h-12 w-full rounded-button border border-muted/70 bg-ground px-4 text-body text-ink">
  </UiField>
</template>
