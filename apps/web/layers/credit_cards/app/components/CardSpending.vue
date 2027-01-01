<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { Transaction } from '#layers/transactions/app/types/transactions'
import type { Card } from '../types/cards'

// What went off a card since the last statement: the newest of it, and the sum of all.
const props = defineProps<{ accountId: string; period: NonNullable<Card['open_period']> }>()

const SHOWN = 5

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { money, shortDay } = useCardText()

const canSee = computed(() => can('transactions.view'))
const spent = useRecord(async () => {
  if (!canSee.value) return { rows: [], hasMore: false }
  const page = await api.get<ApiPage<Transaction>>('/transactions', { query: { limit: 25, filter: { account_id: props.accountId, status: 'posted', occurred_on: { from: props.period.from } } } })
  // Money that came onto the card is not spent.
  const out = page.data.filter((one) => one.direction === 'out')
  return { rows: out.slice(0, SHOWN), hasMore: out.length > SHOWN || page.meta.next_cursor !== null }
})
const rows = computed(() => spent.data.value?.rows ?? [])
const nameOf = (one: Transaction): string => one.description || categoriesOf(one).map((category) => category?.name).find(Boolean) || t(`transactions.types.${one.type}`)
watch(() => props.period, () => void spent.refresh())
</script>

<template>
  <UiCard :title="t('cards.spent.title')" data-testid="card-spending">
    <template #action><span class="text-body font-bold text-ink" data-testid="card-spent">{{ money(period.spent) }}</span></template>
    <UiAsync v-if="canSee" :pending="spent.pending.value" :error="spent.error.value" :empty="!rows.length && !spent.data.value?.hasMore" :empty-message="t('cards.spent.empty')" @retry="spent.load()">
      <UiList>
        <UiListRow v-for="one in rows" :key="one.id" class="relative" :caption="shortDay(one.occurred_on)" :data-transaction-id="one.id">
          <template #title>
            <NuxtLink :to="localePath(`/app/transactions/${one.id}`)" class="after:absolute after:inset-0 after:rounded-nav hover:text-primary focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ nameOf(one) }}</bdi></NuxtLink>
          </template>
          <template #end><UiMoney v-bind="one.amount" class="text-amount text-ink" /></template>
        </UiListRow>
      </UiList>
      <NuxtLink v-if="spent.data.value?.hasMore" :to="localePath({ path: '/app/transactions', query: { account: accountId } })" class="mt-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-card-transactions">{{ t('work.see_all') }}</NuxtLink>
    </UiAsync>
    <p v-if="period.estimated_cashback?.amount" class="mt-1 text-caption text-muted" data-testid="card-cashback">{{ t('cards.spent.cashback', { amount: money(period.estimated_cashback) }) }}</p>
  </UiCard>
</template>
