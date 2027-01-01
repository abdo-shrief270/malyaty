<script setup lang="ts">
import type { DebtPlan } from '../types/debts'

// The month in which nothing is owed any more, or what is in the way of it.
const props = defineProps<{ plan: DebtPlan }>()

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const { money, monthName, extraText, adviceOf, isWithoutTerms } = useDebtText(() => props.plan)

/** Their interest is in no sum, also when they have an end. */
const withoutTerms = computed(() => props.plan.debts.filter(isWithoutTerms))
/** The one that never ends says more than the one nobody agreed on. */
const stuck = computed(() => {
  const others = props.plan.debts.filter((debt) => debt.problem && !isWithoutTerms(debt))
  return others.find((debt) => debt.problem === 'never_ends') ?? others[0] ?? null
})
const sentence = computed(() => [t('debts.owed', { amount: money(props.plan.owed) }), extraText()].filter(Boolean).join(' '))
</script>

<template>
  <section data-testid="debt-head" aria-live="polite">
    <template v-if="plan.ends_on">
      <h2 class="text-[1.0625rem] leading-normal font-medium text-muted">{{ t('debts.nothing_by') }}</h2>
      <p class="text-[2.25rem] leading-[1.3] font-extrabold text-ink lg:text-[2.875rem]" data-testid="debt-free">{{ monthName(plan.ends_on, true) }}</p>
      <p class="text-body text-muted">{{ sentence }}</p>
    </template>
    <template v-else>
      <h2 class="text-[1.0625rem] leading-normal font-medium text-muted">{{ t('debts.owed_now') }}</h2>
      <UiMoney v-bind="plan.owed" class="max-w-full flex-wrap text-[2.25rem] leading-[1.3] font-extrabold text-ink lg:text-[2.875rem] [&>:not(.ltr-run)]:text-[1.5rem] [&>.ltr-run]:break-all" />
      <p v-if="stuck" class="max-w-prose text-body text-ink" data-testid="debt-stuck">{{ adviceOf(stuck) }}</p>
    </template>
    <div v-for="card in withoutTerms" :key="card.record.id" class="mt-3 flex flex-col items-start gap-2" data-testid="card-without-terms">
      <p class="max-w-prose text-body text-ink">{{ adviceOf(card) }}</p>
      <UiButton v-if="can('credit_cards.view')" variant="secondary" size="sm" :to="localePath(`/app/cards/${card.record.id}/settings`)" data-testid="set-card">{{ t('debts.set_card') }}</UiButton>
    </div>
  </section>
</template>
