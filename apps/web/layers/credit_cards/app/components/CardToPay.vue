<script setup lang="ts">
import type { Card } from '../types/cards'

// The large line of a card: what is to pay and by when, and the least that can be paid. With nothing to pay it says when the next
// statement comes.
const props = defineProps<{ card: Card }>()
const { t } = useI18n()
const { money, longDay, daysLeft } = useCardText()

const now = computed(() => props.card.to_pay)
const isLate = computed(() => !!now.value && now.value.days_left < 0)
const title = computed(() => (now.value ? t(isLate.value ? 'cards.pay.was_due' : 'cards.pay.by', { date: longDay(now.value.due_on) }) : t('cards.pay.nothing')))
const about = computed(() => {
  if (!now.value) return props.card.open_period ? t('cards.pay.next_statement', { date: longDay(props.card.open_period.closes_on) }) : ''
  return now.value.minimum.amount ? t('cards.pay.about', { when: daysLeft(now.value.days_left), amount: money(now.value.minimum) }) : t('cards.pay.about_least_paid', { when: daysLeft(now.value.days_left) })
})
/** Only when it is not all of it. */
const late = computed(() => (props.card.overdue && now.value && !isLate.value && props.card.overdue.amount < now.value.amount.amount ? props.card.overdue : null))
</script>

<template>
  <section aria-live="polite" data-testid="card-to-pay">
    <h2 class="text-section font-medium text-muted">{{ title }}</h2>
    <AccountFigure v-if="now" v-bind="now.amount" />
    <p v-if="about" class="text-body" :class="isLate ? 'font-semibold text-danger' : 'text-muted'">{{ about }}</p>
    <p v-if="late" class="text-body font-semibold text-danger" data-testid="card-late">{{ t('cards.pay.part_late', { amount: money(late) }) }}</p>
  </section>
</template>
