<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { Holding, HoldingValuation } from '../types/holdings'

// What something was worth, by the estimates that were typed: a line, and under it every one of them, the latest day first.
const props = defineProps<{ holding: Holding }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { day } = useHoldingText()
const list = withQuietReload(useCursorList<HoldingValuation>((cursor) => api.get<ApiPage<HoldingValuation>>(`/holdings/${props.holding.id}/valuations`, { query: { cursor, limit: 50 } })))
defineExpose({ reload: list.reloadQuietly })

const points = computed(() => list.items.value.map(({ valued_on: on, amount }) => ({ on, amount: amount.amount })).reverse())
async function more(): Promise<void> {
  await list.loadMore()
  await nextTick()
  if (isFocusLost()) document.querySelector<HTMLElement>('[data-testid="worth-plot"]')?.focus()
}
</script>

<template>
  <UiCard :title="t('worth.estimates.title')" data-testid="valuations">
    <UiAsync :pending="list.pending.value" :error="list.items.value.length ? null : list.error.value" :empty="!list.items.value.length" :empty-message="t('worth.estimates.empty')" @retry="list.reload()">
      <WorthChart v-if="points.length > 1" class="mb-4" :points="points" :currency="holding.currency" :label="t('worth.estimates.label')" />
      <UiList>
        <UiListRow v-for="item in list.items.value" :key="item.id" :data-valuation-id="item.id">
          <template #title>{{ day(item.valued_on) }}</template>
          <template #end><UiMoney v-bind="item.amount" class="text-amount" /></template>
        </UiListRow>
      </UiList>
      <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="more" />
    </UiAsync>
  </UiCard>
</template>
