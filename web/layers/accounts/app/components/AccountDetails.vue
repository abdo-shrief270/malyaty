<script setup lang="ts">
import type { Account } from '../types/accounts'

// What is known about an account besides its balance.
const props = defineProps<{ account: Account }>()

const { t, locale } = useI18n()
const currencies = useCurrencies()

const rows = computed(() => {
  const { type, holder, institution, last_four, currency, visibility, include_in_safe_to_spend: spend } = props.account
  return [
    { key: 'type', value: t(`accounts.types.${type}`) },
    { key: 'holder', value: holder?.name },
    { key: 'institution', value: institution },
    { key: 'last_four', value: last_four },
    { key: 'currency', value: t('currency.code_and_name', { code: currency, name: currencies.nameOf(currency) }) },
    { key: 'visibility', value: t(`accounts.details.visibility_${visibility}`) },
    { key: 'spend', value: t(spend ? 'accounts.details.yes' : 'accounts.details.no') },
  ].filter((row) => row.value)
})
const opening = computed(() => props.account.opening_balance)
</script>

<template>
  <UiCard :title="t('accounts.details.title')">
    <dl class="divide-y divide-line" data-testid="account-details">
      <div class="flex flex-wrap justify-between gap-x-6 gap-y-0.5 py-3" data-detail="opening">
        <dt class="text-body text-muted">{{ t(account.type === 'credit_card' ? 'accounts.details.opening_owed' : 'accounts.details.opening') }}</dt>
        <dd class="text-body font-semibold break-words text-ink">
          <UiMoney :amount="shownBalance(account.type, opening.amount)" :currency="opening.currency" />
          <span class="ms-1.5 font-normal text-muted">{{ t('accounts.details.opening_on', { date: formatDate(account.opening_on, locale) }) }}</span>
        </dd>
      </div>
      <div v-for="row in rows" :key="row.key" class="flex flex-wrap justify-between gap-x-6 gap-y-0.5 py-3" :data-detail="row.key">
        <dt class="text-body text-muted">{{ t(`accounts.details.${row.key}`) }}</dt>
        <dd class="text-body font-semibold break-words text-ink"><bdi>{{ row.value }}</bdi></dd>
      </div>
    </dl>
  </UiCard>
</template>
