<script setup lang="ts">
import type { RatesOfDay } from '../types/currency'

// The workspace's own rate for one day, typed in the direction people say it ("1 USD = 89,500 LBP") or the other one,
// with both shown while typing. `currency` is the foreign one; null lets the person choose it.
//
//   <ExchangeRateFormDialog v-model:open="open" :day="day" currency="LBP" @saved="(code) => ..." />
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ day: RatesOfDay; currency: string | null }>()
const emit = defineEmits<{ saved: [code: string] }>()

const { t, locale } = useI18n()
const rates = useExchangeRates()
const currencies = useCurrencies()
const toasts = useToasts()
const form = useFormSubmit()
const formId = useId()

const code = ref<string | null>(null)
/** The currency one unit of which is priced: the foreign one or the workspace's. */
const unit = ref('')
const text = ref('')
/** What the field was filled with; still the same means nothing was changed. */
const filled = ref('')
/** Somebody pressed Save or left the field: say what is wrong with it. */
const checked = ref(false)
// The fields start afresh each time the form opens.
const opened = ref(0)

const row = computed(() => props.day.rates.find((rate) => rate.base === code.value) ?? null)
const sides = computed(() => (row.value ? rateSides(row.value) : null))
const other = computed(() => (unit.value === code.value ? props.day.base : (code.value ?? '')))
const sideOf = (of: string) => sides.value?.find((side) => side.unit === of) ?? null

/** The workspace's own rate is there to be changed; the daily one is not the person's words. */
function fill(): void {
  filled.value = row.value?.source === 'override' ? (sideOf(unit.value)?.rate ?? '') : ''
  text.value = filled.value
  checked.value = false
  form.clear()
}

function start(): void {
  unit.value = sides.value?.[0].unit ?? code.value ?? ''
  fill()
}

watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    code.value = props.currency
    opened.value += 1
    start()
  },
  { immediate: true },
)
watch(code, start)

/** An answer can get lost after the rate was saved: then it is what was typed. */
const isSaved = computed(() => row.value?.source === 'override' && sideOf(unit.value)?.rate === text.value.trim())
const isDirty = computed(() => open.value && text.value.trim() !== filled.value && !isSaved.value)
const guard = useUnsavedGuard(() => isDirty.value)

function turnRound(): void {
  const untouched = text.value === filled.value
  unit.value = other.value
  // What was typed stays: often it is the direction that was wrong.
  if (untouched) fill()
  form.clear()
}

const typed = computed(() => readRate(text.value))
const preview = computed(() => {
  const { rate } = typed.value
  if (!rate) return null
  return [
    { unit: unit.value, currency: other.value, number: formatDecimal(rate, 'all') },
    { unit: other.value, currency: unit.value, number: formatDecimal(invertExact(rate)) },
  ] as const
})
const far = computed(() => {
  const known = sideOf(unit.value)
  return !!known && !!typed.value.rate && farApart(typed.value.rate, known.rate)
})

const problem = computed(() => {
  if (!text.value.trim()) return checked.value ? t('currency.form.problems.empty') : null
  const found = typed.value.problem
  // "." and "0.0" are the start of a number; whoever is typing knows.
  return found && (checked.value || found === 'decimals' || found === 'large') ? t(`currency.form.problems.${found}`) : null
})
const rateError = computed(() => problem.value ?? form.fieldError('rate'))
const currencyError = computed(() => (checked.value && !code.value ? t('currency.form.problems.currency') : (form.fieldError('base') ?? form.fieldError('quote'))))
const hasFieldError = computed(() => !!(form.fieldError('rate') || (!props.currency && currencyError.value)))

async function save(): Promise<void> {
  checked.value = true
  const { rate } = typed.value
  const foreign = code.value
  if (!foreign || !rate) return
  if (filled.value && text.value === filled.value) {
    open.value = false
    return
  }
  const { ok } = await form.run(() => rates.setOwn({ on: props.day.on, base: unit.value, quote: other.value, rate }))
  if (!ok) return
  open.value = false
  toasts.success(t('currency.own.saved', { name: currencies.nameOf(foreign), date: formatDate(props.day.on, locale.value) }))
  emit('saved', foreign)
}

const label = (currency: string): string => currencyInText(currency, locale.value)
const title = computed(() => (props.currency ? t('currency.form.title_of', { name: currencies.nameOf(props.currency) }) : t('currency.form.title')))
</script>

<template>
  <GuardedDialog v-model:open="open" :title="title" :description="t('currency.form.text', { date: formatDate(day.on, locale) })" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form :id="formId" :key="opened" class="flex flex-col gap-4" novalidate data-testid="rate-form" @submit.prevent="save">
      <UiNotice v-if="form.error.value && !hasFieldError" kind="danger" data-testid="rate-form-error">{{ form.fieldError('on') ?? form.fieldError('base') ?? form.fieldError('quote') ?? form.error.value }}</UiNotice>
      <CurrencyPicker v-if="!currency" v-model="code" :label="t('currency.form.currency')" name="currency" required :exclude="[day.base]" :error="currencyError" />
      <template v-if="code && unit">
        <p v-if="sides && row" class="text-body text-muted" data-testid="rate-now">
          {{ t(row.source === 'override' ? 'currency.form.now_own' : 'currency.form.now') }} <ExchangeRateText v-bind="sides[0]" />
        </p>
        <UiField v-slot="{ id, describedBy, invalid }" :label="t('currency.form.rate', { unit: label(unit), currency: label(other) })" :error="rateError" required>
          <div
            class="flex min-h-11 items-stretch rounded-field border bg-ground has-[input:focus-visible]:outline-2 has-[input:focus-visible]:outline-offset-2 has-[input:focus-visible]:outline-primary"
            :class="invalid ? 'border-danger' : 'border-muted/70'"
          >
            <span aria-hidden="true" class="shrink-0 self-center ps-4 text-body text-muted"><bdi>1</bdi> <bdi>{{ currencyLabel(unit, locale) }}</bdi> =</span>
            <input
              :id="id"
              v-model="text"
              type="text"
              name="rate"
              inputmode="decimal"
              dir="ltr"
              autocomplete="off"
              spellcheck="false"
              required
              :aria-describedby="describedBy"
              :aria-invalid="invalid || undefined"
              class="w-full min-w-0 flex-1 bg-transparent px-2 text-body font-semibold tabular-nums text-ink outline-none rtl:text-end"
              data-testid="rate-input"
              @input="form.clear()"
              @blur="checked = !!text.trim()"
            >
            <span aria-hidden="true" class="shrink-0 self-center pe-4 text-body text-muted"><bdi>{{ currencyLabel(other, locale) }}</bdi></span>
          </div>
        </UiField>
        <UiButton variant="link" icon="arrow-left-right" class="self-start" data-testid="rate-turn" @click="turnRound">{{ t('currency.form.turn', { unit: label(other), currency: label(unit) }) }}</UiButton>
        <div role="status" data-testid="rate-preview">
          <div v-if="preview" class="flex flex-col gap-0.5 rounded-tile bg-surface p-4">
            <p class="text-row text-ink"><ExchangeRateText v-bind="preview[0]" /></p>
            <p class="text-body text-muted"><ExchangeRateText v-bind="preview[1]" /></p>
            <p v-if="far" class="mt-1" data-testid="rate-far"><UiStatus kind="attention">{{ t('currency.form.far') }}</UiStatus></p>
          </div>
        </div>
      </template>
    </form>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="rate-cancel" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" :form="formId" size="sm" :loading="form.pending.value" data-testid="rate-save">{{ t('common.save') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
