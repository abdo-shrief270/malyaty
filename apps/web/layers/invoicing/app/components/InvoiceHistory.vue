<script setup lang="ts">
import type { InvoiceWithItems } from '../types/invoicing'

// What the API tells of the life of an invoice, the newest first.
const props = defineProps<{ invoice: InvoiceWithItems }>()

const { t, locale } = useI18n()
const { user } = useSession()
const { counted, day } = useWorkText()
const timezone = useWorkspaces().current.value?.timezone

function at(iso: string): string {
  // `en-CA` writes a day as the API does.
  const plain = new Intl.DateTimeFormat('en-CA', { timeZone: timezone, dateStyle: 'short' }).format(new Date(iso))
  const time = new Intl.DateTimeFormat(intlLocale(locale.value), { timeZone: timezone, hour: 'numeric', minute: '2-digit', hour12: true, numberingSystem: 'latn' }).format(new Date(iso))
  return t('invoices.one.happened.at', { day: day(plain), time })
}
const by = computed(() => {
  const who = props.invoice.created_by
  return !who ? '' : who.id === user.value?.id ? t('invoices.one.happened.by_you') : t('invoices.one.happened.by', { name: isolate(who.name) })
})
const events = computed(() => {
  const { last_sent_at: sentAt, last_sent_to: to, sent_count: times, issued_at: issuedAt, created_at: madeAt } = props.invoice
  return [
    ...(sentAt ? [{ key: 'emailed', icon: 'send', title: times > 1 ? counted('invoices.one.happened.emailed_times', times) : t('invoices.one.happened.emailed'), about: to ? isolate(to) : '', at: at(sentAt) }] : []),
    // Sent from here it got both at once.
    ...(issuedAt && !sentAt ? [{ key: 'issued', icon: 'check', title: t('invoices.one.happened.issued'), about: t('invoices.one.happened.issued_as'), at: at(issuedAt) }] : []),
    { key: 'made', icon: 'file-text', title: t('invoices.one.happened.made'), about: by.value, at: at(madeAt) },
  ]
})
</script>

<template>
  <UiCard :title="t('invoices.one.history')" data-testid="invoice-history">
    <UiList>
      <UiListRow v-for="event in events" :key="event.key" :title="event.title" :data-event="event.key">
        <template #start><span class="flex size-10 items-center justify-center rounded-full bg-ground text-ink"><UiIcon :name="event.icon" :size="20" /></span></template>
        <template v-if="event.about" #caption><span class="wrap-anywhere">{{ event.about }}</span></template>
        <template #end><span class="text-caption text-muted">{{ event.at }}</span></template>
      </UiListRow>
    </UiList>
  </UiCard>
</template>
