<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { AssetLog, AssetLogFields, CostCenter, NewAssetLog } from '../types/cost-centers'

// Writes down fuel, the odometer or both, with the money that was paid for it; or corrects such an entry (`log`), whose money is
// changed where all expenses are.
//
//   costCenter   the car it is for; without it somebody chooses one of `choices`
//   fullBefore   how the tank was left the last time: most people fill it always or never
//   reload       gets the newest version into `log`: asked for when a change got no answer or was refused
//   behind       a new one got no answer, or was refused for what somebody changed meanwhile
const open = defineModel<boolean>('open', { default: false })
const props = withDefaults(defineProps<{ costCenter?: CostCenter | null; choices?: CostCenter[]; log?: AssetLog | null; fullBefore?: boolean; reload?: () => Promise<void> }>(), {
  costCenter: null,
  choices: () => [],
  log: null,
  fullBefore: true,
  reload: undefined,
})
const emit = defineEmits<{ saved: [costCenter: CostCenter]; remove: []; behind: [] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can, capabilities } = useCapabilities()
const { today } = useExchangeRates()
const toasts = useToasts()
const accounts = useAccounts()
const lastAccount = useLastAccount()
const form = useFormSubmit()
const sender = useOncePost()
const stillHere = useStillHere()
const { money, number, km, logTitle, odometerProblem } = useAssetText()
const id = useId()
/** What was paid is recorded with a new entry, never with a correction. */
const mayPay = computed(() => !props.log && can('transactions.create') && can('accounts.view'))

const fieldsOf = (log: AssetLog | null) => ({
  costCenter: props.costCenter?.id ?? (props.choices.length === 1 ? props.choices[0]!.id : ''),
  litres: log?.fuel_liters ? formatDecimal(log.fuel_liters, 'all') : '',
  odometer: log && log.odometer !== null ? number(log.odometer) : '',
  isFull: log?.fuel_liters ? log.is_full_tank : props.fullBefore,
  day: log?.logged_on ?? today.value,
  note: log?.note ?? '',
  amount: null as number | null,
  account: null as string | null,
  category: null as string | null,
})
type Fields = ReturnType<typeof fieldsOf>
const draft = reactive<Fields>(fieldsOf(null))
const filled = shallowRef<Fields>(fieldsOf(null))
const amountInvalid = ref(false)
const dayIncomplete = ref(false)
const checked = ref(false)
const isMoreOpen = ref(false)
const isUnsure = ref(false)
/** Why the odometer does not fit, as long as nothing about it changed. */
const misfit = ref<string | null>(null)
const opened = ref(0)
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    filled.value = fieldsOf(props.log)
    Object.assign(draft, filled.value)
    amountInvalid.value = dayIncomplete.value = checked.value = isUnsure.value = false
    isMoreOpen.value = !!props.log
    misfit.value = null
    form.clear()
    opened.value += 1
    if (mayPay.value) void accounts.load()
  },
  { immediate: true },
)
watch(
  () => props.log,
  (log) => {
    if (!log || !open.value) return
    const now = fieldsOf(log)
    followRecord(draft, filled.value, now)
    filled.value = now
  },
)
watch([() => draft.odometer, () => draft.day], () => (misfit.value = null))
watch(() => draft.day, () => (dayIncomplete.value = false))

const chosen = computed(() => props.costCenter ?? props.choices.find((one) => one.id === draft.costCenter) ?? null)
const options = computed(() => props.choices.map((one) => ({ value: one.id, label: one.name })))

// --- what was paid ----------------------------------------------------------------------------------------------------------
// The account somebody recorded in last, as soon as there is a list. Not over a choice made meanwhile.
watch(
  () => open.value && mayPay.value && accounts.active.value.length > 0,
  (isThere) => {
    if (isThere && !draft.account) draft.account = filled.value.account = lastAccount.first()
  },
  { immediate: true },
)
const currency = computed(() => accounts.find(draft.account)?.currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')
const paid = computed(() => (mayPay.value && draft.amount ? { amount: draft.amount, currency: currency.value } : null))

// --- what is typed ----------------------------------------------------------------------------------------------------------
const litres = computed(() => (draft.litres.trim() ? readFuelLitres(draft.litres) : null))
const odometer = computed(() => (draft.odometer.trim() ? readWholeNumber(draft.odometer, 0, MAX_ODOMETER) : null))
/** How far it went since the last time, or that the number is lower than it was. */
const distance = computed(() => {
  const last = chosen.value?.odometer
  if (props.log || !last || odometer.value === null || draft.day < last.logged_on) return undefined
  return odometer.value >= last.value ? t('cost_centers.log.since', { distance: km(odometer.value - last.value) }) : t('cost_centers.log.was_more', { distance: km(last.value) })
})

const problems = computed(() => ({
  costCenter: chosen.value ? null : t('cost_centers.log.missing.cost_center'),
  litres: draft.litres.trim() ? (litres.value ? null : t('cost_centers.log.missing.litres')) : draft.odometer.trim() ? null : t('cost_centers.log.missing.both'),
  odometer: draft.odometer.trim() && odometer.value === null ? t('cost_centers.log.missing.odometer') : null,
  amount: amountInvalid.value ? t('currency.money.number') : draft.amount === null ? null : draft.amount <= 0 ? t('transactions.form.missing.zero') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null,
  account: paid.value && !draft.account ? t('transactions.form.missing.account') : null,
  day: dayIncomplete.value || !isEntryDay(draft.day) ? t('transactions.form.missing.day') : draft.day > today.value ? t('cost_centers.log.missing.day_to_come') : null,
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !/^(fuel_liters|is_full_tank|odometer|amount(\..+)?|account_id|category_id|logged_on|note)$/.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})
watch(
  () => problem('day', 'logged_on', 'category_id', 'note'),
  (wrong) => wrong && (isMoreOpen.value = true),
)

const isDirty = computed(() => open.value && (amountInvalid.value || Object.keys(changedFields({ ...draft }, filled.value)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('input, select'))?.focus()
}

// --- saving -----------------------------------------------------------------------------------------------------------------
const input = (): AssetLogFields => ({ logged_on: draft.day, odometer: odometer.value, fuel_liters: litres.value, is_full_tank: litres.value !== null && draft.isFull, note: draft.note.trim() || null })
const newInput = (): NewAssetLog => ({ ...input(), ...(paid.value ? { amount: paid.value, account_id: draft.account!, ...(draft.category ? { category_id: draft.category } : {}) } : {}) })
const changes = (log: AssetLog): Partial<AssetLogFields> =>
  changedFields(input(), { logged_on: log.logged_on, odometer: log.odometer, fuel_liters: log.fuel_liters && trimZeros(log.fuel_liters), is_full_tank: log.is_full_tank, note: log.note })

async function change(log: AssetLog): Promise<AssetLog> {
  if (!Object.keys(changes(log)).length) return log
  try {
    return (await api.patch<ApiData<AssetLog>>(`/cost-centers/${chosen.value!.id}/logs/${log.id}`, changes(log))).data
  } catch (cause) {
    if (isBehind(cause) && stillHere()) {
      await props.reload?.()
      await nextTick()
      // It was saved after all.
      if (isAnswerLost(cause) && props.log && !Object.keys(changes(props.log)).length) return props.log
    }
    isUnsure.value = isAnswerLost(cause)
    throw cause
  }
}

async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  isUnsure.value = false
  dayIncomplete.value = element.value?.querySelector<HTMLInputElement>('[name="day"]')?.validity?.badInput ?? false
  if (Object.values(problems.value).some(Boolean)) return toFirstError()
  const { log } = props
  const one = chosen.value!
  const [typed, account] = [odometer.value, paid.value && draft.account]
  const { ok, value } = await form.run(async () => {
    try {
      return await (log ? change(log) : sender.post<ApiData<AssetLog>>(`/cost-centers/${one.id}/logs`, newInput()).then(({ data }) => data))
    } catch (cause) {
      misfit.value = odometerProblem(cause, typed)
      if (!log && isBehind(cause) && stillHere()) emit('behind')
      throw cause
    }
  })
  // Also after a lost answer, and when somebody left meanwhile: the money may have moved.
  if (account && (ok || sender.isLast.value)) void accounts.balancesChanged()
  if (!stillHere()) return
  if (!ok) return toFirstError()
  if (account) lastAccount.remember(account)
  open.value = false
  if (!log && value.expense?.status === 'pending') toasts.push(t('transactions.done.approval'), 'attention')
  else toasts.success(t(log ? 'common.saved' : 'cost_centers.log.done'))
  emit('saved', one)
}
/** Somebody looked, and it is not there. */
function saveAsNew(): void {
  sender.renew()
  void save()
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="log ? t('cost_centers.log.edit_title', { what: logTitle(log) }) : t('cost_centers.log.title')" :description="chosen?.name" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" :key="opened" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="log-form" @submit.prevent="save">
      <UiSelect v-if="!costCenter" v-model="draft.costCenter" name="cost_center" :label="t('cost_centers.log.for')" :options="options" :placeholder="t('cost_centers.picker.choose')" required :error="problem('costCenter')" />
      <div class="grid grid-cols-2 items-start gap-4">
        <UiInput v-model="draft.litres" name="litres" inputmode="decimal" autocomplete="off" :maxlength="20" :label="t('cost_centers.log.litres')" :error="problem('litres', 'fuel_liters')" />
        <MoneyInput v-if="mayPay" v-model="draft.amount" v-model:invalid="amountInvalid" :currency="currency" :label="t('cost_centers.log.paid')" name="amount" :error="problem('amount', 'amount', 'amount.amount', 'amount.currency')" />
        <UiInput v-model="draft.odometer" name="odometer" inputmode="numeric" autocomplete="off" :maxlength="20" :label="t('cost_centers.log.odometer')" :hint="distance" :error="misfit ?? problem('odometer', 'odometer')" />
        <AccountPicker v-if="mayPay" v-model="draft.account" :label="t('cost_centers.log.from')" :error="problem('account', 'account_id')" />
      </div>
      <UiSwitch v-model="draft.isFull" class="w-full flex-row-reverse justify-between" :label="t('cost_centers.log.full')" data-testid="full-tank" />
      <p v-if="log?.expense" class="text-body text-muted" data-testid="log-expense">
        {{ t(isPartOfExpense(log) ? 'cost_centers.log.expense_part' : 'cost_centers.log.expense', { amount: money(log.expense.amount), total: money(log.expense.total) }) }}
        <NuxtLink v-if="can('transactions.view')" :to="localePath(`/app/transactions/${log.expense.transaction_id}`)" class="touch-area font-semibold text-primary hover:underline">{{ t('cost_centers.log.expense_link') }}</NuxtLink>
      </p>
      <div>
        <UiButton v-if="!log" variant="link" :aria-expanded="isMoreOpen" :aria-controls="`${id}-more`" data-testid="log-more" @click="isMoreOpen = !isMoreOpen">
          {{ t(mayPay ? 'cost_centers.log.more' : 'cost_centers.log.more_plain') }}
          <UiIcon name="chevron-down" :size="20" :class="{ 'rotate-180': isMoreOpen }" />
        </UiButton>
        <div v-show="isMoreOpen" :id="`${id}-more`" class="flex flex-col gap-4" :class="{ 'mt-3': !log }">
          <UiField v-slot="{ id: field, describedBy, invalid }" :label="t('cost_centers.log.day')" required :error="problem('day', 'logged_on')">
            <input
              :id="field"
              v-model="draft.day"
              type="date"
              name="day"
              :min="FIRST_ENTRY_DAY"
              :max="today"
              aria-required="true"
              :aria-describedby="describedBy"
              :aria-invalid="invalid || undefined"
              class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
              :class="invalid ? 'border-danger' : 'border-muted/70'"
            >
          </UiField>
          <CategoryPicker v-if="mayPay && can('categories.view')" v-model="draft.category" kind="expense" :create="false" :label="t('transactions.form.category')" :hint="t('cost_centers.log.category_hint')" :error="form.fieldError('category_id')" />
          <UiInput v-model="draft.note" name="note" autocomplete="off" :maxlength="200" :label="t('cost_centers.log.note')" :hint="t('cost_centers.log.note_hint')" :error="form.fieldError('note')" />
        </div>
      </div>
      <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="form.pending.value" :to="chosen ? `/app/assets/${chosen.id}/logs` : '/app/assets'" words="cost_centers.log.unsure" @again="saveAsNew" />
      <UiNotice v-if="isUnsure" kind="attention" data-testid="log-unsure">{{ t('transactions.unsure.change') }}</UiNotice>
      <UiNotice v-else-if="otherError && !sender.isLast.value" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton v-if="log?.can.delete" variant="secondary" size="sm" icon="trash" class="me-auto" :disabled="form.pending.value" data-testid="log-delete" @click="emit('remove')">{{ t('common.delete') }}</UiButton>
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" @click="close">{{ t(log ? 'common.cancel' : 'cost_centers.not_now') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="log-save">{{ paid ? t('cost_centers.log.record', { amount: money(paid) }) : t('common.save') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
