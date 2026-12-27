<script setup lang="ts">
import type { MoneyProblem } from '../utils/money-input'

// A field for an amount of money. The value is an integer in minor units of `currency` (125050 is EGP 1,250.50), or
// null while the field is empty or holds no amount in that currency; then `invalid` is true and the field says why.
//
//   <MoneyInput v-model="amount" v-model:invalid="amountInvalid" :currency="account.currency"
//               :label="t('transactions.amount')" required :error="form.fieldError('amount')" />
//
//   currency   its decimals decide what can be typed. When it changes, the number on screen stays and is read again:
//              "12.50" goes from 1250 (EGP) to 12500 (KWD), and is refused in JPY
//   negative   takes a minus sign as well (an opening balance)
//   label, name, hint, error, required, disabled, hideLabel   as on <UiInput>
//
// Reads Western, Arabic and Persian digits, both decimal signs and thousands (readNumber()). Leaving the field shows
// the amount as it was understood. An empty required field is the form's to refuse: `amount === null`.
// When a form opens for another record, give it a new `:key`.
const model = defineModel<number | null>({ default: null })
const outOfOrder = defineModel<boolean>('invalid', { default: false })

const props = withDefaults(
  defineProps<{
    currency: string
    label: string
    name?: string
    hint?: string
    error?: string | null
    required?: boolean
    disabled?: boolean
    hideLabel?: boolean
    negative?: boolean
  }>(),
  { name: undefined, hint: undefined, error: undefined, required: false, disabled: false, hideLabel: false, negative: false },
)

const { t, locale } = useI18n()
const currencies = useCurrencies()

const exponent = computed(() => currencies.exponentOf(props.currency))
const focused = ref(false)

const typing = (amount: number | null): string => (amount === null ? '' : fromMinorUnits(amount, exponent.value))
function atRest(amount: number | null): string {
  if (amount === null) return ''
  const { sign, number } = moneyParts(amount, props.currency, 'en', { exponent: exponent.value })
  return sign + number
}

const text = ref(atRest(model.value))

const typed = computed(() => readNumber(text.value))
const reading = computed<{ amount: number | null; problem: MoneyProblem | null }>(() => {
  if (!text.value.trim()) return { amount: null, problem: null }
  if (!typed.value) return { amount: null, problem: 'number' }
  if (typed.value.negative && !props.negative) return { amount: null, problem: 'negative' }
  const amount = toMinorUnits(typed.value, exponent.value)
  return typeof amount === 'number' ? { amount, problem: null } : { amount: null, problem: amount }
})

watch([model, reading], ([amount, now], [before]) => {
  // Set from outside: a record that was loaded, a form that was emptied. The text follows, and is read again.
  if (amount !== before && amount !== now.amount) {
    text.value = focused.value ? typing(amount) : atRest(amount)
    return
  }
  model.value = now.amount
  outOfOrder.value = now.problem !== null
})

/** Where a place in `before` is in `after`, which has the same digits without the commas. */
function placeIn(after: string, before: string, at: number | null): number {
  return at === null || at >= before.length ? after.length : Math.min(after.length, before.slice(0, at).replaceAll(',', '').length)
}

let pressed = false
let waiting = false
async function onFocus(event: FocusEvent): Promise<void> {
  // Back from another window: the field is as it was left.
  if (focused.value) return
  focused.value = waiting = true
  // Not within the event: select() on a field without the focus gives it the focus first and selects then, and loses
  // the selection when the text changes in between. Programs that fill in forms do that. And a press puts the caret
  // where the pointer is right after the event, in the digits as somebody saw them.
  await (pressed ? new Promise((resolve) => setTimeout(resolve)) : nextTick())
  pressed = false
  takeCommasOut(event.target as HTMLInputElement)
}
// Taking a digit out of "1,250" would leave "1,20", which is another number. The selection is kept: the Tab key has
// selected the whole amount, and a new text would drop that, so that 5000 typed over 4,950 became 49505000.
function takeCommasOut(input: HTMLInputElement): void {
  if (!waiting) return
  waiting = false
  if (reading.value.amount === null) return
  const [before, after] = [input.value, typing(reading.value.amount)]
  if (before === after) return
  const [from, to] = [placeIn(after, before, input.selectionStart), placeIn(after, before, input.selectionEnd)]
  input.value = text.value = after
  input.setSelectionRange(from, to)
}

function onBlur(event: FocusEvent): void {
  // On the way to the button below the field: it stays, and so does what was typed.
  if (event.relatedTarget instanceof Node && field.value?.contains(event.relatedTarget)) return
  // To another window: the field has the focus again when somebody comes back, with what is selected in it.
  if (event.target === document.activeElement) return
  focused.value = waiting = false
  if (reading.value.amount !== null) text.value = atRest(reading.value.amount)
}

const problem = computed(() => {
  const found = reading.value.problem
  // "-" and "." are the start of a number; whoever is typing knows.
  if (!found || (found === 'number' && focused.value)) return null
  const currency = currencyInText(props.currency, locale.value)
  if (found === 'decimals') return exponent.value ? t('currency.money.decimals', { currency, count: exponent.value }) : t('currency.money.no_decimals', { currency })
  return t(`currency.money.${found}`)
})
// A comma can mean two things; the person sees which one it was before leaving the field.
const readsAs = computed(() => (focused.value && typed.value?.comma && reading.value.amount !== null ? moneyParts(reading.value.amount, props.currency, locale.value, { exponent: exponent.value }) : null))

// Unless "12,505" is a decimal number for whoever types it, on a keypad that has no point. Only a currency with three
// decimals can mean that.
const other = computed(() => (readsAs.value && exponent.value === 3 ? (typed.value?.asDecimal ?? null) : null))
const field = useTemplateRef<HTMLElement>('field')
function readOtherWay(): void {
  if (other.value) text.value = other.value
  field.value?.querySelector('input')?.focus()
}

const currencyFirst = computed(() => !locale.value.startsWith('ar'))
const placeholder = computed(() => (exponent.value ? `0.${'0'.repeat(exponent.value)}` : '0'))
</script>

<template>
  <div ref="field" @focusout="onBlur">
    <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="hint" :error="problem ?? error" :required="required" :hide-label="hideLabel">
      <!-- The currency is a second label, so it is read out with the name of the field. -->
      <div
        class="flex min-h-12 items-stretch overflow-hidden rounded-button border has-[input:focus-visible]:outline-2 has-[input:focus-visible]:outline-offset-2 has-[input:focus-visible]:outline-primary"
        :class="[invalid ? 'border-danger' : 'border-muted/70', disabled ? 'bg-surface' : 'bg-ground', currencyFirst ? '' : 'flex-row-reverse']"
      >
        <label :for="id" class="flex shrink-0 items-center text-caption text-muted" :class="currencyFirst ? 'ps-4' : 'pe-4'" data-testid="money-currency"><bdi>{{ currencyLabel(currency, locale) }}</bdi></label>
        <input
          :id="id"
          v-model="text"
          type="text"
          :inputmode="negative ? 'text' : 'decimal'"
          dir="ltr"
          autocomplete="off"
          spellcheck="false"
          :name="name"
          :required="required"
          :disabled="disabled"
          :placeholder="placeholder"
          :aria-describedby="describedBy"
          :aria-invalid="invalid || undefined"
          class="w-full min-w-0 flex-1 bg-transparent px-3 text-body tabular-nums text-ink outline-none disabled:text-muted rtl:text-end"
          data-testid="money-input"
          @mousedown="pressed = !focused"
          @focus="onFocus"
          @keydown="takeCommasOut($event.target as HTMLInputElement)"
        >
      </div>
    </UiField>
    <p role="status" class="text-caption text-muted" :class="readsAs ? 'mt-1.5' : ''" data-testid="money-reads-as">
      <template v-if="readsAs">{{ t('currency.money.reads_as') }} <bdi v-if="readsAs.currencyFirst">{{ readsAs.currency }}</bdi> <bdi class="ltr-run">{{ readsAs.sign }}{{ readsAs.number }}</bdi> <bdi v-if="!readsAs.currencyFirst">{{ readsAs.currency }}</bdi></template>
    </p>
    <!-- The press must not take the focus out of the field: the button would be gone before it is clicked. -->
    <button v-if="other" type="button" class="min-h-11 text-caption font-semibold text-primary" data-testid="money-read-other" @mousedown.prevent @click="readOtherWay">
      {{ t('currency.money.read_other') }} <bdi class="ltr-run">{{ other }}</bdi>
    </button>
  </div>
</template>
