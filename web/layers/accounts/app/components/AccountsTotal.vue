<script setup lang="ts">
import type { AccountTotals } from '../types/accounts'

// What all accounts in use come to (`meta.totals` of the API) as the one large number of the page, a sentence that says
// what it means, and what is not in it. Without `hasTotal` nothing could be converted, and only that is said.
const props = defineProps<{ totals: AccountTotals; hasTotal: boolean; hasPrivate: boolean }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const labels = useLabels()
const currencies = useCurrencies()

const money = (amount: number): string => formatMoney(amount, props.totals.net.currency, locale.value)
const isShort = computed(() => props.totals.net.amount < 0)
const sentence = computed(() => {
  const { assets, debts } = props.totals
  if (isShort.value) return t('accounts.total.short_text', { assets: money(assets.amount), debts: money(Math.abs(debts.amount)) })
  return debts.amount ? t('accounts.total.after_debts', { debts: money(-debts.amount) }) : t('accounts.total.of_all')
})
const missing = computed(() => labels.list(props.totals.missing_currencies.map(currencies.nameOf)))
</script>

<template>
  <section class="mb-[22px] flex flex-col items-start gap-1" data-testid="accounts-total">
    <template v-if="hasTotal">
      <h2 class="text-section font-medium text-muted">{{ t(isShort ? 'accounts.total.short' : 'accounts.total.have') }}</h2>
      <AccountFigure :amount="Math.abs(totals.net.amount)" :currency="totals.net.currency" />
      <p class="text-body text-muted" data-testid="total-sentence">{{ sentence }}</p>
      <p v-if="totals.is_converted" class="text-caption text-muted" data-testid="total-converted">{{ t('accounts.total.converted', { date: formatDate(totals.rates_on, locale) }) }}</p>
      <p v-if="hasPrivate" class="text-caption text-muted" data-testid="total-private">{{ t('accounts.total.private') }}</p>
    </template>
    <UiNotice v-if="totals.missing_currencies.length" kind="attention" :title="t(hasTotal ? 'accounts.total.missing_title' : 'accounts.total.none_title')" class="w-full" :class="{ 'mt-3': hasTotal }" data-testid="total-missing">
      {{ t(hasTotal ? 'accounts.total.missing' : 'accounts.total.none', { currencies: missing, base: currencies.nameOf(totals.net.currency) }) }}
      <template v-if="can('multi_currency.view')" #action>
        <UiButton variant="secondary" size="sm" :to="localePath('/app/settings/exchange-rates')">{{ t('accounts.total.rates') }}</UiButton>
      </template>
    </UiNotice>
  </section>
</template>
