<script setup lang="ts">
import type { Transaction } from '#layers/transactions/app/types/transactions'
import type { ApiData } from '~/types/api'
import type { SharedExpense } from '../../../types/splits'

// Splits a cost: a new one, or with `?transaction=` one that is recorded already.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()

useHead({ title: () => t('splits.add') })
const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const id = String(route.query.transaction ?? '')
const canAdd = computed(() => ['shared_expenses.create', 'dues.create', id ? 'transactions.view' : 'transactions.create'].every(can))
const expense = useRecord<{ transaction: Transaction | null }>(async () => ({ transaction: id && canAdd.value ? (await api.get<ApiData<Transaction>>(`/transactions/${encodeURIComponent(id)}`)).data : null }))
const transaction = computed(() => expense.data.value?.transaction ?? null)

const back = computed(() => {
  if (id) return { to: localePath(`/app/transactions/${id}`), label: transaction.value?.description || t('transactions.title') }
  return can('people_ledger.view') ? { to: localePath('/app/people'), label: t('people.title') } : { to: localePath('/app/shared-expenses'), label: t('splits.title') }
})
async function retry(): Promise<void> {
  await expense.load()
  await giveFocusBack()
}
async function onSaved(split: SharedExpense): Promise<void> {
  toasts.success(t('splits.done.added'))
  await navigateTo(localePath(`/app/shared-expenses/${split.id}`), { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="back.to" :label="back.label" />
    <UiPageHeader :title="t('splits.add')" />
    <SettingsNoAccess v-if="!canAdd" />
    <UiSkeleton v-else-if="expense.pending.value" shape="form" :count="4" />
    <ContactRecordError v-else-if="expense.error.value" :error="expense.error.value" :gone="t('transactions.gone')" @retry="retry" />
    <UiNotice v-else-if="transaction?.in_use_by" data-testid="no-split">{{ transaction.in_use_by.message }}</UiNotice>
    <SplitForm v-else :transaction="transaction" @saved="onSaved" />
  </div>
</template>
