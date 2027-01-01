<script setup lang="ts">
import type { CardDueData } from '../types/cards'

// The dashboard widget `card_due`: the cards with something to pay, the first day first.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()

const widget = useRecord(async () => {
  const { widgets } = await api.get<{ widgets: { key: string; data: CardDueData | null }[] }>('/dashboard', { query: { keys: 'card_due' } })
  const data = widgets[0]?.data
  if (!data) throw new Error('The dashboard has no data for this widget.')
  return data
})
const cards = computed(() => widget.data.value?.cards ?? [])
const more = computed(() => (widget.data.value?.count ?? 0) - cards.value.length)
</script>

<template>
  <UiCard :title="t('cards.widget.title')" data-testid="card-due">
    <template #action>
      <NuxtLink :to="localePath('/app/cards')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-cards">{{ t('cards.title') }}</NuxtLink>
    </template>
    <UiAsync :pending="widget.pending.value" :error="widget.error.value" :empty="!cards.length" :empty-message="t('cards.widget.empty')" :skeleton-count="1" @retry="widget.load()">
      <UiList><CardListRow v-for="card in cards" :key="card.account.id" :card="card" /></UiList>
      <p v-if="more > 0" class="pt-2 text-caption text-muted" data-testid="card-due-more">{{ t('cards.widget.more', { count: more }) }}</p>
    </UiAsync>
  </UiCard>
</template>
