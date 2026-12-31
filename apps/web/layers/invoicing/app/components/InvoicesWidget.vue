<script setup lang="ts">
import type { UnpaidInvoicesData } from '../types/invoicing'

// The dashboard widget `invoices_unpaid`: what clients owe on invoices, and the ones whose day comes first.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { money } = useWorkText()
const { dueOf, lateOf } = useInvoiceText()

const unpaid = useRecord(async () => {
  const { widgets } = await api.get<{ widgets: { key: string; data: UnpaidInvoicesData | null }[] }>('/dashboard', { query: { keys: 'invoices_unpaid' } })
  const data = widgets[0]?.data
  if (!data) throw new Error('The dashboard has no data for this widget.')
  return data
})
const shown = computed(() => unpaid.data.value?.data ?? [])
const totals = computed(() => unpaid.data.value?.meta.totals)
</script>

<template>
  <UiCard :title="t('invoices.widget.title')" data-testid="invoices-widget">
    <template v-if="shown.length" #action>
      <NuxtLink :to="localePath('/app/invoices?show=waiting')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-all-invoices">{{ t('work.see_all') }}</NuxtLink>
    </template>
    <UiAsync :pending="unpaid.pending.value" :error="unpaid.error.value" :empty="!shown.length" @retry="unpaid.load()">
      <template #empty>
        <UiEmptyState :message="t('invoices.widget.empty')" :action-label="can('invoicing.create') ? t('invoices.add') : undefined" :action-to="can('invoicing.create') ? localePath('/app/invoices/new') : undefined" />
      </template>
      <div v-if="totals" class="mb-1">
        <p class="text-stat text-ink lg:text-stat-lg"><UiMoney v-bind="totals.open" data-testid="unpaid-open" /></p>
        <p v-if="totals.overdue.amount" class="text-caption font-semibold text-attention" data-testid="unpaid-late">{{ t('invoices.widget.late', { amount: money(totals.overdue) }) }}</p>
        <DueConversionNote :conversion="totals" />
      </div>
      <UiList>
        <UiListRow v-for="invoice in shown" :key="invoice.id" class="relative" :caption="invoice.due_on ? dueOf(invoice) : undefined" :data-invoice-id="invoice.id">
          <template #title>
            <NuxtLink :to="localePath(`/app/invoices/${invoice.id}`)" class="after:absolute after:inset-0 after:rounded-nav focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ invoice.contact.name }}</bdi></NuxtLink>
          </template>
          <template #end>
            <div class="flex flex-col items-end">
              <UiMoney v-bind="invoice.remaining" class="text-amount text-ink" />
              <UiStatus v-if="invoice.is_overdue && invoice.due_on" kind="attention">{{ lateOf(invoice.due_on) }}</UiStatus>
              <span v-else-if="invoice.status === 'partial'" class="text-caption text-muted">{{ t('invoices.of', { amount: money(invoice.total) }) }}</span>
            </div>
          </template>
        </UiListRow>
      </UiList>
    </UiAsync>
  </UiCard>
</template>
