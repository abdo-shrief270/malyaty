<script setup lang="ts">
import type { ApiData, Money } from '~/types/api'
import type { Envelope, EnvelopeInput, EnvelopeMonth } from '../types/budgets'

// Adds money to one envelope, and shows what is still to share out while it is typed.
//
//   reload   gets the newest month into `envelope` and `left`: asked for when a change got no answer or was refused
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ month: string; envelope: Envelope; left: Money; reload: () => Promise<void> }>()
const emit = defineEmits<{ saved: [month: EnvelopeMonth | null] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { money, positive } = useBudgetText()
const form = useFormSubmit()
const stillHere = useStillHere()
const id = useId()

const amount = ref<number | null>(null)
const invalid = ref(false)
const checked = ref(false)
const unsure = ref(false)
const opened = ref(0)
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    amount.value = null
    invalid.value = checked.value = unsure.value = false
    form.clear()
    opened.value += 1
  },
  { immediate: true },
)

const problem = computed(() => {
  if (invalid.value) return t('currency.money.number')
  if (amount.value === null) return t('transactions.form.missing.amount')
  if (amount.value <= 0) return t('transactions.form.missing.zero')
  return sumUnits(amount.value, props.envelope.amount.amount) > MAX_ENTRY_AMOUNT ? t('currency.money.large') : null
})
const shownProblem = computed(() => (checked.value ? problem.value : null) ?? ['envelopes.0.amount', 'envelopes.0.amount.amount'].map((name) => form.fieldError(name)).find(Boolean))
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !name.startsWith('envelopes.0.amount'))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})
const after = computed<Money>(() => ({ ...props.left, amount: sumUnits(props.left.amount, -(amount.value ?? 0)) }))

const isDirty = computed(() => open.value && (invalid.value || amount.value !== null))
const guard = useUnsavedGuard(() => isDirty.value)

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  element.value?.querySelector<HTMLElement>('input')?.focus()
}

async function send(): Promise<EnvelopeMonth | null> {
  // What goes in is the whole amount of the month, so sending it twice adds it once.
  const wanted: Money = { ...props.envelope.amount, amount: sumUnits(props.envelope.amount.amount, amount.value!) }
  const envelopes: EnvelopeInput[] = [{ category_id: props.envelope.category.id, amount: wanted }]
  try {
    return (await api.put<ApiData<EnvelopeMonth>>('/envelopes', { envelopes }, { query: { month: props.month } })).data
  } catch (cause) {
    if (isBehind(cause) && stillHere()) {
      await props.reload()
      await nextTick()
      // It was saved after all.
      if (isAnswerLost(cause) && props.envelope.amount.amount === wanted.amount) return null
    }
    unsure.value = isAnswerLost(cause)
    throw cause
  }
}

async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  if (problem.value) return toFirstError()
  unsure.value = false
  const { ok, value } = await form.run(send)
  if (!stillHere()) return
  if (!ok) return toFirstError()
  open.value = false
  emit('saved', value)
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="t('budgets.envelopes.add_to', { name: isolate(envelope.category.name) })" :description="t('budgets.envelopes.in_it', { amount: money(envelope.amount), month: budgetMonthName(month, $i18n.locale) })" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" :key="opened" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="envelope-form" @submit.prevent="save">
      <MoneyInput v-model="amount" v-model:invalid="invalid" :currency="left.currency" :label="t('budgets.envelopes.how_much')" name="amount" required :error="shownProblem" />
      <p role="status" class="text-body" :class="after.amount < 0 ? 'text-attention' : 'text-muted'" data-testid="envelope-after">
        {{ after.amount < 0 ? t('budgets.envelopes.more_than_there', { amount: money(positive(after)) }) : t('budgets.envelopes.then_left', { amount: money(after) }) }}
      </p>
      <UiNotice v-if="unsure" kind="attention" data-testid="envelope-unsure">{{ t('budgets.unsure') }}</UiNotice>
      <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="envelope-save">{{ t('budgets.envelopes.add') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
