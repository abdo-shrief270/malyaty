<script setup lang="ts">
import type { DraftAccount } from '../types/onboarding'

// How much is in each account. A round number is enough, and an empty field starts at zero.
const emit = defineEmits<{ next: [] }>()

const { t } = useI18n()
const { draft, main, currencyOf, nameOf } = useOnboarding()
const invalid = reactive<Record<number, boolean>>({})
const blocked = computed(() => draft.value.accounts.some((account) => invalid[account.id]))

function setCurrency(account: DraftAccount, code: string | null): void {
  if (code) account.currency = code
}

/** Text that is no amount was not an answer: it is asked again, also when somebody leaves the page with it. */
function setInvalid(account: DraftAccount, isInvalid: boolean): void {
  invalid[account.id] = isInvalid
  if (isInvalid) account.isAsked = false
}

function done(skip: boolean): void {
  if (!skip && blocked.value) return
  for (const account of draft.value.accounts) {
    if (skip) account.amount = null
    account.isAsked = true
  }
  emit('next')
}
</script>

<template>
  <form class="flex flex-1 flex-col gap-5" novalidate @submit.prevent="done(false)">
    <ul class="flex flex-col gap-2.5">
      <li v-for="account in draft.accounts" :key="account.id" class="flex flex-col gap-3 rounded-tile bg-surface px-4 py-3 sm:flex-row sm:items-center" :data-testid="`balance-${account.type}${account.isForeign ? '-foreign' : ''}`">
        <span class="flex min-w-0 flex-1 items-center gap-3">
          <UiIcon :name="iconOfAccount(account)" :size="22" class="shrink-0 text-primary-strong" />
          <span class="min-w-0">
            <span class="block text-row break-words">{{ nameOf(account) }}</span>
            <span v-if="account.type === 'credit_card'" class="block text-caption text-muted">{{ t('onboarding.balances.owed') }}</span>
          </span>
        </span>
        <CurrencyPicker
          v-if="account.isForeign"
          :model-value="currencyOf(account)"
          :label="t('onboarding.balances.currency')"
          hide-label
          required
          :exclude="[main]"
          class="sm:w-44"
          @update:model-value="setCurrency(account, $event)"
        />
        <MoneyInput
          v-model="account.amount"
          :invalid="invalid[account.id]"
          :currency="currencyOf(account)"
          :label="t('onboarding.balances.field', { account: nameOf(account) })"
          hide-label
          :negative="account.type === 'bank'"
          class="sm:w-44"
          @update:invalid="setInvalid(account, $event)"
        />
      </li>
    </ul>
    <div class="mt-auto flex flex-col gap-2.5 sm:mt-0 sm:flex-row">
      <UiButton type="submit" class="max-sm:w-full" data-testid="next">{{ t('onboarding.next') }}</UiButton>
      <UiButton variant="secondary" class="max-sm:w-full" data-testid="skip-balances" @click="done(true)">{{ t('onboarding.balances.skip') }}</UiButton>
    </div>
  </form>
</template>
