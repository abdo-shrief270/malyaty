<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { GoalContribution } from '../types/goals'

// What was put in a goal, the latest day first. What somebody may take back is in its `can`.
//
//   changed   something was taken back: the goal has another amount now
const props = defineProps<{ goalId: string }>()
const emit = defineEmits<{ changed: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const stillHere = useStillHere()
const { money, day, monthOf } = useGoalText()

const list = withQuietReload(useCursorList<GoalContribution>((cursor) => api.get<ApiPage<GoalContribution>>(`/goals/${props.goalId}/contributions`, { query: { cursor, limit: 25 } })))
defineExpose({ reload: list.reloadQuietly })

async function more(): Promise<void> {
  const shown = list.items.value.length
  await list.loadMore()
  await nextTick()
  if (isFocusLost()) document.querySelectorAll<HTMLElement>('[data-contribution-id]')[shown]?.querySelector<HTMLElement>('button, a')?.focus()
}

const about = ({ contributed_on: date, created_by: by }: GoalContribution): string => (by ? t('goals.put_in.by', { date: day(date), name: isolate(by.name) }) : day(date))

const askOpen = ref(false)
const asked = shallowRef<GoalContribution | null>(null)
const removing = useFormSubmit()
let giveBack = async (): Promise<void> => {}
function ask(contribution: GoalContribution): void {
  asked.value = contribution
  giveBack = rowPlace('data-contribution-id', contribution.id, '[data-testid="put-aside"]')
  removing.clear()
  askOpen.value = true
}
watch(askOpen, (isOpen) => {
  if (!isOpen) void giveBack()
})
async function remove(): Promise<void> {
  const contribution = asked.value
  if (!contribution) return
  const { ok } = await removing.run(async () => {
    try {
      await api.delete(`/goals/${props.goalId}/contributions/${contribution.id}`)
    } catch (cause) {
      if (isGone(cause)) return
      if (isBehind(cause) && stillHere()) {
        await list.reloadQuietly()
        emit('changed')
        if (isAnswerLost(cause) && !list.error.value && !list.items.value.some((item) => item.id === contribution.id)) return
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  list.items.value = list.items.value.filter((item) => item.id !== contribution.id)
  askOpen.value = false
  toasts.success(t('goals.put_in.taken_back'))
  emit('changed')
}
</script>

<template>
  <UiCard :title="t('goals.put_in.title')" data-testid="contributions">
    <UiAsync :pending="list.pending.value" :error="list.items.value.length ? null : list.error.value" :empty="!list.items.value.length" :empty-message="t('goals.put_in.empty')" @retry="list.reload()">
      <UiList>
        <UiListRow v-for="item in list.items.value" :key="item.id" :data-contribution-id="item.id">
          <template #start>
            <span class="inline-flex size-10 items-center justify-center rounded-full bg-ground text-primary-strong" aria-hidden="true"><UiIcon name="arrow-down-left" :size="18" /></span>
          </template>
          <template #title><bdi>{{ item.note ?? monthOf(item.contributed_on) }}</bdi></template>
          <template #caption>
            {{ about(item) }}
            <template v-if="item.transaction_id && can('transactions.view')"> · <NuxtLink :to="localePath(`/app/transactions/${item.transaction_id}`)" class="touch-area text-primary hover:underline" data-testid="contribution-transaction">{{ t('goals.put_in.transaction') }}</NuxtLink></template>
            <span v-if="!item.counts" class="block font-semibold text-attention" data-testid="not-counted">{{ t('goals.put_in.not_counted') }}</span>
          </template>
          <template #end>
            <UiMoney v-bind="item.amount" :plus="item.counts" class="text-amount" :class="item.counts ? '' : 'text-muted line-through'" />
            <button v-if="item.can.delete" type="button" class="-me-2 inline-flex size-11 items-center justify-center rounded-full text-muted hover:text-ink" :aria-label="t('goals.put_in.take_back_named', { amount: money(item.amount), date: day(item.contributed_on) })" :title="t('goals.put_in.take_back')" data-testid="take-back" @click="ask(item)"><UiIcon name="trash" :size="18" /></button>
          </template>
        </UiListRow>
      </UiList>
      <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="more" />
    </UiAsync>
    <UiConfirmDialog
      v-model:open="askOpen"
      :title="t('goals.put_in.take_back_title')"
      :message="asked ? t(asked.transaction_id ? 'goals.put_in.take_back_text_transaction' : 'goals.put_in.take_back_text', { amount: money(asked.amount) }) : undefined"
      :confirm-label="t('goals.put_in.take_back')"
      danger
      :pending="removing.pending.value"
      :error="removing.error.value"
      @confirm="remove"
    />
  </UiCard>
</template>
