<script setup lang="ts">
import type { Card, CardSuggestion } from '../types/cards'

// What the bank has probably taken, as quiet lines: nothing is recorded until somebody says so, and a no is not asked again.
const props = defineProps<{ card: Card }>()
const emit = defineEmits<{ recorded: [] }>()

const { t } = useI18n()
const toasts = useToasts()
const { money } = useCardText()
const list = useCardSuggestions(props.card.account.id, () => props.card.can.record_fee)

const open = ref(false)
const chosen = shallowRef<CardSuggestion | null>(null)
let giveBack: (() => Promise<void>) | null = null
const keyOf = (one: CardSuggestion): string => `${one.kind}-${one.statement_id ?? ''}`
const place = (one: CardSuggestion) => rowPlace('data-suggestion', keyOf(one), '[data-testid="card-pay"], [data-testid="card-settings"]')

function record(suggestion: CardSuggestion): void {
  chosen.value = suggestion
  giveBack = place(suggestion)
  open.value = true
}
watch(open, (isOpen) => !isOpen && void giveBack?.())
function refuse(suggestion: CardSuggestion): void {
  const after = place(suggestion)
  list.refuse(suggestion)
  toasts.success(t('cards.suggestions.left_out'))
  void after()
}
async function onRecorded(): Promise<void> {
  open.value = false
  await list.refresh()
  emit('recorded')
  await giveBack?.()
}
async function onBehind(message: string): Promise<void> {
  toasts.push(message, 'attention')
  await onRecorded()
}
defineExpose({ refresh: list.refresh })
</script>

<template>
  <div class="contents">
    <section v-if="list.suggestions.value.length" :aria-label="t('cards.suggestions.title')" class="flex flex-col divide-y divide-line rounded-card bg-surface px-5 py-1 lg:px-[22px]" data-testid="card-suggestions">
      <div v-for="one in list.suggestions.value" :key="keyOf(one)" class="flex flex-wrap items-center gap-x-4 gap-y-1 py-2.5" :data-suggestion="keyOf(one)">
        <p class="min-w-56 flex-1 text-body text-ink">{{ t(`cards.suggestions.${one.kind}`, { amount: money(one.amount) }) }}</p>
        <div class="flex gap-2">
          <UiButton variant="secondary" size="sm" :aria-label="t('cards.suggestions.about', { action: t('cards.suggestions.record'), what: t(`cards.suggestions.names.${one.kind}`) })" data-testid="suggestion-record" @click="record(one)">{{ t('cards.suggestions.record') }}</UiButton>
          <UiButton variant="secondary" size="sm" :aria-label="t('cards.suggestions.about', { action: t('cards.suggestions.no'), what: t(`cards.suggestions.names.${one.kind}`) })" data-testid="suggestion-no" @click="refuse(one)">{{ t('cards.suggestions.no') }}</UiButton>
        </div>
      </div>
    </section>
    <CardFeeDialog v-if="chosen" v-model:open="open" :account-id="card.account.id" :suggestion="chosen" @recorded="onRecorded" @behind="onBehind" />
  </div>
</template>
