<script setup lang="ts">
import type { Due, DuePayment } from '../types/contacts'

// What pays a due: amount, day and state of each payment, and the way to its transaction for who may see that. `can` of a
// payment says who may take it off.
//
//   reload    gets the newest version into `due` after a payment was taken off, or could not be
const props = defineProps<{ due: Due; reload: () => Promise<void> }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const stillHere = useStillHere()

const payments = computed(() => props.due.payments ?? [])
const amountOf = ({ amount }: DuePayment): string => isolate(formatMoney(amount.amount, amount.currency, locale.value))
const dayOf = (payment: DuePayment): string => formatDate(payment.occurred_on, locale.value)

const asked = shallowRef<DuePayment | null>(null)
const askOpen = ref(false)
const ask = useFormSubmit()
const about = computed(() => (!asked.value || asked.value.status === 'posted' ? 'text' : asked.value.status === 'void' ? 'text_void' : 'text_waiting'))
let giveFocusBack = async (): Promise<void> => undefined

function question(payment: DuePayment): void {
  asked.value = payment
  giveFocusBack = rowPlace('data-payment-id', payment.id, '[data-testid="due-payments"]')
  ask.clear()
  askOpen.value = true
}
watch(askOpen, (isOpen) => {
  if (!isOpen) void giveFocusBack()
})

const isThere = (id: string): boolean => payments.value.some((payment) => payment.id === id)
async function remove(id: string): Promise<void> {
  try {
    await api.delete(`/dues/${props.due.id}/payments/${id}`)
  } catch (cause) {
    if (!isBehind(cause) || !stillHere()) throw cause
    await props.reload()
    await nextTick()
    // It is off: by this one after all, or by somebody else.
    if (isThere(id)) throw cause
    return
  }
  if (stillHere()) await props.reload()
}

async function confirm(): Promise<void> {
  const { id } = asked.value!
  const { ok } = await ask.run(() => remove(id))
  if (!stillHere()) return
  if (!ok) return
  askOpen.value = false
  toasts.success(t('dues.payments.remove.done'))
}
</script>

<template>
  <UiCard :title="t('dues.payments.title')" tabindex="-1" class="outline-none" data-testid="due-payments">
    <p v-if="!payments.length" class="text-body text-muted" data-testid="no-payments">{{ t('dues.payments.empty') }}</p>
    <UiList v-else>
      <!-- As a UiListRow, with a line for what can be done. -->
      <li v-for="payment in payments" :key="payment.id" class="flex flex-wrap items-center gap-x-4 py-3" :data-payment-id="payment.id">
        <div class="min-w-32 flex-1 text-caption text-muted">
          <p class="text-row text-ink">{{ dayOf(payment) }}</p>
          <UiStatus v-if="payment.status === 'void'" class="block" data-status="void">{{ t('dues.payments.void') }}</UiStatus>
          <UiStatus v-else-if="isWaiting(payment)" kind="attention" class="block" data-status="waiting">{{ t('dues.payments.waiting') }}</UiStatus>
          <span v-if="payment.created_by" class="block">{{ t('dues.payments.by', { name: isolate(payment.created_by.name) }) }}</span>
          <!-- Without the right to see transactions, the API hides them all, private or not. -->
          <span v-if="payment.is_hidden" class="block" data-testid="payment-hidden">{{ t(can('transactions.view') ? `dues.payments.hidden.${due.direction}` : 'dues.payments.not_shown') }}</span>
        </div>
        <UiMoney v-bind="payment.amount" class="wrap-anywhere text-amount text-ink" :class="{ 'text-muted! line-through': payment.status === 'void', 'text-muted!': isWaiting(payment) }" />
        <div v-if="payment.transaction_id || payment.can.remove" class="flex basis-full flex-wrap gap-x-3">
          <NuxtLink
            v-if="payment.transaction_id"
            :to="localePath(`/app/transactions/${payment.transaction_id}`)"
            :aria-label="t('dues.payments.see_of', { amount: amountOf(payment), date: dayOf(payment) })"
            class="inline-flex min-h-11 items-center rounded-nav text-button text-primary hover:text-primary-strong"
            data-testid="payment-transaction"
          >{{ t('dues.payments.see') }}</NuxtLink>
          <UiButton v-if="payment.can.remove" variant="link" class="px-0!" :aria-label="t('dues.payments.remove.of', { amount: amountOf(payment), date: dayOf(payment) })" data-testid="payment-remove" @click="question(payment)">{{ t('dues.payments.remove.action') }}</UiButton>
        </div>
      </li>
    </UiList>

    <UiConfirmDialog
      v-model:open="askOpen"
      :title="t('dues.payments.remove.title')"
      :message="asked ? t(`dues.payments.remove.${about}`, { amount: amountOf(asked) }) : undefined"
      :confirm-label="t('dues.payments.remove.action')"
      :pending="ask.pending.value"
      :error="ask.error.value"
      @confirm="confirm"
    />
  </UiCard>
</template>
