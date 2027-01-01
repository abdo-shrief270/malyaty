<script setup lang="ts">
import type { EnvelopeMonth } from '../types/budgets'

// A month in envelopes: what is still to share out, and what is left in each.
const props = defineProps<{ plan: EnvelopeMonth; when: 'past' | 'now' | 'ahead'; reload: () => Promise<void> }>()
const emit = defineEmits<{ changed: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const { money, positive, monthName } = useBudgetText()
const links = useBudgetLinks()
const toasts = useToasts()

const days = computed(() => budgetMonthDays(props.plan.month))
/** An earlier month can belong to an earlier time with envelopes, which the API leaves as it was. */
const mayFill = computed(() => can('budgets.update') && props.when !== 'past')
const isOver = computed(() => props.plan.to_allot.amount < 0)
const about = computed(() => {
  const { income, allotted, from_before: before, month } = props.plan
  const main = t({ past: 'budgets.envelopes.about_past', now: 'budgets.envelopes.about', ahead: 'budgets.envelopes.about_ahead' }[props.when], { income: money(income), allotted: money(allotted), month: monthName(month) })
  if (!before.amount) return main
  return `${main}. ${t(before.amount > 0 ? 'budgets.envelopes.from_before' : 'budgets.envelopes.from_before_less', { amount: money(positive(before)) })}`
})
const linkOf = (category: string | null): string | undefined => (props.when === 'ahead' ? undefined : links.spent({ category }, days.value))

// --- money goes in ------------------------------------------------------------------------------------------------------
const formOpen = ref(false)
const chosen = ref<string | null>(null)
const envelope = computed(() => props.plan.envelopes.find((item) => item.category.id === chosen.value) ?? null)
function add(id: string): void {
  chosen.value = id
  formOpen.value = true
}
function onSaved(): void {
  toasts.success(t('budgets.envelopes.added', { name: isolate(envelope.value?.category.name) }))
  emit('changed')
}
</script>

<template>
  <div class="flex flex-col gap-[22px]" data-testid="envelopes">
    <BudgetFigure :label="t(isOver ? 'budgets.envelopes.too_much' : 'budgets.envelopes.to_share')" v-bind="positive(plan.to_allot)" :about="about" />
    <UiEmptyState v-if="!plan.envelopes.length" :message="t('budgets.envelopes.empty')" :action-label="mayFill && when === 'now' ? t('budgets.envelopes.start') : undefined" :action-to="mayFill && when === 'now' ? localePath('/app/budgets/setup') : undefined" />
    <div v-else class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
      <BudgetEnvelopeCard v-for="item in plan.envelopes" :key="item.category.id" :envelope="item" :to="linkOf(item.category.id)" :can-add="mayFill" @add="add(item.category.id)" />
    </div>
    <UiCard v-if="plan.without_envelope.spent.amount" :title="t('budgets.envelopes.without')" :description="t('budgets.envelopes.without_text', { amount: money(plan.without_envelope.spent) })" data-testid="without-envelope">
      <BudgetSpentList :categories="plan.without_envelope.categories" :days="days" />
    </UiCard>
    <BudgetEnvelopeDialog v-if="envelope" v-model:open="formOpen" :month="plan.month" :envelope="envelope" :left="plan.to_allot" :reload="reload" @saved="onSaved" />
  </div>
</template>
