<script setup lang="ts">
import type { Money } from '~/types/api'
import type { Due } from '../types/contacts'

// How far a due is paid: what counts, what waits to count, and what is left, each with its word and amount. The bar only
// repeats them, in three patterns. Nothing until something is paid or waits.
const props = defineProps<{ due: Due }>()

const { t } = useI18n()
const parts = computed(() =>
  (
    [
      { key: 'paid', money: props.due.settled, mark: 'bg-primary' },
      { key: 'waiting', money: props.due.waiting, mark: 'due-waiting border border-primary' },
      { key: 'left', money: leftOf(props.due), mark: 'border border-muted/70 bg-ground' },
    ] satisfies { key: string; money: Money; mark: string }[]
  ).filter(({ money }) => money.amount > 0),
)
const isShown = computed(() => props.due.status !== 'cancelled' && (props.due.settled.amount > 0 || props.due.waiting.amount > 0))
const share = (money: Money): string => `${(money.amount / props.due.amount.amount) * 100}%`
</script>

<template>
  <div v-if="isShown" class="mt-3" data-testid="due-progress">
    <div class="flex h-3 gap-0.5" aria-hidden="true">
      <span v-for="part in parts" :key="part.key" class="min-w-2 rounded-full" :class="part.mark" :style="{ flexBasis: share(part.money) }" />
    </div>
    <dl class="mt-2 flex flex-wrap gap-x-6 gap-y-2">
      <div v-for="part in parts" :key="part.key" :data-testid="`due-${part.key}`">
        <dt class="flex items-center gap-1.5 text-caption text-muted"><span class="size-3 rounded-full" :class="part.mark" aria-hidden="true" />{{ t(`dues.parts.${part.key}`) }}</dt>
        <dd class="text-row text-ink"><UiMoney v-bind="part.money" class="wrap-anywhere" /></dd>
      </div>
    </dl>
  </div>
</template>

<style scoped>
.due-waiting {
  background: repeating-linear-gradient(135deg, var(--color-primary) 0 2px, var(--color-ground) 2px 5px);
}
</style>
