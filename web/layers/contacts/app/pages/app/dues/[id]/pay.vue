<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Due, DuePayment } from '../../../../types/contacts'

// Pays one amount somebody owes, or a part of it. `can.settle` decides, also for one that another record made.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const accounts = useAccounts()
const { today } = useExchangeRates()
const toasts = useToasts()

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const id = String(route.params.id)
const canView = computed(() => can('dues.view'))
const due = useRecord<Due | null>(async () => (canView.value ? (await api.get<ApiData<Due>>(`/dues/${id}`)).data : null))
const shown = computed(() => due.data.value)
const title = computed(() => t(shown.value ? `dues.pay.title.${shown.value.direction}` : 'dues.title'))
useHead({ title })
const back = computed(() => localePath(`/app/dues/${id}`))

// A newer version may take nothing more because of the very payment that is on its way: the form says when it is done.
const isClosed = ref(false)
watch(
  () => shown.value === null,
  () => (isClosed.value = !shown.value?.can.settle),
)
async function close(): Promise<void> {
  isClosed.value = true
  await giveFocusBack()
}

const reason = computed(() => {
  const { value } = shown
  if (!value || value.status === 'cancelled') return 'cancelled'
  if (value.status === 'settled') return 'settled'
  return leftOf(value).amount ? 'may' : 'waiting'
})
const hasNoAccount = computed(() => accounts.list.value !== null && !accounts.active.value.length)

function tell({ remaining }: Due, { amount, status, occurred_on: day }: DuePayment, how: 'now' | 'recorded'): void {
  const [paid, left] = [amount, remaining].map((money) => isolate(formatMoney(money.amount, money.currency, locale.value)))
  if (status === 'posted') toasts.success(t(remaining.amount ? 'dues.pay.done.part' : 'dues.pay.done.all', { paid, left }))
  else if (how === 'recorded') toasts.push(t('dues.pay.done.linked', { paid }), 'attention')
  else if (day > today.value) toasts.success(t('dues.pay.done.planned', { paid }))
  else toasts.push(t('transactions.done.approval'), 'attention')
}
async function onSaved(now: Due, payment: DuePayment, how: 'now' | 'recorded'): Promise<void> {
  tell(now, payment, how)
  await navigateTo(back.value, { replace: true })
}

async function retry(): Promise<void> {
  await due.load()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="shown ? back : localePath('/app/dues')" :label="shown ? shown.title : t('dues.title')" />
    <UiPageHeader :title="title" />
    <SettingsNoAccess v-if="!canView" />
    <UiSkeleton v-else-if="due.pending.value" shape="form" :count="5" />
    <ContactRecordError v-else-if="!shown" :error="due.error.value" :gone="t('dues.gone')" @retry="retry" />
    <UiNotice v-else-if="isClosed" kind="attention" data-testid="no-payment">
      {{ t(`dues.pay.no.${reason}`) }}
      <template #action><UiButton variant="secondary" size="sm" :to="back" data-testid="to-due">{{ t('dues.form.open') }}</UiButton></template>
    </UiNotice>
    <template v-else-if="hasNoAccount">
      <UiEmptyState v-if="accounts.canCreate.value" :message="t('transactions.form.no_account')" :action-label="t('accounts.add')" :action-to="localePath('/app/accounts')" data-testid="no-account" />
      <UiEmptyState v-else :message="t('transactions.form.no_account_ask')" data-testid="no-account" />
    </template>
    <DuePaymentForm v-else :due="shown" :reload="due.refresh" @saved="onSaved" @closed="close" @cancel="navigateTo(back)" />
  </div>
</template>
