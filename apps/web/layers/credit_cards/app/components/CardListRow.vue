<script setup lang="ts">
import type { Card } from '../types/cards'

// A card in a list: what is to pay, and by when.
const props = defineProps<{ card: Card }>()
const { t } = useI18n()
const localePath = useLocalePath()
const { money, longDay, daysLeft } = useCardText()

const now = computed(() => props.card.to_pay)
const isLate = computed(() => !!now.value && now.value.days_left < 0)
const caption = computed(() => {
  const { card } = props
  if (!card.settings) return t('cards.list.no_settings')
  if (now.value) return t(isLate.value ? 'cards.pay.was_due' : 'cards.pay.by', { date: longDay(now.value.due_on) })
  return card.available && card.available.amount >= 0 ? t('cards.list.available', { amount: money(card.available) }) : t('cards.pay.nothing')
})
</script>

<template>
  <!-- In the narrow widget of a phone the amount goes under the name. -->
  <UiListRow class="relative [&>:first-child]:min-w-28" :data-card-id="card.account.id">
    <template #title>
      <NuxtLink :to="localePath(`/app/cards/${card.account.id}`)" class="after:absolute after:inset-0 after:rounded-nav hover:text-primary focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ card.account.name }}</bdi></NuxtLink>
    </template>
    <template #caption>
      <span class="block">{{ caption }}</span>
      <AccountPrivateMark v-if="card.account.visibility === 'private'" />
    </template>
    <template #end>
      <span class="flex flex-col items-end">
        <UiMoney v-bind="now?.amount ?? card.used" class="text-amount text-ink" />
        <UiStatus v-if="now" :kind="isLate ? 'danger' : 'attention'">{{ daysLeft(now.days_left) }}</UiStatus>
        <span v-else class="text-caption text-muted">{{ t('cards.limit.used') }}</span>
      </span>
    </template>
  </UiListRow>
</template>
