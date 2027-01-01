<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Transaction } from '../../../../types/transactions'

// Changes one transaction. Its `can` decides.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const list = useTransactionsLink()

useHead({ title: () => t('transactions.form.edit_title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const id = String(route.params.id)
const canView = computed(() => can('transactions.view'))
const load = async (one: string) => (await api.get<ApiData<Transaction>>(`/transactions/${encodeURIComponent(one)}`)).data
const record = useRecord<Transaction | null>(async () => {
  if (!canView.value) return null
  const transaction = await load(id)
  // The form is about what leaves the first account, and so is its rate. The side where the money arrives has another one.
  const { direction, counterpart } = transaction
  if (direction === 'out' || !counterpart?.transaction_id || counterpart.amount?.currency === transaction.amount.currency) return transaction
  const { fx_rate, fx_typed } = await load(counterpart.transaction_id)
  return { ...transaction, fx_rate, fx_typed }
})
const shown = computed(() => record.data.value)
const back = computed(() => localePath(`/app/transactions/${id}`))

async function onSaved(): Promise<void> {
  toasts.success(t('common.saved'))
  await navigateTo(back.value, { replace: true })
}

async function retry(): Promise<void> {
  await record.load()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="shown ? back : list" :label="t(shown ? 'common.back' : 'transactions.title')" />
    <UiPageHeader :title="t('transactions.form.edit_title')" />
    <SettingsNoAccess v-if="!canView" />
    <UiSkeleton v-else-if="record.pending.value" shape="form" :count="5" />
    <ContactRecordError v-else-if="!shown" :error="record.error.value" :gone="t('transactions.gone')" @retry="retry" />
    <UiNotice v-else-if="!shown.can.update" kind="attention" data-testid="no-change">{{ (shown.status !== 'void' && shown.in_use_by?.message) || t('transactions.no_change') }}</UiNotice>
    <TransactionForm v-else :transaction="shown" :reload="record.refresh" @saved="onSaved" @cancel="navigateTo(back)" />
  </div>
</template>
