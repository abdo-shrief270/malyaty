<script setup lang="ts">
import type { CardRewardInput, CardRewardKind } from '../types/cards'

// Writes down cashback or points a card gave.
//
//   unsure   no answer came back: the list is asked for again, so that somebody can look
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ accountId: string; currency: string; kind: CardRewardKind }>()
const emit = defineEmits<{ added: []; unsure: [] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { today } = useExchangeRates()
const form = useFormSubmit()
const stillHere = useStillHere()
const id = useId()

/** The most the API takes. */
const MOST = 999_999_999_999_999
const fresh = () => ({ amount: null as number | null, points: '', day: today.value, note: '' })
const draft = reactive(fresh())
const filled = shallowRef(fresh())
const amountInvalid = ref(false)
const dayIncomplete = ref(false)
const checked = ref(false)
const unsure = ref(false)
watch(open, (isOpen) => {
  if (!isOpen) return
  filled.value = fresh()
  Object.assign(draft, filled.value)
  amountInvalid.value = dayIncomplete.value = checked.value = unsure.value = false
  form.clear()
})
watch(() => draft.day, () => (dayIncomplete.value = false))

const points = computed(() => {
  const digits = westernDigits(draft.points).replace(/[\s,٬]/g, '')
  return /^\d{1,15}$/.test(digits) ? Number(digits) : null
})
const value = computed(() => (props.kind === 'points' ? points.value : draft.amount))
const problems = computed(() => ({
  value:
    props.kind === 'points'
      ? value.value ? null : t('cards.rewards.missing_points')
      : amountInvalid.value ? t('currency.money.number') : value.value === null ? t('transactions.form.missing.amount') : value.value <= 0 ? t('transactions.form.missing.zero') : value.value > MOST ? t('currency.money.large') : null,
  day: dayIncomplete.value || !isEntryDay(draft.day) ? t('transactions.form.missing.day') : draft.day > today.value ? t('cards.not_ahead') : null,
}))
const problem = (field: keyof typeof problems.value, name: string): string | undefined => (checked.value ? problems.value[field] : null) ?? form.fieldError(name)
const otherError = computed(() => {
  const names = Object.keys(form.fieldErrors.value)
  const odd = names.find((name) => !/^(value|earned_on|note)$/.test(name))
  return odd ? form.fieldError(odd) : names.length ? null : form.error.value
})
const isDirty = computed(() => open.value && (amountInvalid.value || Object.keys(changedFields({ ...draft }, filled.value)).length > 0))
const guard = useUnsavedGuard(() => isDirty.value)

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
}
async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  dayIncomplete.value = element.value?.querySelector<HTMLInputElement>('[name="earned_on"]')?.validity?.badInput ?? false
  if (Object.values(problems.value).some(Boolean)) return toFirstError()
  unsure.value = false
  const input: CardRewardInput = { kind: props.kind, value: value.value!, earned_on: draft.day, note: draft.note.trim() || null }
  const { ok } = await form.run(async () => {
    try {
      await api.post(`/accounts/${props.accountId}/rewards`, input)
    } catch (cause) {
      unsure.value = isAnswerLost(cause)
      throw cause
    }
  })
  if (!stillHere()) return
  if (ok) return emit('added')
  if (unsure.value) emit('unsure')
  return toFirstError()
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="t(`cards.rewards.add_title.${kind}`)" :description="t('cards.rewards.text')" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="reward-form" @submit.prevent="save">
      <UiInput v-if="kind === 'points'" v-model="draft.points" :label="t('cards.rewards.how_many')" name="value" inputmode="numeric" required autocomplete="off" :error="problem('value', 'value')" />
      <MoneyInput v-else v-model="draft.amount" v-model:invalid="amountInvalid" :currency="currency" :label="t('cards.rewards.how_much')" name="value" required :error="problem('value', 'value')" />
      <CardDayField v-model="draft.day" :label="t('transactions.form.day')" name="earned_on" :max="today" :error="problem('day', 'earned_on')" />
      <UiInput v-model="draft.note" :label="t('cards.rewards.note')" name="note" autocomplete="off" :maxlength="200" :error="form.fieldError('note')" />
      <UiNotice v-if="unsure" kind="attention" data-testid="reward-unsure">{{ t('cards.rewards.unsure') }}</UiNotice>
      <UiNotice v-else-if="otherError" kind="danger" data-testid="reward-error">{{ otherError }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="cancel" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="reward-save">{{ t('common.save') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
