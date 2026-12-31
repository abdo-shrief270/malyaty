<script setup lang="ts">
import type { InvoiceWithItems } from '../../../../types/invoicing'

const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const { can } = useCapabilities()
const toasts = useToasts()

const id = String(route.params.id)
const canView = computed(() => can('invoicing.view'))
const invoice = useInvoice(id)
const settings = useInvoiceSettings()
const shown = computed(() => invoice.data.value)
useHead({ title: () => t('invoices.form.edit_title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
const back = computed(() => localePath(`/app/invoices/${id}`))
/** Decided once: what is typed must not vanish when somebody else sends it meanwhile. The editor says so then. */
const mayChange = ref(false)
watch(shown, (now) => (mayChange.value ||= !!now?.can.update), { immediate: true })

async function retry(): Promise<void> {
  await Promise.all([invoice.load(), settings.load()])
  await giveFocusBack()
}
async function onSaved(_invoice: InvoiceWithItems, next: 'keep' | 'send'): Promise<void> {
  toasts.success(t(next === 'send' ? 'invoices.saved_unsent' : 'invoices.saved'))
  await navigateTo(next === 'send' ? `${back.value}/send` : back.value)
}
async function onClosed(message: string): Promise<void> {
  toasts.error(message)
  await navigateTo(back.value, { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView" :to="back" :label="shown?.number ?? t('invoices.one.draft_title')" />
    <InvoiceEditor v-if="canView && shown && settings.data.value && mayChange" :invoice="shown" :settings="settings.data.value" :reload="invoice.refresh" @saved="onSaved" @closed="onClosed" />
    <template v-else>
      <UiPageHeader :title="t('invoices.form.edit_title')" />
      <SettingsNoAccess v-if="!canView" />
      <UiSkeleton v-else-if="invoice.pending.value || settings.pending.value" shape="form" />
      <ContactRecordError v-else-if="!shown || !settings.data.value" :error="invoice.error.value ?? settings.error.value" :gone="t('invoices.gone')" @retry="retry" />
      <UiNotice v-else data-testid="no-change">{{ t('invoices.no_change') }}</UiNotice>
    </template>
  </div>
</template>
