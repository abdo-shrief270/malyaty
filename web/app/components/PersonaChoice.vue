<script setup lang="ts">
import type { Persona } from '~/types/api'

// Who a workspace is for, in plain words. Radio buttons underneath, so the arrow keys work.
const model = defineModel<Persona>({ required: true })

defineProps<{ personas: Persona[]; label: string; hint?: string; error?: string }>()

const { t } = useI18n()
const id = useId()
const icons: Record<Persona, string> = { essentials: 'circle-user', freelancer: 'laptop', business: 'building' }
</script>

<template>
  <fieldset :aria-describedby="[hint && `${id}-hint`, error && `${id}-error`].filter(Boolean).join(' ') || undefined" data-testid="persona-choice">
    <legend class="mb-2 text-body font-semibold text-ink">{{ label }}</legend>
    <div class="grid gap-3" :class="personas.length > 2 ? 'sm:grid-cols-3' : 'sm:grid-cols-2'">
      <label
        v-for="persona in personas"
        :key="persona"
        class="relative flex cursor-pointer items-start gap-3 rounded-tile border p-4 has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-primary sm:flex-col sm:gap-2"
        :class="model === persona ? 'border-primary bg-primary-soft' : 'border-line bg-ground hover:bg-surface'"
      >
        <input v-model="model" type="radio" :name="`${id}-persona`" :value="persona" class="absolute inset-0 cursor-pointer opacity-0" :data-testid="`persona-${persona}`">
        <UiIcon :name="icons[persona]" :size="26" class="shrink-0" :class="model === persona ? 'text-primary-strong' : 'text-muted'" />
        <span class="min-w-0 pe-6 sm:pe-0">
          <span class="block text-body font-bold text-ink">{{ t(`workspaces.personas.${persona}`) }}</span>
          <span class="block text-caption text-muted">{{ t(`workspaces.persona_hints.${persona}`) }}</span>
        </span>
        <UiIcon v-if="model === persona" name="circle-check" :size="20" class="absolute end-3 top-3 text-primary-strong" />
      </label>
    </div>
    <p v-if="hint" :id="`${id}-hint`" class="mt-1.5 text-caption text-muted">{{ hint }}</p>
    <p v-if="error" :id="`${id}-error`" role="alert" class="mt-1 text-caption font-semibold text-danger">{{ error }}</p>
  </fieldset>
</template>
