<script setup lang="ts">
import type { AccountMoney, AccountType } from '../types/accounts'

// The balance of an account in its own currency, for the end of a row. What is owed on a credit card is said ("You owe
// EGP 3,000") and not shown as a minus; a balance below zero anywhere else says so beside its minus.
//
//   <AccountBalance :type="account.type" :balance="account.current_balance" />
const props = defineProps<{ type: AccountType; balance: AccountMoney }>()

const { t } = useI18n()
const state = computed(() => balanceState(props.type, props.balance.amount))
</script>

<template>
  <span class="inline-flex max-w-full flex-wrap items-baseline justify-end gap-x-2" :data-balance="state">
    <span v-if="state !== 'plain'" class="text-caption font-normal" :class="state === 'below' ? 'text-attention' : 'text-muted'">{{ t(`accounts.balance.${state}`) }}</span>
    <UiMoney v-if="state !== 'settled'" class="text-amount" :amount="shownBalance(type, balance.amount)" :currency="balance.currency" />
  </span>
</template>
