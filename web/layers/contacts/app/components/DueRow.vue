<script setup lang="ts">
import type { Due } from '../types/contacts'

// One amount in a list. `of` says what the list is about, which its rows then leave out: one direction, or one contact.
const props = defineProps<{ due: Due; of: 'direction' | 'contact' }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()

const isOwed = computed(() => props.due.status === 'open' || props.due.status === 'partial')
const facts = computed(() => [
  props.of === 'contact' ? t(`dues.directions.${props.due.direction}.of_them`) : isolate(props.due.contact.name),
  ...(props.due.kind === 'other' ? [] : [t(`dues.kinds.${props.due.kind}`)]),
  props.due.due_on ? t(props.due.is_overdue ? 'dues.was_due_on' : 'dues.due_on', { date: formatDate(props.due.due_on, locale.value) }) : t('dues.no_day'),
])
</script>

<template>
  <!-- The title keeps some room beside a large amount, which goes under it when there is not enough. -->
  <!-- On a phone the button has a line with the amount, which stays at the end like that of the other rows. -->
  <UiListRow class="relative [&>:first-child]:min-w-32" :class="{ 'max-sm:[&>:last-child]:basis-full max-sm:[&>:last-child]:flex-row-reverse max-sm:[&>:last-child]:justify-between': due.can.settle }" :data-due-id="due.id">
    <template #title>
      <!-- The whole row opens it. -->
      <NuxtLink :to="localePath(`/app/dues/${due.id}`)" class="after:absolute after:inset-0 after:rounded-nav focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ due.title }}</bdi></NuxtLink>
    </template>
    <template #caption>
      <span v-for="(fact, index) in facts" :key="index">{{ index ? ' · ' : '' }}{{ fact }}</span>
      <DueStatusText :due="due" />
    </template>
    <template #end>
      <UiMoney v-if="isOwed" v-bind="due.remaining" :plus="due.direction === 'receivable'" class="wrap-anywhere text-amount" />
      <UiMoney v-else v-bind="due.amount" class="wrap-anywhere text-amount text-muted" />
      <!-- Above the link of the row. -->
      <UiButton v-if="due.can.settle" variant="secondary" size="sm" class="relative z-10" :to="localePath(`/app/dues/${due.id}/pay`)" :aria-label="t('dues.pay.of', { action: t(`dues.pay.title.${due.direction}`), title: isolate(due.title) })" data-testid="row-pay">{{ t(`dues.pay.title.${due.direction}`) }}</UiButton>
    </template>
  </UiListRow>
</template>
