<script setup lang="ts">
import type { EntryDraft } from '#layers/transactions/app/utils/entry-draft'
import type { Transaction, TransactionStatus } from '#layers/transactions/app/types/transactions'

// Pays a card: the form of a transfer, with the card and what is to pay filled in. Less can be paid, and from any account.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const accounts = useAccounts()
const recorded = useRecorded()
const { money, longDay } = useCardText()
useHead({ title: () => t('cards.actions.pay') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
const id = String(route.params.id)
const record = useCardRecord(id)
const { card, canView } = record
const back = computed(() => localePath(`/app/cards/${id}`))

// Which accounts there are decides in which currency the amount is.
const isReady = ref(false)
onMounted(async () => {
  await accounts.load()
  isReady.value = true
})
const sources = computed(() => accounts.active.value.filter((account) => account.id !== id))
const start = computed<EntryDraft | null>(() => {
  const now = card.value
  if (!now || !isReady.value) return null
  const amount = now.to_pay?.amount.amount ?? null
  const { currency } = now.account
  const isSame = sources.value.some((account) => account.currency === currency)
  // From an account in another currency it is known what arrives, not what leaves.
  return { ...emptyDraft('transfer'), to: id, ...(isSame ? { amount, currency } : { received: amount, arrivesIn: currency }) }
})

function onSaved(transaction: Transaction, status: TransactionStatus): void {
  recorded.tell(transaction, status)
  void navigateTo(back.value, { replace: true })
}
async function retry(): Promise<void> {
  await record.load()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="card ? back : localePath('/app/cards')" :label="card ? card.account.name : t('cards.title')" />
    <UiPageHeader :title="t('cards.actions.pay')" />
    <SettingsNoAccess v-if="!canView || (card && !card.can.pay)" />
    <UiSkeleton v-else-if="record.pending.value || (card && !start)" shape="form" :count="4" />
    <ContactRecordError v-else-if="!card" :error="record.error.value" :gone="t('cards.gone')" @retry="retry" />
    <UiEmptyState
      v-else-if="accounts.list.value !== null && !sources.length"
      :message="t(accounts.canCreate.value ? 'cards.pay.no_account' : 'cards.pay.no_account_ask')"
      :action-label="accounts.canCreate.value ? t('accounts.add') : undefined"
      :action-to="accounts.canCreate.value ? localePath('/app/accounts') : undefined"
      data-testid="no-account"
    />
    <template v-else-if="start">
      <p v-if="card.to_pay" class="mb-5 max-w-xl text-body text-muted" data-testid="pay-text">{{ t(card.to_pay.days_left < 0 ? 'cards.pay.text_late' : card.to_pay.minimum.amount ? 'cards.pay.text' : 'cards.pay.text_least_paid', { amount: money(card.to_pay.amount), least: money(card.to_pay.minimum), date: longDay(card.to_pay.due_on) }) }}</p>
      <TransactionForm :start="start" @saved="onSaved" @cancel="navigateTo(back)" />
    </template>
  </div>
</template>
