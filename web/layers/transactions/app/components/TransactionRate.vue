<script setup lang="ts">
import type { TypedRate } from '../types/transactions'

// What one unit of a foreign currency costs in the workspace's: the rate of the day, or the one somebody types, either
// way round. The value is what was typed, as typed; null lets the API look the rate up. Give it a :key per currency.
//
//   saved    the rate the record has: shown while nothing else is asked for
//   needed   the API knows no rate for that day: it has to be typed
const model = defineModel<TypedRate | null>({ required: true })
const invalid = defineModel<boolean>('invalid', { default: false })
const props = withDefaults(defineProps<{ currency: string; base: string; day: string; saved?: string | null; needed?: boolean; checked?: boolean; error?: string }>(), { saved: null, needed: false, checked: false, error: undefined })

const { t, locale } = useI18n()
const fx = useExchangeRate(
  () => props.currency,
  () => props.base,
  () => props.day,
)
const known = computed(() => {
  if (props.saved) return rateSides({ base: props.currency, quote: props.base, rate: props.saved, derived: false, source: 'feed' })
  return fx.rate.value ? rateSides(fx.rate.value) : null
})
const isNeeded = computed(() => props.needed || (!props.saved && fx.status.value === 'missing'))

const typing = ref(!!model.value)
/** The currency one unit of which is priced. */
const unit = ref(model.value?.per ?? props.currency)
const text = ref(model.value?.rate ?? '')
const left = ref(false)
const isOpen = computed(() => typing.value || isNeeded.value)
const other = computed(() => (unit.value === props.currency ? props.base : props.currency))

const typed = computed(() => readRate(text.value))
const isEmpty = computed(() => !text.value.trim())
watch(
  [isOpen, typed, unit, isEmpty, isNeeded],
  () => {
    const rate = isOpen.value ? typed.value.rate : null
    if (rate !== model.value?.rate || unit.value !== model.value?.per) model.value = rate ? { rate, per: unit.value } : null
    // Left empty, it is the rate of the day, where there is one.
    invalid.value = isOpen.value && !rate && (!isEmpty.value || isNeeded.value)
  },
  { immediate: true },
)

const problem = computed(() => {
  if (isEmpty.value) return isNeeded.value && props.checked ? t('currency.form.problems.empty') : null
  const found = typed.value.problem
  return found && (left.value || props.checked || found === 'decimals' || found === 'large') ? t(`currency.form.problems.${found}`) : null
})
const turned = computed(() => (typed.value.rate ? { unit: other.value, currency: unit.value, number: formatDecimal(invertExact(typed.value.rate)) } : null))
const far = computed(() => {
  const side = known.value?.find((item) => item.unit === unit.value)
  return !!side && !!typed.value.rate && farApart(typed.value.rate, side.rate)
})

const root = useTemplateRef<HTMLElement>('root')
const focus = async (selector: string): Promise<void> => {
  await nextTick()
  root.value?.querySelector<HTMLElement>(selector)?.focus()
}
function type(): void {
  unit.value = known.value?.[0].unit ?? props.currency
  text.value = ''
  left.value = false
  typing.value = true
  void focus('input')
}
function ofDay(): void {
  typing.value = false
  text.value = ''
  void focus('[data-testid="rate-type"]')
}
const label = (code: string): string => currencyInText(code, locale.value)
</script>

<template>
  <div ref="root" class="rounded-tile bg-surface p-4" data-testid="entry-rate">
    <template v-if="!isOpen">
      <p v-if="known" class="text-body text-ink">
        <span class="text-muted">{{ t(saved ? 'transactions.rate.saved' : 'transactions.rate.of_day') }}</span> <ExchangeRateText v-bind="known[0]" />
        <span v-if="!saved && fx.isOlder.value" class="block text-caption text-muted">{{ t('transactions.rate.older', { date: formatDate(fx.rate.value?.rate_on, locale) }) }}</span>
      </p>
      <p v-else-if="fx.status.value === 'loading'" role="status" class="text-body text-muted">{{ t('states.loading') }}</p>
      <p v-else class="text-body text-muted" data-testid="rate-later">{{ t('transactions.rate.later') }}</p>
      <div class="flex flex-wrap gap-x-4">
        <UiButton v-if="fx.status.value === 'error' && !saved" variant="link" data-testid="rate-retry" @click="fx.retry()">{{ t('states.retry') }}</UiButton>
        <UiButton variant="link" data-testid="rate-type" @click="type">{{ t('transactions.rate.type') }}</UiButton>
      </div>
    </template>
    <template v-else>
      <p v-if="isNeeded" class="mb-2 text-body text-ink" data-testid="rate-needed">{{ t('transactions.rate.needed') }}</p>
      <UiField v-slot="{ id, describedBy, invalid: isWrong }" :label="t('currency.form.rate', { unit: label(unit), currency: label(other) })" :error="problem ?? error" :required="isNeeded">
        <div
          class="flex min-h-12 items-stretch rounded-button border bg-ground has-[input:focus-visible]:outline-2 has-[input:focus-visible]:outline-offset-2 has-[input:focus-visible]:outline-primary"
          :class="isWrong ? 'border-danger' : 'border-muted/70'"
        >
          <span aria-hidden="true" class="shrink-0 self-center ps-4 text-body text-muted"><bdi>1</bdi> <bdi>{{ currencyLabel(unit, locale) }}</bdi> =</span>
          <input
            :id="id"
            v-model="text"
            type="text"
            name="fx_rate"
            inputmode="decimal"
            dir="ltr"
            autocomplete="off"
            spellcheck="false"
            :aria-describedby="describedBy"
            :aria-invalid="isWrong || undefined"
            class="w-full min-w-0 flex-1 bg-transparent px-2 text-body font-semibold tabular-nums text-ink outline-none rtl:text-end"
            data-testid="rate-input"
            @focus="left = false"
            @blur="left = true"
          >
          <span aria-hidden="true" class="shrink-0 self-center pe-4 text-body text-muted"><bdi>{{ currencyLabel(other, locale) }}</bdi></span>
        </div>
      </UiField>
      <p role="status" class="mt-1.5 text-caption text-muted" data-testid="rate-turned">
        <ExchangeRateText v-if="turned" v-bind="turned" />
        <UiStatus v-if="far" kind="attention" class="block">{{ t('currency.form.far') }}</UiStatus>
      </p>
      <div class="flex flex-wrap gap-x-4">
        <UiButton variant="link" icon="arrow-left-right" data-testid="rate-turn" @click="unit = other">{{ t('currency.form.turn', { unit: label(other), currency: label(unit) }) }}</UiButton>
        <UiButton v-if="!isNeeded" variant="link" data-testid="rate-of-day" @click="ofDay">{{ t('transactions.rate.use_day') }}</UiButton>
      </div>
    </template>
  </div>
</template>
