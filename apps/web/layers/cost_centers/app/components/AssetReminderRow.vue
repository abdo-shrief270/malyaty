<script setup lang="ts">
import type { AssetReminder } from '../types/cost-centers'

// One thing to remember. What it is going to cost stands at the end, else how far off it is.
//
//   to     where the row leads, on the home page: then it names the car too
//   open   without `to`: the row was pressed
const props = defineProps<{ reminder: AssetReminder; to?: string }>()
defineEmits<{ open: [] }>()

const { t } = useI18n()
const { dueText, leftText, isMarked } = useAssetText()

const left = computed(() => leftText(props.reminder))
const marked = computed(() => isMarked(props.reminder))
/** The amount has its place. That it is near or late is said all the same. */
const isBelow = computed(() => !!props.reminder.amount && !!left.value && (marked.value || props.reminder.state === 'snoozed'))
const wide = 'text-start after:absolute after:inset-0 after:rounded-nav hover:text-primary focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary'
</script>

<template>
  <UiListRow class="relative" :data-reminder-id="reminder.id" :data-state="reminder.state">
    <template #start>
      <span class="inline-flex size-10 items-center justify-center rounded-full bg-ground text-primary-strong" aria-hidden="true"><UiIcon :name="assetReminderIcon(reminder.title)" :size="20" /></span>
    </template>
    <template #title>
      <NuxtLink v-if="to" :to="to" :class="wide"><bdi>{{ reminder.title }}</bdi></NuxtLink>
      <button v-else type="button" :class="wide" data-testid="reminder-open" @click="$emit('open')"><bdi>{{ reminder.title }}</bdi></button>
    </template>
    <template #caption>
      <template v-if="to"><bdi>{{ reminder.cost_center.name }}</bdi> · </template>{{ dueText(reminder) }}
      <UiStatus v-if="isBelow" class="block" :kind="marked ? 'attention' : 'neutral'" data-testid="reminder-left">{{ left }}</UiStatus>
    </template>
    <template #end>
      <UiMoney v-if="reminder.amount" v-bind="reminder.amount" class="text-amount text-ink" />
      <UiStatus v-else-if="reminder.state === 'done'" kind="positive">{{ t('cost_centers.reminder.is_done') }}</UiStatus>
      <UiStatus v-else-if="left" :kind="marked ? 'attention' : 'neutral'" data-testid="reminder-left">{{ left }}</UiStatus>
    </template>
  </UiListRow>
</template>
