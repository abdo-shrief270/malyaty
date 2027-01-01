<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Metal, MetalPrice } from '../types/holdings'

// The price of a gram of gold or silver today: the world price, or one's own, which counts for the whole workspace
// (PUT /metal-prices/override). The days before keep theirs.
//
//   metal, karat   what it opens with
const open = defineModel<boolean>('open', { default: false })
const props = withDefaults(defineProps<{ metal?: Metal; karat?: number }>(), { metal: 'gold', karat: 21 })
const emit = defineEmits<{ saved: [price: MetalPrice] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const toasts = useToasts()
const stillHere = useStillHere()
const { current: workspace } = useWorkspaces()
const { capabilities } = useCapabilities()
const { today } = useExchangeRates()
const { money, day } = useHoldingText()
const isAlone = useIsAlone()
const prices = useMetalPrices()
const form = useFormSubmit()
const id = useId()

const base = computed(() => workspace.value?.base_currency ?? capabilities.value?.workspace.base_currency ?? 'EGP')
const choices = [...GOLD_KARATS.map((karat) => ({ metal: 'gold' as Metal, karat: karat as number })), { metal: 'silver' as Metal, karat: 24 }]
const chosen = ref({ metal: props.metal, karat: props.karat })
const amount = ref<number | null>(null)
const invalid = ref(false)
const checked = ref(false)
const unsure = ref(false)
const round = ref(0)
watch(open, (isOpen) => {
  if (!isOpen) return
  chosen.value = { metal: props.metal, karat: props.karat }
  amount.value = null
  invalid.value = checked.value = unsure.value = false
  round.value += 1
  form.clear()
  void prices.refresh()
})
const known = computed(() => prices.of(chosen.value.metal, chosen.value.karat))
const isOwnOfToday = computed(() => known.value?.source === 'own' && known.value.price_on === today.value)
const sentence = computed(() => {
  const price = known.value
  if (!price?.price_per_gram || !price.price_on) return t('worth.price.unknown')
  return t(`worth.price.${price.source === 'own' ? 'own' : 'feed'}`, { price: money(price.price_per_gram), date: day(price.price_on) })
})
const nameOf = (choice: { metal: Metal; karat: number }): string => (choice.metal === 'silver' ? t('worth.price.silver') : t('worth.price.gold', { karat: choice.karat }))

// What is stored per gram still has to be an amount once it is multiplied with grams.
const LARGEST = Math.floor(MAX_ENTRY_AMOUNT / 1000)
const problem = computed(() => {
  if (invalid.value) return t('currency.money.number')
  if (amount.value === null) return t('worth.price.missing')
  return amount.value <= 0 ? t('transactions.form.missing.zero') : amount.value > LARGEST ? t('currency.money.large') : null
})
const fieldError = computed(() => (checked.value ? problem.value : null) ?? ['price_per_gram', 'price_per_gram.amount', 'price_per_gram.currency'].map((name) => form.fieldError(name)).find(Boolean))

const isDirty = computed(() => open.value && (amount.value !== null || invalid.value))
const guard = useUnsavedGuard(() => isDirty.value)
const element = useTemplateRef<HTMLFormElement>('element')

async function send(price: number | null): Promise<void> {
  if (form.pending.value) return
  unsure.value = false
  const asked = { ...chosen.value, price_on: today.value, price_per_gram: price === null ? null : { amount: price, currency: base.value } }
  const { ok, value } = await form.run(async () => {
    try {
      return (await api.put<ApiData<MetalPrice>>('/metal-prices/override', asked)).data
    } catch (cause) {
      // The same again does no harm: there is one price for a day.
      unsure.value = isAnswerLost(cause)
      throw cause
    }
  })
  if (!stillHere()) return
  if (!ok) {
    if (unsure.value) void prices.refresh()
    await nextTick()
    return void element.value?.querySelector<HTMLElement>('input')?.focus()
  }
  open.value = false
  toasts.success(t(price === null ? 'worth.price.taken_away' : 'worth.price.saved'))
  emit('saved', value)
}
async function save(): Promise<void> {
  checked.value = true
  if (problem.value) {
    await nextTick()
    return void element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
  }
  await send(amount.value)
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="t('worth.price.title')" :description="t('worth.price.text')" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="open" :id="id" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="price-form" @submit.prevent="save">
      <div role="group" :aria-label="t('worth.price.which')" class="flex flex-wrap gap-2">
        <CategoryFilterChip v-for="choice in choices" :key="`${choice.metal}${choice.karat}`" :label="nameOf(choice)" :pressed="chosen.metal === choice.metal && chosen.karat === choice.karat" :data-price-of="`${choice.metal}-${choice.karat}`" @click="chosen = choice" />
      </div>
      <p role="status" class="text-body text-ink" data-testid="price-known">{{ prices.pending.value ? t('states.loading') : prices.error.value ? t('states.error') : sentence }}</p>
      <MoneyInput :key="round" v-model="amount" v-model:invalid="invalid" :currency="base" :label="t('worth.price.own_label')" :hint="t(isAlone ? 'worth.price.own_hint' : 'worth.price.own_hint_all')" name="price" required :error="fieldError" />
      <UiButton v-if="isOwnOfToday" variant="link" class="self-start" :disabled="form.pending.value" data-testid="price-take-away" @click="send(null)">{{ t('worth.price.take_away') }}</UiButton>
      <UiNotice v-if="unsure" kind="attention" data-testid="price-unsure">{{ t('worth.price.unsure') }}</UiNotice>
      <UiNotice v-else-if="form.error.value && !fieldError" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>
    </form>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="price-cancel" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="price-save">{{ t('common.save') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
