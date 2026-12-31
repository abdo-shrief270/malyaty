<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { InvoiceSettings, InvoiceSettingsInput, SheetData } from '../../../types/invoicing'

// What is on every invoice, and what a new one starts with (GET and PATCH /invoice-settings, PUT and DELETE its logo), with an
// example beside it. Changing takes `can.update` of the answer. The logo is saved at once, everything else with the button.
const { t } = useI18n()
const api = useWorkspaceApi()
const { can, capabilities } = useCapabilities()
const { current: workspace } = useWorkspaces()
const { today } = useExchangeRates()
const { putLogo } = useFileCalls()
const senderOf = useInvoiceSender()
const toasts = useToasts()
const stillHere = useStillHere()
const describe = useApiErrorMessage()
const form = useFormSubmit()

useHead({ title: () => t('invoices.details.title') })

const canView = computed(() => can('invoicing.view'))
const settings = useInvoiceSettings()
const shown = computed(() => settings.data.value)
const isLocked = computed(() => !shown.value?.can.update)

// --- the form -----------------------------------------------------------------------------------------------------------------
const fieldsOf = (now: InvoiceSettings | null) => ({
  name: now?.business_name ?? '',
  tagline: now?.tagline ?? '',
  address: now?.address ?? '',
  pay: now?.payment_details ?? '',
  next: now?.next_number_text ?? '',
  days: String(now?.due_days ?? ''),
  language: now?.default_language ?? 'ar',
  note: now?.default_notes ?? '',
})
const draft = reactive(fieldsOf(null))
const filled = shallowRef(fieldsOf(null))
watch(shown, (now) => {
  if (!now) return
  const next = fieldsOf(now)
  followRecord(draft, filled.value, next)
  filled.value = next
})
const changes = () => changedFields({ ...draft }, filled.value)
const isDirty = computed(() => !!shown.value && !isLocked.value && Object.keys(changes()).length > 0)
const guard = useUnsavedGuard(() => isDirty.value)

const checked = ref(false)
const next = computed(() => readNextNumber(draft.next))
const days = computed(() => {
  const text = westernDigits(draft.days).trim()
  return /^\d{1,3}$/.test(text) && Number(text) <= 365 ? Number(text) : null
})
const problems = computed(() => ({ next: next.value ? null : t('invoices.details.next_wrong'), days: days.value === null ? t('invoices.details.days_wrong') : null }))
const problem = (field: 'next' | 'days', ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const shownNames = ['business_name', 'tagline', 'address', 'payment_details', 'default_notes', 'default_language', 'due_days', 'prefix', 'next_number', 'digits']
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !shownNames.includes(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})
const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('[type="submit"]'))?.focus()
}

/** Only what is different; the number goes in its three parts together. */
function input(): Partial<InvoiceSettingsInput> {
  const changed = changes()
  const text = (value: string): string | null => value.trim() || null
  return {
    ...('name' in changed ? { business_name: text(draft.name) } : {}),
    ...('tagline' in changed ? { tagline: text(draft.tagline) } : {}),
    ...('address' in changed ? { address: text(draft.address) } : {}),
    ...('pay' in changed ? { payment_details: text(draft.pay) } : {}),
    ...('note' in changed ? { default_notes: text(draft.note) } : {}),
    ...('language' in changed ? { default_language: draft.language } : {}),
    ...('days' in changed ? { due_days: days.value! } : {}),
    ...('next' in changed ? next.value! : {}),
  }
}
const unsure = ref(false)
async function save(): Promise<void> {
  if (form.pending.value || isLocked.value) return
  checked.value = true
  unsure.value = false
  if (Object.values(problems.value).some(Boolean)) return toFirstError()
  const { ok, value } = await form.run(async () => {
    const body = input()
    if (!Object.keys(body).length) return shown.value!
    try {
      return (await api.patch<ApiData<InvoiceSettings>>('/invoice-settings', body)).data
    } catch (cause) {
      if (isBehind(cause) && stillHere()) {
        await settings.refresh()
        await nextTick()
        // It was saved after all.
        if (isAnswerLost(cause) && !settings.stale.value && !Object.keys(changes()).length) return shown.value!
      }
      unsure.value = isAnswerLost(cause)
      throw cause
    }
  })
  if (!stillHere()) return
  if (!ok) return toFirstError()
  // What was typed is what is saved, however it was written.
  Object.assign(draft, fieldsOf(value))
  filled.value = fieldsOf(value)
  settings.set(value)
  checked.value = false
  toasts.success(t('common.saved'))
}

// --- the logo -------------------------------------------------------------------------------------------------------------------
const file = useTemplateRef<HTMLInputElement>('file')
const logoError = ref<string | null>(null)
const logoPending = ref(false)
async function changeLogo(action: () => Promise<void>, done: string): Promise<void> {
  logoPending.value = true
  logoError.value = null
  try {
    await action()
    if (stillHere()) toasts.success(t(done))
  } catch (cause) {
    if (!stillHere()) return
    logoError.value = isApiError(cause) && cause.fields.file?.[0] ? cause.fields.file[0] : describe(cause)
    // Nobody knows which logo is there now.
    if (isBehind(cause)) await settings.refresh()
  } finally {
    logoPending.value = false
  }
  await keepFocus('[data-testid="logo-change"]')
}
function chosen(): void {
  const picked = file.value?.files?.[0]
  if (file.value) file.value.value = ''
  if (!picked) return
  if (!['image/png', 'image/jpeg'].includes(picked.type) || picked.size > 1024 * 1024) {
    logoError.value = t('invoices.details.logo_wrong')
    return
  }
  void changeLogo(async () => {
    const now = await putLogo(picked)
    if (stillHere()) settings.set(now)
  }, 'invoices.details.logo_saved')
}
const removeLogo = (): void =>
  void changeLogo(async () => {
    await api.delete('/invoice-settings/logo')
    if (stillHere() && shown.value) settings.set({ ...shown.value, logo: null })
  }, 'invoices.details.logo_removed')

// --- the example --------------------------------------------------------------------------------------------------------------------
const { word } = useSheetText(() => draft.language)
const from = computed(() => senderOf({ business_name: draft.name, tagline: draft.tagline, address: draft.address, payment_details: draft.pay }))
const sheet = computed<SheetData>(() => {
  const amount = 1000 * 10 ** currencyExponent(workspace.value?.base_currency ?? 'EGP')
  return {
    number: draft.next.trim() || null,
    status: 'sent',
    language: draft.language,
    currency: workspace.value?.base_currency ?? capabilities.value?.workspace.base_currency ?? 'EGP',
    issued_on: today.value,
    due_on: addDays(today.value, days.value ?? 0),
    from: from.value,
    to: { name: word('invoices.details.example.client'), email: null, phone: null },
    items: [{ description: word('invoices.details.example.line'), quantity: '1', unit: amount, amount }],
    subtotal: amount,
    discount: 0,
    total: amount,
    paid: 0,
    notes: draft.note,
  }
})
const languages = computed(() => (['ar', 'en'] as const).map((value) => ({ value, label: t(`invoices.languages.${value}`) })))
</script>

<template>
  <SettingsNoAccess v-if="!canView" />
  <UiCard v-else-if="settings.pending.value || !shown" :title="t('invoices.details.title')">
    <UiAsync :pending="settings.pending.value" :error="settings.error.value" skeleton="form" @retry="settings.load()" />
  </UiCard>
  <div v-else class="grid items-start gap-[22px] xl:grid-cols-[minmax(0,6fr)_minmax(0,5fr)]" data-testid="invoice-details">
    <form ref="element" class="flex min-w-0 flex-col gap-[22px]" novalidate autocomplete="off" data-testid="details-form" @submit.prevent="save">
      <UiNotice v-if="isLocked" data-testid="read-only">{{ t('invoices.details.read_only') }}</UiNotice>
      <UiCard :title="t('invoices.details.from')">
        <div class="flex flex-col gap-[14px]">
          <div class="flex flex-wrap items-center gap-[14px]" role="group" :aria-label="t('invoices.details.logo')">
            <InvoiceLogo large :name="from.name" :src="shown.logo?.download_url" />
            <template v-if="!isLocked">
              <UiButton variant="secondary" icon="image" :loading="logoPending" data-testid="logo-change" @click="file?.click()">{{ t('invoices.details.change_logo') }}</UiButton>
              <UiButton v-if="shown.logo" variant="link" :disabled="logoPending" data-testid="logo-remove" @click="removeLogo">{{ t('invoices.details.remove_logo') }}</UiButton>
              <input ref="file" type="file" accept="image/png,image/jpeg" class="hidden" tabindex="-1" aria-hidden="true" data-testid="logo-file" @change="chosen">
            </template>
          </div>
          <UiNotice v-if="logoError" kind="danger" data-testid="logo-error">{{ logoError }}</UiNotice>
          <p v-else-if="!isLocked" class="text-caption text-muted">{{ t('invoices.details.logo_hint') }}</p>
          <div class="grid items-start gap-[14px] sm:grid-cols-2">
            <UiInput v-model="draft.name" :label="t('invoices.details.name')" name="business_name" autocomplete="off" :placeholder="workspace?.name" :maxlength="100" :readonly="isLocked" :error="form.fieldError('business_name')" />
            <UiInput v-model="draft.tagline" :label="t('invoices.details.tagline')" name="tagline" autocomplete="off" :maxlength="150" :readonly="isLocked" :error="form.fieldError('tagline')" />
          </div>
          <InvoiceText v-model="draft.address" :label="t('invoices.details.address')" name="address" :max="500" :rows="2" :readonly="isLocked" :error="form.fieldError('address')" />
          <InvoiceText v-model="draft.pay" :label="t('invoices.details.pay')" name="payment_details" :max="1000" :readonly="isLocked" :error="form.fieldError('payment_details')" />
        </div>
      </UiCard>
      <UiCard :title="t('invoices.details.starts')">
        <div class="flex flex-col gap-[14px]">
          <div class="grid items-start gap-[14px] sm:grid-cols-3">
            <UiInput v-model="draft.next" :label="t('invoices.details.next')" name="next_number" autocomplete="off" :maxlength="29" :readonly="isLocked" class="[&_input]:[direction:ltr] rtl:[&_input]:text-end" :error="problem('next', 'next_number', 'prefix', 'digits')" />
            <UiInput v-model="draft.days" :label="t('invoices.details.days')" name="due_days" inputmode="numeric" autocomplete="off" :maxlength="3" :readonly="isLocked" :error="problem('days', 'due_days')" />
            <UiSelect v-model="draft.language as string" :label="t('invoices.details.language')" :options="languages" name="default_language" :disabled="isLocked" :error="form.fieldError('default_language')" />
          </div>
          <InvoiceText v-model="draft.note" :label="t('invoices.details.note')" name="default_notes" :max="1000" :rows="1" :readonly="isLocked" :error="form.fieldError('default_notes')" />
        </div>
      </UiCard>
      <UiNotice v-if="unsure" kind="attention" data-testid="details-unsure">{{ t('transactions.unsure.change') }}</UiNotice>
      <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
      <div v-if="!isLocked"><UiButton type="submit" :loading="form.pending.value" data-testid="details-save">{{ t('common.save') }}</UiButton></div>
    </form>
    <UiCard as="aside" :title="t('invoices.details.looks')" class="xl:sticky xl:top-6"><InvoiceSheet :sheet="sheet" :logo="shown.logo?.download_url" /></UiCard>
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
