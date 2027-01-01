<script setup lang="ts">
import type { PlanKind } from '../types/scheduled'
import type { PlanDraftForm, PlanField } from '../composables/usePlanDraft'
import type { PlanFields } from '../utils/schedule-plan'

// What <ScheduledForm> asks about a loan, instalments or a gam'eya besides the name, the account and the days.
//
//   kind        what it is now
//   plan        usePlanDraft() of the same fields
//   problem     what is wrong with a field, by its name here and in the API
//   account     the card its purchases are on
//   isNew       only then can it be about a purchase that is on the card already
const draft = defineModel<PlanFields>('draft', { required: true })
const props = defineProps<{ kind: PlanKind; plan: PlanDraftForm; currency: string; account: string | null; isNew: boolean; isMonthly: boolean; problem: (field: PlanField, ...names: string[]) => string | undefined }>()

const { t } = useI18n()
const { can } = useCapabilities()
const id = useId()

const numberText = (field: 'count' | 'before' | 'turn') =>
  computed({
    get: () => (draft.value[field] === null || Number.isNaN(draft.value[field]) ? '' : String(draft.value[field])),
    set: (text: string) => (draft.value[field] = text.trim() ? Number(westernDigits(text)) : null),
  })
const [countText, beforeText, turnText] = [numberText('count'), numberText('before'), numberText('turn')]

const mayUsePurchase = computed(() => props.kind === 'card_installment' && props.isNew && can('transactions.view'))
const box = 'flex min-h-11 cursor-pointer gap-3 rounded-field border px-4 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary'
const look = (isChosen: boolean): string => (isChosen ? 'border-primary bg-primary-soft' : 'border-muted/70 bg-ground')
/** Of a gam'eya there are turns, of what is paid month by month there are months. */
const countLabel = computed(() => t(props.kind === 'gameya' ? 'scheduled.plan.count_turns' : props.isMonthly ? 'scheduled.plan.count_months' : 'scheduled.plan.count'))
</script>

<template>
  <div class="flex flex-col gap-5">
    <template v-if="kind === 'loan'">
      <fieldset>
        <legend class="mb-1.5 text-body font-semibold text-ink">{{ t('scheduled.plan.way') }}</legend>
        <div class="grid gap-2 sm:grid-cols-2">
          <label v-for="way in (['outflow', 'inflow'] as const)" :key="way" :class="[box, 'items-center py-2', look(draft.way === way)]">
            <input v-model="draft.way" type="radio" name="way" :value="way" class="size-5 shrink-0 accent-primary outline-none">
            <span class="text-body text-ink">{{ t(`scheduled.plan.ways.${way}`) }}</span>
          </label>
        </div>
      </fieldset>
      <MoneyInput :key="`principal ${currency}`" v-model="draft.principal" :invalid="plan.invalid.principal" :currency="currency" :label="t(`scheduled.plan.principal.${draft.way}`)" :hint="t(`scheduled.plan.principal_hint.${draft.way}`)" name="principal" required :error="problem('principal', 'loan', 'loan.principal', 'loan.principal.amount', 'loan.principal.currency')" @update:invalid="plan.setInvalid('principal', $event)" />
      <UiInput v-model="draft.rate" :label="t('scheduled.plan.rate')" :hint="t('scheduled.plan.rate_hint')" name="rate" inputmode="decimal" dir="ltr" required autocomplete="off" :error="problem('rate', 'loan.annual_rate')" />
      <fieldset>
        <legend class="mb-1.5 text-body font-semibold text-ink">{{ t('scheduled.plan.method') }}</legend>
        <div class="grid gap-2 sm:grid-cols-2">
          <label v-for="method in (['reducing', 'flat'] as const)" :key="method" :class="[box, 'items-start py-3', look(draft.method === method)]">
            <input v-model="draft.method" type="radio" name="method" :value="method" class="mt-0.5 size-5 shrink-0 accent-primary outline-none">
            <span class="flex flex-col">
              <span class="text-body font-semibold text-ink">{{ t(`scheduled.plan.methods.${method}.title`) }}</span>
              <span class="text-caption text-muted">{{ t(`scheduled.plan.methods.${method}.hint`) }}</span>
            </span>
          </label>
        </div>
      </fieldset>
    </template>

    <template v-if="plan.isParts.value">
      <fieldset v-if="mayUsePurchase" :aria-describedby="`${id}-purchase`">
        <legend class="mb-1.5 text-body font-semibold text-ink">{{ t('scheduled.plan.purchase.from') }}</legend>
        <div class="grid gap-2 sm:grid-cols-2">
          <label v-for="uses in [false, true]" :key="String(uses)" :class="[box, 'items-center py-2', look(draft.usesPurchase === uses)]">
            <input v-model="draft.usesPurchase" type="radio" name="uses_purchase" :value="uses" class="size-5 shrink-0 accent-primary outline-none">
            <span class="text-body text-ink">{{ t(uses ? 'scheduled.plan.purchase.there' : 'scheduled.plan.purchase.new') }}</span>
          </label>
        </div>
      </fieldset>
      <CardPurchaseChoice v-if="plan.takesPurchase.value" v-model="draft.purchase" :account="account" :error="problem('purchase', 'purchase_id')" />
      <MoneyInput v-else-if="isNew" :key="`price ${currency}`" v-model="draft.price" :invalid="plan.invalid.price" :currency="currency" :label="t('scheduled.plan.price')" :hint="t('scheduled.plan.price_hint')" name="price" :error="problem('price')" @update:invalid="plan.setInvalid('price', $event)" />
    </template>
    <MoneyInput v-if="kind === 'gameya'" :key="`payment ${currency}`" v-model="draft.amount" :invalid="plan.invalid.payment" :currency="currency" :label="t('scheduled.plan.payment.gameya')" name="amount" required :error="problem('payment', 'amount', 'amount.amount', 'amount.currency')" @update:invalid="plan.setInvalid('payment', $event)" />

    <div class="grid items-start gap-4 sm:grid-cols-2">
      <UiInput v-model="countText" :label="countLabel" name="count" inputmode="numeric" required autocomplete="off" :error="problem('count', 'schedule.total_occurrences')" />
      <UiInput v-model="beforeText" :label="t('scheduled.plan.before')" :hint="t('scheduled.plan.before_hint')" name="before" inputmode="numeric" autocomplete="off" :error="problem('before', 'paid_before')" />
    </div>
    <UiInput v-if="kind === 'gameya'" v-model="turnText" :label="t('scheduled.plan.turn')" :hint="t('scheduled.plan.turn_hint')" name="turn" inputmode="numeric" required autocomplete="off" :error="problem('turn', 'turn')" />
    <MoneyInput
      v-if="plan.isParts.value && !plan.takesPurchase.value"
      :key="`payment ${currency}`"
      v-model="draft.amount"
      :invalid="plan.invalid.payment" :currency="currency"
      :label="t(isMonthly ? 'scheduled.plan.payment.monthly' : 'scheduled.plan.payment.each')"
      :hint="isNew ? t('scheduled.plan.payment.hint') : undefined"
      name="amount"
      required
      :error="problem('payment', 'amount', 'amount.amount', 'amount.currency')"
      @update:invalid="plan.setInvalid('payment', $event)"
    />
  </div>
</template>
