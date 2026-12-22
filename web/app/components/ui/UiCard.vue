<script setup lang="ts">
// A card: `surface` fill on the ground, radius 22, no border and no shadow (docs/06 section 4). With `title` it
// is a labelled section with an optional action at the end of the heading ("See all").
withDefaults(defineProps<{ title?: string; description?: string; as?: string }>(), { title: undefined, description: undefined, as: 'section' })

const id = useId()
</script>

<template>
  <component :is="as" class="rounded-card bg-surface p-5 lg:p-[22px]" :aria-labelledby="title ? id : undefined">
    <header v-if="title || $slots.action" class="mb-3 flex items-start justify-between gap-4">
      <div>
        <h2 v-if="title" :id="id" class="text-section text-ink">{{ title }}</h2>
        <p v-if="description" class="text-caption text-muted">{{ description }}</p>
      </div>
      <div v-if="$slots.action" class="shrink-0"><slot name="action" /></div>
    </header>
    <slot />
  </component>
</template>
