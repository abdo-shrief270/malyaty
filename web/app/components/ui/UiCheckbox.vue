<script setup lang="ts">
// A checkbox with its label in one 44px target.
const model = defineModel<boolean>({ default: false })

withDefaults(defineProps<{ label: string; hint?: string; disabled?: boolean; name?: string }>(), { hint: undefined, disabled: false, name: undefined })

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
      :aria-describedby="hint ? `${id}-hint` : undefined"
      class="mt-0.5 size-5 shrink-0 accent-primary disabled:opacity-60"
    >
    <div class="flex flex-col">
      <label :for="id" class="text-body text-ink" :class="{ 'text-muted': disabled }">{{ label }}</label>
      <span v-if="hint" :id="`${id}-hint`" class="text-caption text-muted">{{ hint }}</span>
    </div>
  </div>
</template>
