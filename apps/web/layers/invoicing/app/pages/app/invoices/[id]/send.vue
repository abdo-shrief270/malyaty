<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { InvoiceWithItems } from '../../../../types/invoicing'

// The last look before an invoice goes out: by email from here, or by the person's own hand. It takes its number then, which the
// page says before it happens. An invoice that went out already is sent again from here.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const { can } = useCapabilities()
const { user } = useSession()
const toasts = useToasts()
const { money } = useWorkText()
const { today } = useExchangeRates()
const stillHere = useStillHere()
const pdf = useInvoicePdf()

const id = String(route.params.id)
const canView = computed(() => can('invoicing.view'))
const invoice = useInvoice(id)
const settings = useInvoiceSettings()
const shown = computed(() => invoice.data.value)
const isDraft = computed(() => shown.value?.status === 'draft')
const title = computed(() => (shown.value && !isDraft.value ? t('invoices.send.again_title', { number: isolate(shown.value.number) }) : t('invoices.send.title')))
useHead({ title: () => title.value })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
const page = computed(() => localePath(`/app/invoices/${id}`))
const back = computed(() => (isDraft.value && shown.value?.can.update ? `${page.value}/edit` : page.value))

// --- the mail ---------------------------------------------------------------------------------------------------------------
const draft = reactive({ to: '', message: '', copy: true })
const filled = shallowRef({ ...draft })
const { word, isLoaded } = useSheetText(() => shown.value?.language ?? 'ar')
/** Said in the language of the invoice, about its first line. */
function usualMessage(of: InvoiceWithItems): string {
  const what = of.items[0]?.description.split('\n')[0]?.trim() ?? ''
  const name = user.value?.name.trim().split(/\s+/)[0] ?? ''
  return of.items.length === 1 && what.length <= 80 ? word('invoices.send.text', { what, name }) : word('invoices.send.text_plain', { name })
}
watch(
  [shown, isLoaded],
  ([now, loaded]) => {
    if (!now || !loaded) return
    const next = { to: now.last_sent_to ?? now.to.email ?? '', message: usualMessage(now), copy: draft.copy }
    followRecord(draft, filled.value, next)
    filled.value = next
  },
  { immediate: true },
)
const saved = ref(false)
const guard = useUnsavedGuard(() => !saved.value && !!shown.value && (draft.to !== filled.value.to || draft.message !== filled.value.message))

const form = useFormSubmit()
const sender = useOncePost({ statusSaysIt: false })
const issuer = useOncePost({ statusSaysIt: true })
const checked = ref(false)
const toProblem = computed(() => (!draft.to.trim() ? t('invoices.send.to_missing') : /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(draft.to.trim()) ? null : t('invoices.send.to_wrong')))
const toError = computed(() => (checked.value ? toProblem.value : null) ?? form.fieldError('to'))
const isUnverified = computed(() => form.errorCode.value === 'email_not_verified' || (!!user.value && !user.value.email_verified))
const isZero = computed(() => isDraft.value && !shown.value?.total.amount)
const otherError = computed(() => {
  if (form.errorCode.value === 'email_not_verified') return null
  if (form.errorCode.value === 'forbidden' && shown.value?.items.some((item) => item.milestone_id)) return t('invoices.send.no_stage')
  if (form.errorCode.value === 'rate_limited') return t('invoices.send.limit')
  const odd = Object.keys(form.fieldErrors.value).find((name) => !['to', 'message'].includes(name))
  return odd ? form.fieldError(odd) : Object.keys(form.fieldErrors.value).length ? null : form.error.value
})
const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('input'))?.focus()
}

/** Asks for the invoice after a failure: it can have gone out all the same, or somebody else sent it. */
async function look(cause: unknown, isDone: (now: InvoiceWithItems) => boolean): Promise<InvoiceWithItems | null> {
  if (!isBehind(cause) || !stillHere()) return null
  await invoice.refresh()
  return isAnswerLost(cause) && shown.value && !invoice.stale.value && isDone(shown.value) ? shown.value : null
}

const sending = ref<'email' | 'myself' | null>(null)
async function email(): Promise<void> {
  if (form.pending.value || !shown.value) return
  checked.value = true
  if (toProblem.value) return toFirstError()
  const before = shown.value.sent_count
  const to = draft.to.trim()
  sending.value = 'email'
  const { ok, value } = await form.run(async () => {
    try {
      return (await sender.post<ApiData<InvoiceWithItems>>(`/invoices/${id}/send`, { to, message: draft.message.trim() || null, copy_me: draft.copy })).data
    } catch (cause) {
      const now = await look(cause, (found) => found.sent_count > before && found.last_sent_to === to)
      if (now) return now
      throw cause
    }
  })
  sending.value = null
  if (!stillHere()) return
  if (!ok) return toFirstError()
  saved.value = true
  toasts.success(t('invoices.send.sent', { number: isolate(value.number), to: isolate(to) }))
  await navigateTo(page.value)
}

/** Makes it count, and leads to its page, where the PDF is offered. */
async function myself(): Promise<void> {
  if (form.pending.value || !shown.value) return
  if (!isDraft.value) return pdf.open(shown.value)
  sending.value = 'myself'
  const { ok } = await form.run(async () => {
    try {
      await issuer.post(`/invoices/${id}/issue`)
    } catch (cause) {
      if (!(await look(cause, (found) => found.status !== 'draft'))) throw cause
    }
  })
  sending.value = null
  if (!stillHere()) return
  if (!ok) return toFirstError()
  saved.value = true
  await navigateTo(`${page.value}?ready=1`)
}
function again(): void {
  sender.renew()
  void email()
}

async function retry(): Promise<void> {
  await Promise.all([invoice.load(), settings.load()])
  await giveFocusBack()
}
/** What it will be called, unless somebody else sends one first. */
const sheet = computed(() => {
  if (!shown.value) return null
  if (!isDraft.value) return sheetOf(shown.value)
  const issuedOn = shown.value.issued_on ?? today.value
  return { ...sheetOf(shown.value, shown.value.number ?? settings.data.value?.next_number_text ?? null), issued_on: issuedOn, due_on: shown.value.due_on ?? (settings.data.value ? usualDueDay(issuedOn, settings.data.value) : null) }
})
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView" :to="back" :label="isDraft ? t('invoices.send.back') : (shown?.number ?? t('invoices.title'))" />
    <UiPageHeader :title="title" />
    <SettingsNoAccess v-if="!canView" />
    <UiSkeleton v-else-if="invoice.pending.value" shape="form" />
    <ContactRecordError v-else-if="!shown" :error="invoice.error.value" :gone="t('invoices.gone')" @retry="retry" />
    <UiNotice v-else-if="shown.status === 'void'" data-testid="no-send">{{ t('invoices.send.is_void') }}</UiNotice>
    <UiNotice v-else-if="!shown.can.send" data-testid="no-send">{{ t(isHeldByStage(shown) ? 'invoices.send.no_stage' : 'invoices.send.no_send') }}</UiNotice>
    <div v-else class="grid items-start gap-[22px] lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)]">
      <UiCard :title="t('invoices.send.card')">
        <form ref="element" class="flex flex-col gap-[14px]" novalidate data-testid="send-form" @submit.prevent="email">
          <UiInput v-model="draft.to" type="email" name="to" autocomplete="off" inputmode="email" :label="t('invoices.send.to')" required :maxlength="254" :error="toError" class="[&_input]:text-start" />
          <InvoiceText v-model="draft.message" :label="t('invoices.send.message')" name="message" :max="1000" :rows="5" :error="form.fieldError('message')" />
          <UiSwitch v-model="draft.copy" :label="t('invoices.send.copy')" data-testid="copy-me" />
          <InvoiceVerify v-if="isUnverified" />
          <UiNotice v-if="isZero" kind="attention" data-testid="nothing-to-pay">{{ t('invoices.send.zero') }}</UiNotice>
          <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="form.pending.value" :to="`/app/invoices/${id}`" words="invoices.unsure.send" @again="again" />
          <UiNotice v-if="otherError && !sender.isLast.value" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
          <div class="flex flex-wrap gap-3">
            <UiButton type="submit" icon="send" :loading="form.pending.value && sending === 'email'" :disabled="isZero || (form.pending.value && sending !== 'email')" data-testid="send-email">{{ t('invoices.send.email') }}</UiButton>
            <UiButton variant="secondary" icon="download" :loading="(form.pending.value && sending === 'myself') || pdf.isOpening.value" :disabled="isZero || (form.pending.value && sending !== 'myself')" data-testid="send-myself" @click="myself">{{ t('invoices.send.myself') }}</UiButton>
          </div>
          <p v-if="isDraft && !isZero" class="text-caption text-muted" data-testid="what-happens">{{ t('invoices.send.what_happens', { amount: money(shown.total), name: isolate(shown.contact.name) }) }}</p>
        </form>
      </UiCard>
      <UiCard as="div" class="max-sm:p-3"><InvoiceSheet v-if="sheet" :sheet="sheet" :logo="settings.data.value?.logo?.download_url" /></UiCard>
    </div>
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
