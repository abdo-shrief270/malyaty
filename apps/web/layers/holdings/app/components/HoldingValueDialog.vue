<script setup lang="ts">
import type { Holding, HoldingValuation } from '../types/holdings'

// What something is worth by a new estimate (POST /holdings/{id}/valuations), today or on an earlier day. One a day: another one takes its place.
//
//   behind    what is on screen may be out of date
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ holding: Holding }>()
const emit = defineEmits<{ saved: [holding: Holding]; behind: [] }>()

const { t } = useI18n()
const { today } = useExchangeRates()
const form = useFormSubmit()
const sender = useOncePost()
const stillHere = useStillHere()
const id = useId()

const latest = computed(() => (props.holding.ended_on && props.holding.ended_on < today.value ? props.holding.ended_on : today.value))
const draft = reactive({ amount: null as number | null, day: latest.value })
const filled = ref(latest.value)
const invalid = ref(false)
const incomplete = ref(false)
const checked = ref(false)
const round = ref(0)
watch(open, (isOpen) => {
  if (!isOpen) return
  filled.value = latest.value
  Object.assign(draft, { amount: null, day: latest.value })
  invalid.value = incomplete.value = checked.value = false
  round.value += 1
  form.clear()
})
watch(() => draft.day, () => (incomplete.value = false))

const problems = computed(() => ({
  amount: invalid.value ? t('currency.money.number') : draft.amount === null ? t('worth.value.missing') : draft.amount > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null,
  day:
    incomplete.value || !isEntryDay(draft.day)
      ? t('transactions.form.missing.day')
      : draft.day > today.value
        ? t('worth.form.day_to_come')
        : props.holding.purchased_on && draft.day < props.holding.purchased_on
          ? t('worth.value.before')
          : draft.day > latest.value
            ? t('worth.value.after')
            : null,
}))
const problem = (field: keyof typeof problems.value, ...names: string[]): string | undefined => (checked.value ? problems.value[field] : null) ?? names.map((name) => form.fieldError(name)).find(Boolean)
const otherError = computed(() => (Object.keys(form.fieldErrors.value).length ? null : form.error.value))
const isDirty = computed(() => open.value && (draft.amount !== null || invalid.value || draft.day !== filled.value))
const guard = useUnsavedGuard(() => isDirty.value)

const element = useTemplateRef<HTMLFormElement>('element')
const dayField = useTemplateRef<{ read: () => boolean }>('dayField')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (wrong || isFocusLost()) (wrong ?? element.value?.querySelector<HTMLElement>('input'))?.focus()
}

async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  incomplete.value = dayField.value?.read() ?? false
  if (Object.values(problems.value).some(Boolean)) return toFirstError()
  const { ok, value } = await form.run(async () => {
    try {
      return await sender.post<{ data: HoldingValuation; meta: { holding: Holding } }>(`/holdings/${props.holding.id}/valuations`, { amount: { amount: draft.amount!, currency: props.holding.currency }, valued_on: draft.day })
    } catch (cause) {
      if (isBehind(cause) && stillHere()) emit('behind')
      throw cause
    }
  })
  if (!stillHere()) return
  if (!ok) return toFirstError()
  open.value = false
  emit('saved', value.meta.holding)
}
function saveAsNew(): void {
  sender.renew()
  void save()
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="t('worth.value.title', { name: isolate(holding.name) })" :description="t('worth.value.text')" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="value-form" @submit.prevent="save">
      <div class="grid items-start gap-4 sm:grid-cols-2">
        <MoneyInput :key="round" v-model="draft.amount" v-model:invalid="invalid" :currency="holding.currency" :label="t('worth.value.amount')" name="amount" required :error="problem('amount', 'amount', 'amount.amount', 'amount.currency')" />
        <WorthDayField ref="dayField" v-model="draft.day" :label="t('worth.value.day')" name="valued_on" :min="holding.purchased_on ?? undefined" :max="latest" required :error="problem('day', 'valued_on')" />
      </div>
      <TransactionUnsure v-if="sender.unsure.value" :unsure="sender.unsure.value" :pending="form.pending.value" :to="`/app/worth/${holding.id}`" words="worth.value.unsure" @again="saveAsNew" />
      <UiNotice v-if="otherError && !sender.isLast.value" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="value-cancel" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="value-save">{{ t('worth.value.save') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
