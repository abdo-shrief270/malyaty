<script setup lang="ts">
// A day, as the browser lets it be chosen. `incomplete` says that only a part of it is typed, which a browser keeps to itself: ask with
// read() before sending.
const model = defineModel<string>({ required: true })
withDefaults(defineProps<{ label: string; name: string; min?: string; max?: string; hint?: string; error?: string | null; required?: boolean }>(), { min: FIRST_ENTRY_DAY, max: LAST_ENTRY_DAY, hint: undefined, error: undefined, required: false })

const input = useTemplateRef<HTMLInputElement>('input')
defineExpose({ read: (): boolean => input.value?.validity?.badInput ?? false })
</script>

<template>
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="hint" :error="error" :required="required">
    <input
      :id="id"
      ref="input"
      v-model="model"
      type="date"
      :name="name"
      :min="min"
      :max="max"
      :required="required"
      :aria-describedby="describedBy"
      :aria-invalid="invalid || undefined"
      class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
      :class="invalid ? 'border-danger' : 'border-muted/70'"
    >
  </UiField>
</template>
