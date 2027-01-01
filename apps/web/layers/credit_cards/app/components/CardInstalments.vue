<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { ScheduledItem } from '#layers/scheduled/app/types/scheduled'

// What is paid in instalments on a card, and how far each is. The ones that are paid off are left out; without any there is no card.
const props = defineProps<{ accountId: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { progress } = usePlanText()
const { money, monthOf } = useCardText()

const list = withQuietReload(useCursorList<ScheduledItem>((cursor) => api.get<ApiPage<ScheduledItem>>('/scheduled-items', { query: { cursor, limit: 25, filter: { kind: 'card_installment', account_id: props.accountId } } })))
const open = computed(() => list.items.value.filter((item) => item.status !== 'completed' && item.plan))
/** The ones that are done come last, so there is nothing more to show after the first of them. */
const hasMore = computed(() => list.hasMore.value && open.value.length === list.items.value.length)

const left = (item: ScheduledItem): string => {
  const amount = money(item.plan!.left)
  return item.schedule.last_on ? t('cards.instalments.left_until', { amount, month: monthOf(item.schedule.last_on) }) : t('cards.instalments.left', { amount })
}
defineExpose({ refresh: list.reloadQuietly })
</script>

<template>
  <UiCard v-if="list.pending.value || list.error.value || open.length" :title="t('cards.instalments.title')" data-testid="card-instalments">
    <UiAsync :pending="list.pending.value" :error="list.error.value" :skeleton-count="1" @retry="list.reload()">
      <ul class="flex flex-col gap-5">
        <li v-for="item in open" :key="item.id" class="relative flex flex-col gap-2" :data-instalment-id="item.id">
          <p class="flex flex-wrap items-baseline justify-between gap-x-3">
            <NuxtLink :to="localePath(`/app/scheduled/${item.id}`)" class="min-w-0 text-row break-words text-ink after:absolute after:-inset-2 after:rounded-nav hover:text-primary focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ item.title }}</bdi></NuxtLink>
            <UiMoney v-bind="item.amount" class="text-amount text-ink" />
          </p>
          <WorkProgress :percent="percentOf(item.plan!.paid, item.plan!.count)" plain />
          <p class="flex flex-wrap justify-between gap-x-3 text-caption text-muted">
            <span>{{ progress(item) }}</span>
            <span>{{ left(item) }}</span>
          </p>
          <p v-if="item.status === 'paused'" class="-mt-1"><UiStatus>{{ t('cards.instalments.paused') }}</UiStatus></p>
        </li>
      </ul>
      <UiLoadMore :has-more="hasMore" :loading="list.loadingMore.value" :error="list.moreError.value" @more="list.loadMore()" />
    </UiAsync>
  </UiCard>
</template>
