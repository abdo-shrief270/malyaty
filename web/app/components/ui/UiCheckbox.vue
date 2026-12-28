<script setup lang="ts">
// A checkbox with its label in one 44px target. `context` is read out after the label, for a list of equal labels.
// The default slot takes the place of the label's text, for a sentence with links in it. `error` stands under it.
const model = defineModel<boolean>({ default: false })

withDefaults(defineProps<{ label: string; context?: string; hint?: string; error?: string; disabled?: boolean; name?: string }>(), { context: undefined, hint: undefined, error: undefined, disabled: false, name: undefined })

const id = useId()
</script>

<template>
  <div class="flex min-h-11 items-start gap-3 py-2">
    <input
      :id="id"
      v-model="model"
      type="checkbox"
      :name="name"
      :disabled="disabled"
      :aria-invalid="error ? true : undefined"
      :aria-describedby="[hint && `${id}-hint`, error && `${id}-error`].filter(Boolean).join(' ') || undefined"
      class="mt-0.5 size-5 shrink-0 accent-primary disabled:opacity-60"
    >
    <div class="flex flex-col">
      <label :for="id" class="text-body text-ink" :class="{ 'text-muted': disabled }"><slot>{{ label }}</slot><span v-if="context" class="sr-only"> {{ context }}</span></label>
      <span v-if="hint" :id="`${id}-hint`" class="text-caption text-muted">{{ hint }}</span>
      <span v-if="error" :id="`${id}-error`" class="text-caption font-semibold text-danger">{{ error }}</span>
    </div>
  </div>
</template>
