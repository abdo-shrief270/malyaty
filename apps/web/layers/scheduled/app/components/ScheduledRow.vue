<script setup lang="ts">
import type { ScheduledItem } from '../types/scheduled'

// One thing that repeats, in the list: what, how often, when it comes next, and the amount of each time.
const props = defineProps<{ item: ScheduledItem }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const { rhythm } = useScheduleText()

const { progress, left, turn } = usePlanText()

const facts = computed(() => [
  ...(props.item.plan ? [progress(props.item), ...(props.item.plan.left.amount ? [left(props.item)] : []), ...(turn(props.item) ? [turn(props.item)] : [])] : [rhythm(props.item.schedule)]),
  ...(props.item.status === 'active' && props.item.next_on ? [t('scheduled.next', { date: formatDate(props.item.next_on, locale.value) })] : []),
  isolate(props.item.account.name),
])
</script>

<template>
  <!-- The title keeps some room beside a large amount, which goes under it when there is not enough. -->
  <UiListRow class="relative [&>:nth-child(2)]:min-w-32" :data-item-id="item.id">
    <template #start>
      <CategoryIcon v-if="item.category" :icon="item.category.icon" :color="item.category.color" :muted="item.status !== 'active'" />
      <span v-else class="inline-flex size-11 items-center justify-center rounded-full bg-ground text-muted" aria-hidden="true"><UiIcon name="calendar-clock" :size="22" /></span>
    </template>
    <template #title>
      <!-- The whole row opens it. -->
      <NuxtLink :to="localePath(`/app/scheduled/${item.id}`)" class="after:absolute after:inset-0 after:rounded-nav focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ item.title }}</bdi></NuxtLink>
    </template>
    <template #caption>
      <span v-for="(fact, index) in facts" :key="index">{{ index ? ' · ' : '' }}{{ fact }}</span>
      <span v-if="item.status !== 'active' || item.visibility === 'private'" class="flex flex-wrap items-center gap-x-3">
        <UiStatus v-if="item.status !== 'active'" :kind="item.status === 'paused' ? 'attention' : 'neutral'" data-testid="item-status">{{ t(`scheduled.statuses.${item.status}`) }}</UiStatus>
        <AccountPrivateMark v-if="item.visibility === 'private'" />
      </span>
    </template>
    <template #end>
      <span class="flex items-baseline gap-1.5" :class="{ 'text-muted!': item.status !== 'active' }">
        <span v-if="item.amount_is_estimate" class="text-caption text-muted">{{ t('scheduled.about') }}</span>
        <UiMoney v-bind="item.amount" :plus="item.direction === 'inflow'" class="wrap-anywhere text-amount" />
      </span>
    </template>
  </UiListRow>
</template>
