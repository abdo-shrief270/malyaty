<script setup lang="ts">
import type { DebtMethod } from '../../types/debts'

// The debt plan: when nothing is owed any more, what more money each month does, and when each debt ends. Nothing is recorded.
const { t } = useI18n()
const { capabilities } = useCapabilities()
const accounts = useAccounts()
const labels = useLabels()
useHead({ title: () => t('debts.title') })

const { answers, isInvalid, isTooMuch, canView, data: plan, error, pending, stale, load, refresh } = useDebtPlan()
const methods: DebtMethod[] = ['avalanche', 'snowball']
const currency = computed(() => plan.value?.owed.currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')
const firstId = useId()

const isEmpty = computed(() => !!plan.value && !plan.value.debts.length && !plan.value.without_rate.length)
/** Something costs interest, now or with the least. */
const hasCost = computed(() => !!plan.value?.debts.length && (plan.value.interest_of_least === null || plan.value.interest_of_least.amount > 0))

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(): Promise<void> {
  await load()
  await giveFocusBack()
}
// What this member records while it is open changes what is owed.
watch(
  () => accounts.list.value?.map((account) => `${account.id} ${account.current_balance.amount}`).join() ?? null,
  (now, before) => now !== null && before !== null && void refresh(),
)
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiPageHeader :title="t('debts.title')" />
    <SettingsNoAccess v-if="!canView" />
    <UiSkeleton v-else-if="pending && !plan" shape="card" />
    <UiErrorState v-else-if="!plan" :error="error" @retry="retry" />
    <div v-else class="flex flex-col gap-[22px]">
      <UiNotice v-if="stale" kind="attention" data-testid="stale">
        {{ t('contacts.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="refresh()">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>

      <section v-if="isEmpty" data-testid="no-debts">
        <p class="text-[2.25rem] leading-[1.3] font-extrabold text-ink lg:text-[2.875rem]">{{ t(plan.leaves_out.length ? 'debts.none_seen' : 'debts.none') }}</p>
        <p class="mt-2 text-body text-muted">{{ t('debts.none_text') }}</p>
      </section>
      <template v-else>
        <UiErrorState v-if="error" :error="error" @retry="retry" />
        <DebtPlanHead v-else-if="plan.debts.length" :plan="plan" :class="{ 'opacity-60': pending }" />

        <div v-if="plan.debts.length" class="grid items-start gap-[22px] lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)]">
          <div class="flex min-w-0 flex-col gap-[22px]">
            <UiCard :title="t('debts.your_plan')" data-testid="debt-form">
              <form class="flex flex-col gap-4" novalidate autocomplete="off" @submit.prevent>
                <MoneyInput v-model="answers.extra" v-model:invalid="isInvalid" :currency="currency" :label="t('debts.extra')" name="extra" :error="isTooMuch ? t('currency.money.large') : null" />
                <div role="group" :aria-labelledby="firstId">
                  <p :id="firstId" class="mb-1.5 text-caption font-semibold text-ink">{{ t('debts.which_first') }}</p>
                  <div class="flex flex-wrap gap-2">
                    <CategoryFilterChip v-for="method in methods" :key="method" :label="t(`debts.methods.${method}`)" :pressed="answers.method === method" :data-method="method" @click="answers.method = method" />
                  </div>
                </div>
                <p class="text-caption text-muted">{{ t('debts.methods_text') }}</p>
              </form>
            </UiCard>
            <DebtInterest v-if="!error && hasCost" :plan="plan" :class="{ 'opacity-60': pending }" />
          </div>
          <DebtEnds v-if="!error" :plan="plan" :class="{ 'opacity-60': pending }" :aria-busy="pending || undefined" />
        </div>
      </template>

      <UiNotice v-if="plan.without_rate.length" kind="attention" data-testid="debts-without-rate">{{ t('debts.without_rate', { names: labels.list(plan.without_rate.map(({ name }) => isolate(name))) }) }}</UiNotice>
      <p v-for="part in plan.leaves_out" :key="part" class="flex items-start gap-3 px-1 text-caption text-muted" :data-left-out="part"><UiIcon name="info" :size="20" class="shrink-0" />{{ t(`debts.leaves_out.${part}`) }}</p>
    </div>
  </div>
</template>
