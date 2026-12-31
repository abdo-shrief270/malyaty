<script setup lang="ts">
// The dashboard widget `recent_transactions`: the last few, with a way to all of them. Before there is one it leads to the
// first entry.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()

const list = useTransactionList(() => ({}), { limit: 5 })
</script>

<template>
  <UiCard :title="t('transactions.widget.title')" data-testid="recent-transactions">
    <template v-if="list.items.value.length" #action>
      <NuxtLink :to="localePath('/app/transactions')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-all">{{ t('transactions.widget.all') }}</NuxtLink>
    </template>
    <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length" @retry="list.reload()">
      <template #empty>
        <UiEmptyState :message="t(can('transactions.create') ? 'transactions.empty' : 'transactions.empty_viewer')" :action-label="can('transactions.create') ? t('transactions.add') : undefined" :action-to="can('transactions.create') ? localePath('/app/transactions/new') : undefined" />
      </template>
      <UiList><TransactionRow v-for="transaction in list.items.value" :key="transaction.id" :transaction="transaction" show-day /></UiList>
    </UiAsync>
  </UiCard>
</template>
