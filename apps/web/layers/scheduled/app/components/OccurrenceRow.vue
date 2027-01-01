<script setup lang="ts">
import type { ScheduledOccurrence } from '../types/scheduled'

// One day of something that repeats, with what can be done about it.
//
//   of        what the list is about: `all` names the item, `item` only the day
//   actions   the buttons it has: both, only skipping (a day far ahead), or none
const props = withDefaults(defineProps<{ occurrence: ScheduledOccurrence; of?: 'all' | 'item'; actions?: 'all' | 'skip' | 'none'; pending?: boolean }>(), { of: 'all', actions: 'all', pending: false })
defineEmits<{ confirm: []; skip: []; reopen: [] }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()

const day = computed(() => formatDate(props.occurrence.due_on, locale.value))
const title = computed(() => (props.of === 'item' ? day.value : props.occurrence.item.title))
const { money, sort } = usePlanText()
/** What is in it besides the payment itself: the interest of a loan, the fee of the bank, or the turn of a gam'eya. */
const inIt = computed(() => {
  const { item, direction, interest } = props.occurrence
  if (item.kind === 'gameya' && direction === 'inflow') return t('scheduled.plan.your_turn')
  return interest?.amount ? t(sort(item) === 'parts' ? 'scheduled.plan.with_fee' : 'scheduled.plan.with_interest', { amount: money(interest) }) : ''
})
/** Said to who hears the buttons without the row. */
const about = (action: string): string => t('scheduled.action_of', { action, title: isolate(props.occurrence.item.title), date: day.value })
const confirmText = computed(() => t(`scheduled.confirm.${props.occurrence.direction}.action`))
const mayConfirm = computed(() => props.actions === 'all' && props.occurrence.can.confirm)
const maySkip = computed(() => props.actions !== 'none' && props.occurrence.can.skip)
/** What really moved, or the plan. */
const amount = computed(() => props.occurrence.transaction?.amount ?? props.occurrence.amount)
const isGuess = computed(() => props.occurrence.item.amount_is_estimate && !props.occurrence.transaction_is_hidden && props.occurrence.status !== 'posted')
</script>

<template>
  <!-- On a phone the buttons have a line with the amount, which stays at the end like that of the other rows. -->
  <UiListRow class="relative [&>:first-child]:min-w-32" :class="{ 'max-sm:[&>:last-child]:basis-full max-sm:[&>:last-child]:flex-row-reverse max-sm:[&>:last-child]:justify-end': mayConfirm || maySkip }" :data-occurrence-id="occurrence.id" :data-status="occurrence.status">
    <template #title>
      <NuxtLink v-if="of === 'all'" :to="localePath(`/app/scheduled/${occurrence.item.id}`)" class="after:absolute after:inset-0 after:rounded-nav focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ title }}</bdi></NuxtLink>
      <template v-else>{{ title }}</template>
    </template>
    <template #caption>
      <span v-if="of === 'all'">{{ day }} · {{ isolate(occurrence.item.account.name) }}</span>
      <span v-if="inIt" class="block" data-testid="occurrence-parts">{{ inIt }}</span>
      <span class="flex flex-wrap gap-x-3">
        <UiStatus v-if="occurrence.status === 'overdue'" kind="attention" data-testid="occurrence-late">{{ t('scheduled.states.overdue') }}</UiStatus>
        <UiStatus v-else-if="occurrence.status === 'due'" kind="attention">{{ t('scheduled.states.due') }}</UiStatus>
        <UiStatus v-else-if="occurrence.status === 'posted'" kind="positive">{{ t(`scheduled.states.posted.${occurrence.direction}`) }}</UiStatus>
        <UiStatus v-else-if="occurrence.status === 'skipped'">{{ t(occurrence.settled_early ? 'scheduled.states.settled' : 'scheduled.states.skipped') }}</UiStatus>
      </span>
      <span v-if="occurrence.transaction_is_hidden" class="block" data-testid="occurrence-hidden">{{ t('scheduled.hidden') }}</span>
      <span v-else-if="occurrence.problem" class="block font-semibold text-attention" data-testid="occurrence-problem">{{ t(`scheduled.problems.${occurrence.problem}`) }}</span>
    </template>
    <template #end>
      <span class="flex items-baseline gap-1.5">
        <span v-if="isGuess" class="text-caption text-muted">{{ t('scheduled.about') }}</span>
        <UiMoney v-bind="amount" :plus="occurrence.direction === 'inflow' && occurrence.status !== 'skipped'" class="wrap-anywhere text-amount" :class="{ 'text-muted!': occurrence.status === 'skipped' }" />
      </span>
      <!-- Above the link of the row. -->
      <span v-if="mayConfirm || maySkip" class="relative z-10 flex flex-wrap gap-2 max-sm:me-auto">
        <UiButton v-if="mayConfirm" variant="secondary" size="sm" :aria-label="about(confirmText)" data-testid="occurrence-confirm" @click="$emit('confirm')">{{ confirmText }}</UiButton>
        <UiButton v-if="maySkip" variant="secondary" size="sm" :aria-label="about(t('scheduled.skip.action'))" data-testid="occurrence-skip" @click="$emit('skip')">{{ t('scheduled.skip.action') }}</UiButton>
      </span>
      <UiButton v-if="actions !== 'none' && occurrence.can.reopen" variant="secondary" size="sm" class="relative z-10" :loading="pending" :aria-label="about(t('scheduled.reopen.action'))" data-testid="occurrence-reopen" @click="$emit('reopen')">{{ t('scheduled.reopen.action') }}</UiButton>
      <NuxtLink v-if="of === 'item' && occurrence.transaction" :to="localePath(`/app/transactions/${occurrence.transaction.id}`)" class="relative z-10 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" :aria-label="about(t('scheduled.see'))" data-testid="occurrence-transaction">{{ t('scheduled.see') }}</NuxtLink>
    </template>
  </UiListRow>
</template>
