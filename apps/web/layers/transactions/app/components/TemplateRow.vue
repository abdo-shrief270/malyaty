<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Transaction, TransactionTemplate } from '../types/transactions'

// One template: what it records, and one tap to do it. The amount is asked first when it has none; what else is missing
// or gone by now is asked in the form. Each row sends for itself, so that a second attempt after a lost answer is the
// same one.
//
//   changed, removed   what became of it
//   behind             something may have changed without us hearing of it
const props = defineProps<{ template: TransactionTemplate }>()
const emit = defineEmits<{ changed: [template: TransactionTemplate]; removed: [id: string]; behind: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const accounts = useAccounts()
const { current } = useWorkspaces()
const toasts = useToasts()
const recorded = useRecorded()
const stillHere = useStillHere()

const payload = computed(() => props.template.payload)
const path = computed(() => `/templates/${props.template.id}`)
const accountOf = (id?: string | null) => accounts.find(id)
const account = computed(() => accountOf(payload.value.account_id ?? payload.value.from_account_id))
const facts = computed(() => {
  const { type, to_account_id: to, description } = payload.value
  return [
    // "Moved to Savings" says what it is as well.
    ...(accountOf(to) ? [] : [t(`transactions.types.${type}`)]),
    ...(description && description !== props.template.name ? [isolate(description)] : []),
    ...(account.value ? [isolate(account.value.name)] : []),
    ...(accountOf(to) ? [t('transactions.row.to', { name: isolate(accountOf(to)!.name) })] : []),
    t(props.template.is_shared ? 'transactions.templates.shared' : 'transactions.templates.own'),
  ]
})

// --- using it ---------------------------------------------------------------------------------------------------------
const sender = useOncePost()
const using = useFormSubmit()
/** Just recorded: a second tap of the same finger is no second expense. */
const isDone = ref(false)
let timer: number | undefined
onBeforeUnmount(() => window.clearTimeout(timer))

const askOpen = ref(false)
const amount = ref<number | null>(null)
const amountInvalid = ref(false)
const checked = ref(false)
const amountProblem = computed(() => {
  if (!checked.value || amountInvalid.value) return undefined
  if (amount.value === null) return t('transactions.form.missing.amount')
  if (amount.value <= 0) return t('transactions.form.missing.zero')
  return amount.value > MAX_ENTRY_AMOUNT ? t('currency.money.large') : undefined
})
const currency = computed(() => account.value?.currency ?? current.value?.base_currency ?? 'EGP')
const inForm = computed(() => localePath({ path: '/app/transactions/new', query: { template: props.template.id } }))

/** Only the amount is missing: it is asked here. Anything else takes the form. */
function use(): void {
  const { type, amount: known, received, account_id: own, from_account_id: from, to_account_id: to, lines } = payload.value
  const isComplete = type === 'transfer' ? !!from && !!to : !!own
  const isPlain = type === 'transfer' ? accountOf(from)?.currency === accountOf(to)?.currency : (lines?.length ?? 0) < 2
  if (isComplete && known && (type !== 'transfer' || received || accountOf(from)?.currency === accountOf(to)?.currency)) return void record()
  if (!isComplete || !isPlain || !account.value) return void navigateTo(inForm.value)
  amount.value = null
  amountInvalid.value = checked.value = false
  using.clear()
  askOpen.value = true
}

function withAmount(): void {
  checked.value = true
  if (!amountInvalid.value && !amountProblem.value) void record({ amount: { amount: amount.value, currency: currency.value } })
}

let sent: object | undefined
async function record(body?: object): Promise<void> {
  if (isDone.value) return
  sent = body
  const { ok, value } = await using.run(() => sender.post<ApiData<Transaction>>(`${path.value}/use`, body))
  if (ok || sender.isLast.value) recorded.balancesChanged()
  if (!stillHere()) return
  if (!ok) {
    // What is known now stands on the page, not in the dialog.
    if (sender.isLast.value) askOpen.value = false
    return
  }
  askOpen.value = false
  isDone.value = true
  timer = window.setTimeout(() => (isDone.value = false), 2_000)
  recorded.tell(value.data, 'posted')
}
/** Somebody looked, and it is not in the list. */
function asNew(): void {
  sender.renew()
  void record(sent)
}

// --- changing it ------------------------------------------------------------------------------------------------------
const changing = useFormSubmit()
async function setFavourite(): Promise<void> {
  const wanted = !props.template.is_favorite
  const { ok, value } = await changing.run(async () => {
    try {
      return (await api.patch<ApiData<TransactionTemplate>>(path.value, { is_favorite: wanted })).data
    } catch (cause) {
      if (isBehind(cause)) emit('behind')
      throw cause
    }
  })
  if (ok && stillHere()) emit('changed', value)
}

const removeOpen = ref(false)
const removing = useFormSubmit()
async function remove(): Promise<void> {
  const { id } = props.template
  const { ok } = await removing.run(async () => {
    try {
      await api.delete(path.value)
    } catch (cause) {
      // Somebody else deleted it: that is what was wanted.
      if (isGone(cause)) return
      if (isBehind(cause)) emit('behind')
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  const giveFocusBack = rowPlace('data-template-id', id, '[data-testid="add-template"]')
  removeOpen.value = false
  toasts.success(t('transactions.templates.removed'))
  emit('removed', id)
  await giveFocusBack()
}
</script>

<template>
  <li class="py-3" :data-template-id="template.id">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
      <span class="inline-flex size-11 shrink-0 items-center justify-center rounded-full bg-ground text-muted" aria-hidden="true"><UiIcon :name="transactionIcons[payload.type]" :size="22" /></span>
      <div class="min-w-32 flex-1">
        <p class="text-row wrap-anywhere text-ink"><bdi>{{ template.name }}</bdi></p>
        <p class="text-caption wrap-anywhere text-muted">
          <span v-for="(fact, index) in facts" :key="index">{{ index ? ' · ' : '' }}{{ fact }}</span>
        </p>
      </div>
      <p class="text-end text-amount text-ink" data-testid="template-amount">
        <UiMoney v-if="payload.amount" v-bind="payload.amount" class="wrap-anywhere" />
        <span v-else class="text-caption font-normal text-muted">{{ t('transactions.templates.no_amount') }}</span>
      </p>
      <UiButton v-if="can('transactions.create')" size="sm" variant="soft" class="min-w-24 max-sm:ms-15" :icon="isDone ? 'check' : undefined" :loading="using.pending.value" :aria-disabled="isDone || undefined" :aria-label="t('transactions.templates.use_named', { name: template.name })" data-testid="template-use" @click="use">{{ t(isDone ? 'transactions.templates.used' : 'transactions.templates.use') }}</UiButton>
    </div>
    <div v-if="template.can.update || template.can.delete || template.is_favorite" class="flex flex-wrap items-center gap-x-4 ps-15">
      <button
        v-if="template.can.update"
        type="button"
        class="inline-flex min-h-11 items-center gap-1.5 text-caption font-semibold"
        :class="template.is_favorite ? 'text-primary-strong' : 'text-muted hover:text-ink'"
        :aria-pressed="template.is_favorite"
        :disabled="changing.pending.value"
        :aria-label="t('transactions.templates.favourite_named', { name: template.name })"
        data-testid="template-favourite"
        @click="setFavourite"
      >
        <UiIcon name="star" :size="18" :class="{ 'fill-current': template.is_favorite }" />{{ t('transactions.templates.favourite') }}
      </button>
      <span v-else-if="template.is_favorite" class="inline-flex min-h-11 items-center gap-1.5 text-caption font-semibold text-primary-strong"><UiIcon name="star" :size="18" class="fill-current" />{{ t('transactions.templates.favourite') }}</span>
      <NuxtLink v-if="template.can.update" :to="localePath(`/app/transactions/templates/${template.id}`)" class="inline-flex min-h-11 items-center text-caption font-semibold text-primary hover:text-primary-strong" :aria-label="t('transactions.templates.edit_named', { name: template.name })" data-testid="template-edit">{{ t('common.edit') }}</NuxtLink>
      <button v-if="template.can.delete" type="button" class="inline-flex min-h-11 items-center text-caption font-semibold text-primary hover:text-primary-strong" :aria-label="t('transactions.templates.remove_named', { name: template.name })" data-testid="template-delete" @click="removing.clear(), (removeOpen = true)">{{ t('common.delete') }}</button>
    </div>

    <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="using.pending.value" class="mt-2 bg-ground" @again="asNew" />
    <UiNotice v-if="using.error.value && !askOpen && !sender.isLast.value" kind="danger" class="mt-2 bg-ground" data-testid="template-refused">
      {{ Object.values(using.fieldErrors.value)[0]?.[0] ?? using.error.value }}
      <template #action><UiButton variant="secondary" size="sm" :to="inForm" data-testid="template-in-form">{{ t('transactions.templates.in_form') }}</UiButton></template>
    </UiNotice>
    <UiNotice v-if="changing.error.value" kind="danger" class="mt-2 bg-ground" data-testid="template-error">{{ changing.error.value }}</UiNotice>

    <UiDialog v-model:open="askOpen" :title="template.name" :description="t('transactions.templates.ask_amount')" :locked="using.pending.value" data-testid="template-amount-dialog">
      <form :id="`use-${template.id}`" class="flex flex-col gap-4" novalidate @submit.prevent="withAmount">
        <MoneyInput v-if="askOpen" v-model="amount" v-model:invalid="amountInvalid" :currency="currency" :label="t('transactions.form.amount')" name="template_amount" required :error="amountProblem ?? using.fieldError('amount') ?? using.fieldError('amount.amount')" />
        <UiNotice v-if="using.error.value" kind="danger">{{ Object.values(using.fieldErrors.value)[0]?.[0] ?? using.error.value }}</UiNotice>
      </form>
      <template #actions>
        <UiButton variant="secondary" size="sm" :disabled="using.pending.value" @click="askOpen = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" :form="`use-${template.id}`" size="sm" :loading="using.pending.value" data-testid="template-record">{{ t('transactions.templates.use') }}</UiButton>
      </template>
    </UiDialog>
    <UiConfirmDialog v-model:open="removeOpen" :title="t('transactions.templates.remove_title', { name: isolate(template.name) })" :message="t('transactions.templates.remove_text')" :confirm-label="t('common.delete')" danger :pending="removing.pending.value" :error="removing.error.value" @confirm="remove" />
  </li>
</template>
