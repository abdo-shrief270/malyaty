<script setup lang="ts">
import type { InvoiceWithItems } from '../../../types/invoicing'

// A new invoice. `?project=` says what it is for, and `&hours=all` puts all its hours that are on no invoice yet on it.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const { can } = useCapabilities()
const toasts = useToasts()

useHead({ title: () => t('invoices.add') })

const root = ref<HTMLElement | null>(null)
usePageFocus(root)
const mayAdd = computed(() => can('invoicing.view') && can('invoicing.create'))
const settings = useInvoiceSettings()
const start = { project: typeof route.query.project === 'string' ? route.query.project : undefined, hours: route.query.hours === 'all' }

async function onSaved(invoice: InvoiceWithItems, next: 'keep' | 'send'): Promise<void> {
  toasts.success(t(next === 'send' ? 'invoices.saved_unsent' : 'invoices.saved'))
  await navigateTo(localePath(next === 'send' ? `/app/invoices/${invoice.id}/send` : `/app/invoices/${invoice.id}`), { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="localePath('/app/invoices')" :label="t('invoices.title')" />
    <InvoiceEditor v-if="mayAdd && settings.data.value" :settings="settings.data.value" :start="start" @saved="onSaved" />
    <template v-else>
      <UiPageHeader :title="t('invoices.add')" />
      <SettingsNoAccess v-if="!mayAdd" />
      <UiSkeleton v-else-if="settings.pending.value" shape="form" />
      <UiErrorState v-else :error="settings.error.value" @retry="settings.load()" />
    </template>
  </div>
</template>
