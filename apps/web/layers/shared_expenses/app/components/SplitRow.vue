<script setup lang="ts">
import type { SharedExpense } from '../types/splits'

// One shared expense in the list: what and when, with whom, and how much still comes back.
const props = defineProps<{ split: SharedExpense }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const labels = useLabels()
const { money, counted } = useWorkText()

const people = computed(() => {
  const names = props.split.shares.flatMap(({ contact }) => (contact ? [isolate(contact.name)] : []))
  const more = names.length - 3
  return t('splits.with', { names: labels.list(more > 0 ? [...names.slice(0, 3), counted('people.story.more', more)] : names) })
})
</script>

<template>
  <UiListRow class="relative [&>:last-child]:ms-auto [&>:nth-child(2)]:min-w-32" :data-split-id="split.id">
    <template #start><CategoryIcon :icon="split.category?.icon ?? 'split'" :color="split.category?.color ?? null" /></template>
    <template #title>
      <NuxtLink :to="localePath(`/app/shared-expenses/${split.id}`)" class="after:absolute after:inset-0 after:rounded-nav focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ split.title }}</bdi></NuxtLink>
    </template>
    <template #caption>
      {{ people }} · {{ formatDate(split.transaction.occurred_on, locale) }}<template v-if="split.group_label"> · <bdi>{{ split.group_label }}</bdi></template>
    </template>
    <template #end>
      <div class="flex flex-col items-end">
        <template v-if="split.status === 'open'">
          <UiMoney v-bind="split.still_owed" class="wrap-anywhere text-amount" />
          <span class="text-caption text-muted">{{ t('splits.still_of', { amount: money(split.others_part) }) }}</span>
        </template>
        <UiStatus v-else kind="positive">{{ t('splits.settled') }}</UiStatus>
      </div>
    </template>
  </UiListRow>
</template>
