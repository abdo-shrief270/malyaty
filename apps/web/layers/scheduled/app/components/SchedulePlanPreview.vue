<script setup lang="ts">
import type { PlanKind, PlannedPayment, ScheduledDirection, ScheduledItem, SchedulePreview } from '../types/scheduled'

// Every payment of a loan, of instalments or of a gam'eya before it is saved, as the API worked them out: of a loan what pays it
// off and what is interest, of a gam'eya the turn.
//
//   problem   why there are no payments with these terms
//   price     what it would cost at once: what is paid above that is said
const props = defineProps<{ preview: SchedulePreview | null; problem: string | null; kind: PlanKind; way: ScheduledDirection; price: number | null; item?: ScheduledItem | null }>()

const SHOWN = 6

const { t, locale } = useI18n()
const { money, day } = usePlanText()
const plan = computed(() => props.preview?.plan ?? null)

const sums = computed(() => {
  if (!plan.value) return []
  const { total, total_interest: extra, payout, payments } = plan.value
  const isLoan = props.kind === 'loan'
  const above = props.price === null ? 0 : total.amount - extra.amount - props.price
  const turn = payments.find((one) => isTurn(one))
  return [
    { key: props.kind === 'gameya' ? 'total_gameya' : `total_${isLoan ? props.way : 'outflow'}`, text: money(total) },
    ...(extra.amount ? [{ key: isLoan ? 'interest' : 'fee', text: money(extra) }] : []),
    // A few left over from dividing are no surcharge.
    ...(above >= payments.length ? [{ key: 'above', text: money({ ...total, amount: above }) }] : []),
    ...(payout ? [{ key: 'payout', text: turn ? t('scheduled.plan.preview.payout_on', { amount: money(payout), date: day(turn.due_on) }) : money(payout) }] : []),
  ]
})
const isTurn = (one: PlannedPayment): boolean => props.kind === 'gameya' && one.direction === 'inflow'

const showsAll = ref(false)
const payments = computed(() => plan.value?.payments ?? [])
const shown = computed(() => (showsAll.value || payments.value.length <= SHOWN + 1 ? payments.value : payments.value.slice(0, SHOWN)))
/** The API shows the first 60. */
const isCut = computed(() => shown.value.length === payments.value.length && payments.value.filter((one) => !isTurn(one)).length < (props.preview?.count ?? 0))

function partsOf(one: PlannedPayment): string {
  if (!one.interest?.amount || !one.principal) return ''
  return t(props.kind === 'loan' ? 'scheduled.plan.parts.loan' : 'scheduled.plan.parts.fee', { principal: money(one.principal), interest: money(one.interest) })
}
</script>

<template>
  <UiCard :title="t('scheduled.plan.preview.title')" data-testid="plan-preview">
    <p v-if="problem" role="status" class="text-body font-semibold text-attention" data-testid="plan-problem">{{ problem }}</p>
    <p v-else-if="!plan" class="text-body text-muted" data-testid="plan-waits">{{ t('scheduled.plan.preview.empty') }}</p>
    <template v-else>
      <dl role="status" class="flex flex-col gap-1.5 border-b border-line pb-3" data-testid="plan-sums">
        <div v-for="sum in sums" :key="sum.key" class="flex flex-wrap items-baseline justify-between gap-x-4">
          <dt class="text-body text-muted">{{ t(`scheduled.plan.preview.${sum.key}`) }}</dt>
          <dd class="text-body font-semibold text-ink" :data-sum="sum.key">{{ sum.text }}</dd>
        </div>
      </dl>
      <ol class="divide-y divide-line">
        <li v-for="one in shown" :key="`${one.number} ${one.direction}`" class="flex flex-wrap items-center gap-x-4 gap-y-1 py-2.5" :data-payment="one.number">
          <span class="w-7 shrink-0 text-caption text-muted tabular-nums">{{ isTurn(one) ? '' : one.number }}</span>
          <span class="min-w-32 flex-1">
            <span class="block text-body text-ink">{{ isTurn(one) ? t('scheduled.plan.preview.turn') : formatDate(one.due_on, locale) }}</span>
            <span v-if="partsOf(one)" class="block text-caption text-muted">{{ partsOf(one) }}</span>
          </span>
          <UiMoney v-bind="one.amount" :plus="one.direction === 'inflow'" class="text-body font-semibold text-ink" />
        </li>
      </ol>
      <UiButton v-if="payments.length > shown.length || (showsAll && payments.length > SHOWN + 1)" variant="secondary" size="sm" class="mt-3" :aria-expanded="showsAll" data-testid="plan-all" @click="showsAll = !showsAll">{{ t(showsAll ? 'scheduled.plan.preview.fewer' : 'scheduled.plan.preview.all') }}</UiButton>
      <p v-if="preview?.last_on && isCut" class="mt-3 text-caption text-muted">{{ t('scheduled.plan.preview.until', { count: preview.count, date: formatDate(preview.last_on, locale) }) }}</p>
    </template>
  </UiCard>
</template>
