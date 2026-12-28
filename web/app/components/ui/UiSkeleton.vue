<script setup lang="ts">
// The loading state: `surface` blocks in the shape of the content that is coming (docs/06 section 6). Screen
// readers hear one "Loading" instead of the blocks.
withDefaults(defineProps<{ shape?: 'rows' | 'tiles' | 'card' | 'form' | 'text'; count?: number }>(), { shape: 'rows', count: 3 })

const { t } = useI18n()
</script>

<template>
  <div role="status" data-testid="loading">
    <span class="sr-only">{{ t('states.loading') }}</span>
    <div v-if="shape === 'rows'" aria-hidden="true" class="flex flex-col gap-3">
      <div v-for="n in count" :key="n" class="skeleton h-[68px] rounded-tile" />
    </div>
    <div v-else-if="shape === 'tiles'" aria-hidden="true" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
      <div v-for="n in count" :key="n" class="skeleton h-[84px] rounded-tile" />
    </div>
    <div v-else-if="shape === 'card'" aria-hidden="true" class="skeleton h-48 rounded-card" />
    <div v-else-if="shape === 'form'" aria-hidden="true" class="flex max-w-xl flex-col gap-5">
      <div v-for="n in count" :key="n" class="flex flex-col gap-2">
        <div class="skeleton h-4 w-32 rounded-full" />
        <div class="skeleton h-12 rounded-button" />
      </div>
    </div>
    <div v-else aria-hidden="true" class="flex flex-col gap-2">
      <div v-for="n in count" :key="n" class="skeleton h-4 rounded-full" :class="n === count ? 'w-2/3' : 'w-full'" />
    </div>
  </div>
</template>
