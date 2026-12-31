<script setup lang="ts">
import { ChevronRight } from '@lucide/vue'
import { NuxtLink } from '#components'
import type { AttentionSource } from '../composables/useAttention'

// "Needs you" on the overview: the lines of every source (useAttention()). A source that could not be asked says so in its
// place, and only when every one of them answered and has nothing, there is nothing to do.
const props = defineProps<{ sources: AttentionSource[] }>()

const { t } = useI18n()

const pending = computed(() => props.sources.some((source) => source.load.pending.value))
const failed = computed(() => props.sources.filter((source) => !source.load.pending.value && source.load.error.value))
const items = computed(() => props.sources.filter((source) => !source.load.pending.value && !source.load.error.value).flatMap((source) => source.items()))
</script>

<template>
  <UiCard :title="t('admin.attention.title')" data-testid="attention">
    <ul v-if="items.length || failed.length" class="divide-y divide-line">
      <li v-for="item in items" :key="item.key" :data-item="item.key">
        <component :is="item.to ? NuxtLink : 'div'" :to="item.to ?? undefined" class="group flex min-h-16 items-center gap-3.5 rounded-nav py-2.5">
          <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-full bg-ground text-primary-strong"><UiIcon :icon="item.icon" :size="20" /></span>
          <span class="min-w-0 flex-1">
            <span class="block text-row break-words text-ink" :class="item.to ? 'group-hover:text-primary-strong group-hover:underline' : ''">{{ item.title }}</span>
            <span v-if="item.caption" class="line-clamp-2 text-caption break-words text-muted">{{ item.caption }}</span>
          </span>
          <UiIcon v-if="item.to" :icon="ChevronRight" :size="19" directional class="text-muted" />
        </component>
      </li>
      <li v-for="source in failed" :key="source.key" role="alert" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-3" :data-failed="source.key">
        <p class="text-body text-ink">{{ t('admin.attention.failed', { name: source.name }) }}</p>
        <UiButton variant="secondary" size="sm" @click="source.load.reload()">{{ t('states.retry') }}<span class="sr-only"> {{ source.name }}</span></UiButton>
      </li>
    </ul>
    <UiSkeleton v-if="pending" :count="items.length || failed.length ? 1 : 2" />
    <p v-else-if="!items.length && !failed.length" class="text-body text-muted" data-testid="nothing-to-do">{{ t('admin.attention.nothing') }}</p>
  </UiCard>
</template>
