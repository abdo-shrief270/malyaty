<script setup lang="ts">
// A labelled text over several lines. `dir` for a text whose language is known; else it follows what is typed.
const model = defineModel<string>({ default: '' })

withDefaults(
  defineProps<{ label: string; name: string; rows?: number; maxlength?: number; hint?: string; error?: string; required?: boolean; dir?: 'ltr' | 'rtl'; lang?: string }>(),
  { rows: 3, maxlength: undefined, hint: undefined, error: undefined, required: false, dir: undefined, lang: undefined },
)
</script>

<template>
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="hint" :error="error" :required="required">
    <textarea
      :id="id"
      v-model="model"
      :name="name"
      :rows="rows"
      :maxlength="maxlength"
      :required="required"
      :dir="dir ?? (model ? 'auto' : undefined)"
      :lang="lang"
      :aria-describedby="describedBy"
      :aria-invalid="invalid || undefined"
      class="w-full rounded-field border bg-ground px-4 py-3 text-body text-ink"
      :class="invalid ? 'border-danger' : 'border-muted/70'"
    />
  </UiField>
</template>
