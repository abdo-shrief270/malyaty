<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { CardStatement } from '../types/cards'

// The statements of a card, the newest first. What an older one left open is in the balance of the one after it, so only the newest
// is there to be paid.
const props = defineProps<{ accountId: string; closesOn: string | null }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { money, shortDay, longDay, monthOf } = useCardText()

const list = withQuietReload(useCursorList<CardStatement>((cursor) => api.get<ApiPage<CardStatement>>(`/accounts/${props.accountId}/statements`, { query: { cursor, limit: 6 } })))

const kinds = { open: 'attention', partial: 'attention', overdue: 'danger', paid: 'positive' } as const
const rows = computed(() =>
  list.items.value.map((statement, index) => {
    const { status, balance, due_on: dueOn, paid_on: paidOn } = statement
    const isMoved = index > 0 && status !== 'paid'
    const due = t('cards.statements.due', { date: shortDay(dueOn) })
    return {
      id: statement.id,
      month: monthOf(statement.period_end_on),
      balance: { ...balance, amount: Math.max(0, balance.amount) },
      caption: isMoved
        ? t('cards.statements.moved')
        : status === 'paid'
          ? paidOn
            ? t('cards.statements.paid_on', { date: shortDay(paidOn) })
            : t('cards.statements.nothing')
          : status === 'open'
            ? due
            : [due, t('cards.statements.left', { amount: money(statement.left) })].join(' · '),
      kind: isMoved ? ('neutral' as const) : kinds[status],
      status: t(isMoved ? 'cards.statements.in_next' : `cards.statements.states.${status}`),
    }
  }),
)
defineExpose({ refresh: list.reloadQuietly })
</script>

<template>
  <UiCard :title="t('cards.statements.title')" data-testid="card-statements">
    <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!rows.length" :empty-message="closesOn ? t('cards.statements.empty', { date: longDay(closesOn) }) : t('cards.statements.none')" @retry="list.reload()">
      <UiList>
        <UiListRow v-for="row in rows" :key="row.id" :title="row.month" :caption="row.caption" :data-statement-id="row.id">
          <template #end>
            <span class="flex flex-col items-end">
              <UiMoney v-bind="row.balance" class="text-amount text-ink" />
              <UiStatus :kind="row.kind">{{ row.status }}</UiStatus>
            </span>
          </template>
        </UiListRow>
      </UiList>
      <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="list.loadMore()" />
    </UiAsync>
  </UiCard>
</template>
