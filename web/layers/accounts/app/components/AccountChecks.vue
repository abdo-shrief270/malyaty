<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { Account, Reconciliation } from '../types/accounts'

// The earlier checks of an account: what was really in it on a day, how far the app was off, and the correction that
// came of it. Whoever sees the account sees them.
const props = defineProps<{ account: Account }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()

const checks = useCursorList<Reconciliation>((cursor) => api.get<ApiPage<Reconciliation>>(`/accounts/${props.account.id}/reconciliations`, { query: { cursor, limit: 10 } }))
const seesTransactions = computed(() => can('transactions.view'))

function differenceOf({ statement_balance: real, app_balance: app, difference }: Reconciliation): string {
  const { words } = compareBalances(props.account.type, real.amount, app.amount)
  return t(`accounts.check.history.${words}`, { amount: isolate(formatMoney(Math.abs(difference.amount), difference.currency, locale.value)) })
}

const root = ref<HTMLElement | null>(null)
async function more(): Promise<void> {
  const shown = checks.items.value.length
  await checks.loadMore()
  await nextTick()
  // The button was off meanwhile, or is gone: go on with the first new one.
  if (isFocusLost()) root.value?.querySelectorAll<HTMLElement>('[data-check-id]')[shown]?.focus()
}
async function retry(): Promise<void> {
  await checks.reload()
  await nextTick()
  if (isFocusLost()) root.value?.focus()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiCard :title="t('accounts.check.history.title')" data-testid="account-checks">
      <UiAsync :pending="checks.pending.value" :error="checks.error.value" :empty="!checks.items.value.length" @retry="retry">
        <template #empty><p class="py-2 text-body text-muted" data-testid="no-checks">{{ t('accounts.check.history.empty') }}</p></template>
        <UiList>
          <UiListRow v-for="check in checks.items.value" :key="check.id" tabindex="-1" class="outline-none [&>:first-child]:min-w-40" :data-check-id="check.id">
            <template #title>{{ formatDate(check.statement_on, locale) }}</template>
            <template #caption>
              <span class="block" data-testid="check-difference">{{ differenceOf(check) }}</span>
              <span v-if="check.note" class="block wrap-anywhere"><bdi>{{ check.note }}</bdi></span>
              <span v-if="check.created_by" class="block">{{ t('accounts.check.history.by', { name: isolate(check.created_by.name) }) }}</span>
              <span v-if="check.adjustment" class="flex flex-wrap items-center gap-x-3" data-testid="check-correction">
                <NuxtLink
                  v-if="seesTransactions"
                  :to="localePath(`/app/transactions/${check.adjustment.transaction_id}`)"
                  :aria-label="t('accounts.check.history.correction_of', { date: formatDate(check.statement_on, locale) })"
                  class="inline-flex min-h-11 items-center rounded-nav text-body font-semibold text-primary hover:text-primary-strong"
                >{{ t('accounts.check.history.correction') }}</NuxtLink>
                <UiStatus v-if="check.adjustment.status === 'void'" data-status="void">{{ t('accounts.check.history.void') }}</UiStatus>
                <UiStatus v-else-if="check.adjustment.status !== 'posted'" kind="attention" data-status="waiting">{{ t('accounts.check.history.waiting') }}</UiStatus>
              </span>
              <span v-else-if="check.difference.amount" class="block" data-testid="check-correction">{{ t('accounts.check.history.gone') }}</span>
            </template>
            <template #end><AccountBalance :type="account.type" :balance="check.statement_balance" class="text-ink" /></template>
          </UiListRow>
        </UiList>
        <UiLoadMore :has-more="checks.hasMore.value" :loading="checks.loadingMore.value" :error="checks.moreError.value" @more="more" />
      </UiAsync>
    </UiCard>
  </div>
</template>
