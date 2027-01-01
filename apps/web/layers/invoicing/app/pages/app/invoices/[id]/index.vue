<script setup lang="ts">
import type { InvoiceWithItems } from '../../../../types/invoicing'

// One invoice: who owes what until when, what it looks like, what was paid, and what can be done with it, which `can` says.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const router = useRouter()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { today } = useExchangeRates()
const { counted, money } = useWorkText()
const toasts = useToasts()
const stillHere = useStillHere()
const pdf = useInvoicePdf()
const link = resolveComponent('NuxtLink')

const id = String(route.params.id)
const page = localePath(`/app/invoices/${id}`)
const canView = computed(() => can('invoicing.view'))
const invoice = useInvoice(id)
const settings = useInvoiceSettings()
const shown = computed(() => invoice.data.value)
const title = computed(() => (shown.value ? (shown.value.number ?? t('invoices.one.draft_title')) : t('invoices.title')))
useHead({ title: () => title.value })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
const isDraft = computed(() => shown.value?.status === 'draft')

async function retry(): Promise<void> {
  await Promise.all([invoice.load(), settings.load()])
  await giveFocusBack()
}

// --- who owes what --------------------------------------------------------------------------------------------------------------
const hero = computed(() => {
  const now = shown.value!
  const name = isolate(now.contact.name)
  if (now.status === 'draft') return { title: t('invoices.one.draft_hero', { name }), amount: now.total, about: [t('invoices.one.draft_about')] }
  if (now.status === 'void') return { title: t('invoices.one.void_hero', { name }), amount: now.total, about: [] }
  if (now.status === 'paid') return { title: t('invoices.one.paid_hero', { name }), amount: now.total, about: [] }
  return {
    title: t('invoices.one.owes', { name }),
    amount: now.remaining,
    about: [
      ...(now.due_on ? [untilWhen(now.due_on)] : []),
      ...(now.paid.amount ? [t('invoices.one.paid_of', { paid: money(now.paid), total: money(now.total) })] : []),
      ...(now.waiting.amount ? [t('invoices.one.in_waiting', { amount: money(now.waiting) })] : []),
    ],
  }
})
function untilWhen(day: string): string {
  const days = daysBetween(today.value, day)
  const date = formatDate(day, locale.value)
  if (!days) return t('invoices.one.pay_by_today')
  return days > 0 ? counted('invoices.one.pay_by', days, { date }) : counted('invoices.one.was_due', -days, { date })
}
const sheet = computed(() => {
  const now = shown.value!
  if (now.status !== 'draft') return sheetOf(now)
  const issuedOn = now.issued_on ?? today.value
  return { ...sheetOf(now), issued_on: issuedOn, due_on: now.due_on ?? (settings.data.value ? usualDueDay(issuedOn, settings.data.value) : null) }
})

// --- it is ready to be sent by hand --------------------------------------------------------------------------------------------
const isReady = ref(route.query.ready === '1')
onMounted(() => {
  // Said once, not again when the page is opened from the history.
  if (isReady.value) void router.replace({ query: {} })
})

// --- a payment ----------------------------------------------------------------------------------------------------------------------
const payOpen = ref(false)
watch(payOpen, async (isOpen) => {
  if (isOpen) return
  await nextTick()
  if (isFocusLost()) await keepFocus('[data-testid="invoice-pay"], [data-testid="invoice-pdf"]')
})
function onPaid(now: InvoiceWithItems): void {
  invoice.set(now)
}

// --- it goes away --------------------------------------------------------------------------------------------------------------------
const more = computed<'cancel' | 'refused' | 'delete' | null>(() => {
  const now = shown.value
  if (!now) return null
  if (now.can.delete) return 'delete'
  if (now.can.void) return 'cancel'
  // Who may send it could cancel it, were it not for the payments.
  return now.can.send && !isDraft.value && hasPayments(now) ? 'refused' : null
})
const askOpen = ref(false)
const asked = ref<'cancel' | 'refused' | 'delete'>('cancel')
const removing = useFormSubmit()
function ask(): void {
  asked.value = more.value!
  removing.clear()
  askOpen.value = true
}
watch(askOpen, (isOpen) => {
  if (!isOpen) void giveFocusBack()
})
async function cancel(): Promise<void> {
  const { ok, value } = await removing.run(async () => {
    try {
      return (await api.post<{ data: InvoiceWithItems }>(`/invoices/${id}/void`)).data
    } catch (cause) {
      if (isBehind(cause) && stillHere()) {
        await invoice.refresh()
        if (shown.value?.status === 'void') return shown.value
      }
      throw cause
    }
  })
  if (!stillHere()) return
  if (!ok) {
    // Something was paid meanwhile: say what to do about it.
    if (removing.errorCode.value === 'due_has_payments') asked.value = 'refused'
    return
  }
  invoice.set(value)
  askOpen.value = false
  toasts.success(t('invoices.one.cancel.done', { number: isolate(value.number) }))
}
async function remove(): Promise<void> {
  const { ok } = await removing.run(async () => {
    try {
      await api.delete(`/invoices/${id}`)
    } catch (cause) {
      if (isGone(cause)) return
      if (isBehind(cause) && stillHere()) {
        await invoice.refresh()
        if (isGone(invoice.error.value)) return
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  toasts.success(t('invoices.one.delete.done'))
  await navigateTo(localePath('/app/invoices'), { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView" :to="localePath('/app/invoices')" :label="t('invoices.title')" />
    <template v-if="!canView">
      <UiPageHeader :title="t('invoices.title')" />
      <SettingsNoAccess />
    </template>
    <UiSkeleton v-else-if="invoice.pending.value" shape="card" />
    <ContactRecordError v-else-if="!shown" :error="invoice.error.value" :gone="t('invoices.gone')" @retry="retry" />
    <div v-else class="flex flex-col gap-[22px]" data-testid="invoice">
      <UiPageHeader :title="title" class="mb-0!">
        <template #actions>
          <UiButton v-if="shown.can.pay" icon="arrow-down-left" data-testid="invoice-pay" @click="payOpen = true">{{ t('invoices.one.pay') }}</UiButton>
          <UiButton v-if="shown.can.send" :variant="isDraft ? 'primary' : 'secondary'" icon="send" :to="`${page}/send`" data-testid="invoice-send">{{ t(isDraft ? 'invoices.form.review' : shown.last_sent_at ? 'invoices.one.send_again' : 'invoices.one.send_first') }}</UiButton>
          <UiButton v-if="shown.can.update" variant="secondary" icon="pencil" :to="`${page}/edit`" data-testid="invoice-edit">{{ t('common.edit') }}</UiButton>
          <UiButton variant="secondary" icon="download" :loading="pdf.isOpening.value" data-testid="invoice-pdf" @click="pdf.open(shown)">{{ t('invoices.one.pdf') }}</UiButton>
          <UiIconButton v-if="more" icon="ellipsis" :label="t(more === 'delete' ? 'invoices.one.more_delete' : 'invoices.one.more_cancel')" data-testid="invoice-more" @click="ask" />
        </template>
      </UiPageHeader>

      <UiNotice v-if="isReady && !isDraft && shown.status !== 'void'" kind="positive" data-testid="invoice-ready">
        {{ t('invoices.send.ready', { number: isolate(shown.number) }) }}
        <template #action><UiButton size="sm" icon="download" :loading="pdf.isOpening.value" data-testid="ready-pdf" @click="pdf.open(shown)">{{ t('invoices.send.open_pdf') }}</UiButton></template>
      </UiNotice>
      <UiNotice v-if="isHeldByStage(shown)" data-testid="held-by-stage">{{ t('invoices.send.no_stage') }}</UiNotice>
      <UiNotice v-if="invoice.stale.value" kind="attention" data-testid="stale">
        {{ t('contacts.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="invoice.refresh()">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>

      <section aria-live="polite" data-testid="invoice-hero">
        <h2 class="text-body break-words text-muted">{{ hero.title }}</h2>
        <AccountFigure v-bind="hero.amount" />
        <p v-for="line in hero.about" :key="line" class="text-body text-muted">{{ line }}</p>
      </section>

      <div class="grid items-start gap-[22px] lg:grid-cols-[minmax(0,6fr)_minmax(0,4fr)]">
        <UiCard as="div" class="max-sm:p-3"><InvoiceSheet :sheet="sheet" :logo="settings.data.value?.logo?.download_url" /></UiCard>
        <div class="flex flex-col gap-[22px]">
          <InvoicePayments v-if="shown.status !== 'void' || shown.payments.length" :invoice="shown" @pay="payOpen = true" />
          <UiCard v-if="shown.project" as="div" data-testid="invoice-project">
            <component :is="can('projects.view') ? link : 'div'" :to="can('projects.view') ? localePath(`/app/projects/${shown.project.id}`) : undefined" class="flex min-h-11 items-center gap-4 text-ink" :class="{ 'hover:text-primary': can('projects.view') }">
              <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-ground"><UiIcon name="briefcase" :size="20" /></span>
              <span class="min-w-0 flex-1">
                <span class="block text-row break-words"><bdi>{{ shown.project.name }}</bdi></span>
                <span class="block text-caption text-muted">{{ t('invoices.one.project') }}</span>
              </span>
              <UiIcon v-if="can('projects.view')" name="chevron-right" :size="20" directional class="text-muted" />
            </component>
          </UiCard>
          <InvoiceHistory :invoice="shown" />
        </div>
      </div>

      <InvoicePaymentDialog v-if="shown.can.pay || payOpen" v-model:open="payOpen" :invoice="shown" :reload="invoice.refresh" @saved="onPaid" @behind="toasts.error($event)" />
      <UiDialog v-if="asked === 'refused'" v-model:open="askOpen" :title="t('invoices.one.cancel.refused_title')" :description="t('invoices.one.cancel.refused')">
        <template #actions>
          <UiButton variant="secondary" size="sm" data-testid="refused-close" @click="askOpen = false">{{ t('invoices.one.cancel.keep') }}</UiButton>
          <UiButton v-if="shown.due_id && can('dues.view')" size="sm" :to="localePath(`/app/dues/${shown.due_id}`)" data-testid="refused-payments">{{ t('invoices.one.payments.change') }}</UiButton>
        </template>
      </UiDialog>
      <UiConfirmDialog
        v-else
        v-model:open="askOpen"
        :title="asked === 'delete' ? t('invoices.one.delete.title') : t('invoices.one.cancel.title', { number: isolate(shown.number) })"
        :message="asked === 'delete' ? t('invoices.one.delete.text') : t('invoices.one.cancel.text', { name: isolate(shown.contact.name) })"
        :confirm-label="t(asked === 'delete' ? 'common.delete' : 'invoices.one.cancel.action')"
        danger
        :pending="removing.pending.value"
        :error="removing.error.value"
        @confirm="asked === 'delete' ? remove() : cancel()"
      />
    </div>
  </div>
</template>
