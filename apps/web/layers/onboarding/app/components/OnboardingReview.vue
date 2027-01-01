<script setup lang="ts">
import type { OnboardingStep } from '../types/onboarding'

// Everything that will be made, to approve once. "Change an answer" turns the rows into links to their questions.
const emit = defineEmits<{ change: [step: OnboardingStep]; done: [] }>()

const { t } = useI18n()
const { draft, main, currencyOf, nameOf, balanceOf, complete } = useOnboarding()
const currencies = useCurrencies()
const form = useFormSubmit()
const isChanging = ref(false)

const rows = computed(() => [
  { key: 'purpose', step: 'purpose' as const, label: t('onboarding.review.purpose'), value: t(`onboarding.review.purposes.${draft.value.purpose}`) },
  ...(draft.value.purpose === 'business' ? [{ key: 'name', step: 'name' as const, label: t('onboarding.name.label'), value: draft.value.name }] : []),
  { key: 'currency', step: 'currency' as const, label: t('onboarding.review.currency'), value: currencies.nameOf(draft.value.currency!) },
  ...(draft.value.accounts.length
    ? draft.value.accounts.map((account) => ({ key: `account-${account.id}`, step: 'balances' as const, label: nameOf(account), money: { amount: balanceOf(account) ?? 0, currency: currencyOf(account) } }))
    : [{ key: 'accounts', step: 'accounts' as const, label: t('onboarding.review.accounts'), value: t('onboarding.review.no_accounts') }]),
  ...(draft.value.accounts.some((account) => currencyOf(account) !== main.value) ? [{ key: 'modules', step: null, label: t('onboarding.review.modules'), value: t('onboarding.review.other_currencies') }] : []),
])

// The API names the field; here the sentence about it is what helps.
const problem = computed(() => Object.values(form.fieldErrors.value)[0]?.[0] ?? form.error.value)

async function start(): Promise<void> {
  const { ok } = await form.run(complete)
  if (ok) emit('done')
}
</script>

<template>
  <div class="flex flex-1 flex-col gap-5">
    <dl class="rounded-card bg-surface px-[18px] py-1.5" data-testid="review">
      <div v-for="row in rows" :key="row.key" class="relative flex min-h-[54px] items-center gap-3 border-b border-line py-1.5 last:border-0" :data-testid="`review-${row.key}`">
        <dt class="min-w-0 flex-1 text-body break-words text-muted">{{ row.label }}</dt>
        <dd class="min-w-0 text-end text-row break-words"><UiMoney v-if="'money' in row && row.money" :amount="row.money.amount" :currency="row.money.currency" /><template v-else-if="'value' in row">{{ row.value }}</template></dd>
        <button v-if="isChanging && row.step" type="button" class="inline-flex size-11 shrink-0 items-center justify-center rounded-full text-primary after:absolute after:inset-0" :aria-label="t('onboarding.review.change_one', { answer: row.label })" :data-testid="`change-${row.key}`" @click="emit('change', row.step)">
          <UiIcon name="pencil" :size="18" />
        </button>
      </div>
      <div v-if="isChanging && draft.accounts.length" class="flex min-h-[54px] items-center border-t border-line">
        <UiButton variant="link" icon="plus" data-testid="change-accounts" @click="emit('change', 'accounts')">{{ t('onboarding.review.other_accounts') }}</UiButton>
      </div>
    </dl>
    <div class="mt-auto flex flex-col gap-2.5 sm:mt-0">
      <UiNotice v-if="problem" kind="danger" data-testid="form-error">{{ problem }}</UiNotice>
      <div class="flex flex-col gap-2.5 sm:flex-row">
        <UiButton :loading="form.pending.value" class="max-sm:w-full" data-testid="start" @click="start">{{ t('onboarding.review.start') }}</UiButton>
        <UiButton v-if="!isChanging" variant="secondary" icon="pencil" :disabled="form.pending.value" class="max-sm:w-full" data-testid="change" @click="isChanging = true">{{ t('onboarding.review.change') }}</UiButton>
      </div>
      <p class="text-caption text-muted max-sm:text-center">{{ t('onboarding.review.note') }}</p>
    </div>
  </div>
</template>
