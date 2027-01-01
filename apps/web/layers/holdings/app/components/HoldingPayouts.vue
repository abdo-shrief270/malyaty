<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Holding } from '../types/holdings'

// What a certificate or a deposit pays, when and into which account, and whether it stands among what is to come. When it does not, one
// sentence says why and one button does something about it.
//
//   reload    gets the newest version into `holding`: asked for when the plan got no answer or was refused
const props = defineProps<{ holding: Holding; reload: () => Promise<void> }>()
const emit = defineEmits<{ saved: [holding: Holding] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const stillHere = useStillHere()
const toasts = useToasts()
const { day, money, isOver } = useHoldingText()
const { today } = useExchangeRates()
const planning = useFormSubmit()

const payout = computed(() => props.holding.payout)
const mayPlan = computed(() => props.holding.can.update && can('scheduled.create') && can('transactions.create'))
const isEnded = computed(() => payout.value?.status === 'ended' || isOver(props.holding))
/** So far ahead nothing is planned. */
const YEARS_AHEAD = 10
/** What is missing to plan it, the first thing first. With all of it there, it is private and its account is not any more. */
const missing = computed(() => {
  const now = payout.value
  if (!now?.amount) return 'amount'
  if (!now.next_on) return 'day'
  if (!now.account) return 'account'
  return now.next_on > addHoldingMonths(today.value, YEARS_AHEAD * 12) ? 'far' : 'shared'
})
const sentence = computed(() => {
  const now = payout.value
  if (isEnded.value) return t('worth.payout.ended')
  if (!now) return t('worth.payout.nothing')
  if (now.status === 'incomplete') return t(`worth.payout.incomplete.${missing.value}`)
  if (now.status === 'module_off') return t(can('entitlements.manage') ? 'worth.payout.module_off' : 'worth.payout.module_off_ask')
  return now.status === 'planned' ? t('worth.payout.planned') : t(mayPlan.value ? 'worth.payout.not_planned' : 'worth.payout.not_planned_viewer')
})

async function plan(): Promise<void> {
  const { ok, value } = await planning.run(async () => {
    try {
      return (await api.patch<ApiData<Holding>>(`/holdings/${props.holding.id}`, { plan_payouts: true })).data
    } catch (cause) {
      if (isBehind(cause) && stillHere()) {
        await props.reload()
        await nextTick()
        if (isAnswerLost(cause) && payout.value?.status === 'planned') return props.holding
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  emit('saved', value)
  if (value.payout?.status === 'planned') toasts.success(t('worth.payout.done'))
  await keepFocusOn('[data-testid="to-plan"]', '[data-testid="holding-edit"]')
}
</script>

<template>
  <UiCard :title="t('worth.payout.title')" data-testid="payouts">
    <dl v-if="payout" class="mb-4 flex flex-col gap-2 text-body">
      <div class="flex flex-wrap justify-between gap-x-4">
        <dt class="text-muted">{{ t(`worth.frequencies.${payout.frequency}`) }}</dt>
        <dd class="text-ink">{{ payout.amount ? money(payout.amount) : t('worth.payout.unknown') }}</dd>
      </div>
      <div v-if="payout.next_on" class="flex flex-wrap justify-between gap-x-4">
        <dt class="text-muted">{{ t('worth.payout.next') }}</dt>
        <dd class="text-ink">{{ day(payout.next_on) }}</dd>
      </div>
      <div v-if="payout.account" class="flex flex-wrap justify-between gap-x-4">
        <dt class="text-muted">{{ t('worth.payout.into') }}</dt>
        <dd class="text-ink">
          <NuxtLink v-if="can('accounts.view')" :to="localePath(`/app/accounts/${payout.account.id}`)" class="touch-area hover:text-primary"><bdi>{{ payout.account.name }}</bdi></NuxtLink>
          <bdi v-else>{{ payout.account.name }}</bdi>
        </dd>
      </div>
      <div v-if="holding.matures_on" class="flex flex-wrap justify-between gap-x-4">
        <dt class="text-muted">{{ t('worth.payout.ends') }}</dt>
        <dd class="text-ink">{{ day(holding.matures_on) }}</dd>
      </div>
    </dl>
    <template v-if="!holding.is_archived">
      <p class="text-body text-muted" :data-payout="isEnded ? 'ended' : (payout?.status ?? 'none')">{{ sentence }}</p>
      <p v-if="planning.error.value" role="alert" class="mt-1 text-body font-semibold text-danger">{{ planning.error.value }}</p>
      <div class="mt-3 empty:hidden">
        <UiButton v-if="payout?.status === 'planned' && payout.scheduled_item_id && can('scheduled.view')" variant="secondary" size="sm" class="bg-ground!" :to="localePath(`/app/scheduled/${payout.scheduled_item_id}`)" data-testid="to-plan">{{ t('worth.payout.open') }}</UiButton>
        <UiButton v-else-if="payout?.status === 'not_planned' && mayPlan" variant="secondary" size="sm" class="bg-ground!" :loading="planning.pending.value" data-testid="plan-payouts" @click="plan">{{ t('worth.payout.plan') }}</UiButton>
        <UiButton v-else-if="payout?.status === 'module_off' && can('entitlements.manage')" variant="secondary" size="sm" class="bg-ground!" :to="localePath('/app/settings/features')" data-testid="to-features">{{ t('worth.payout.to_features') }}</UiButton>
        <UiButton v-else-if="(!payout || payout.status === 'incomplete') && !isEnded && missing !== 'far' && holding.can.update" variant="secondary" size="sm" class="bg-ground!" :to="localePath(`/app/worth/${holding.id}/edit`)" data-testid="complete">{{ t('worth.payout.complete') }}</UiButton>
      </div>
    </template>
  </UiCard>
</template>
