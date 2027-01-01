<script setup lang="ts">
import type { Attachment } from '#layers/attachments/app/types/attachments'
import type { ApiData } from '~/types/api'
import type { Loan } from '../../../../types/people'

// One loan: what is left of it, how it was recorded, what was paid back, and the way to take back a mistake.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const recorded = useRecorded()
const stillHere = useStillHere()

const id = String(route.params.id)
const path = `/loans/${encodeURIComponent(id)}`
const canView = computed(() => can('people_ledger.view') && can('dues.view'))
const load = async () => (await api.get<ApiData<Loan>>(path)).data
const loan = useRecord<Loan | null>(async () => (canView.value ? load() : null))
const shown = computed(() => loan.data.value)
const due = computed(() => shown.value?.due ?? null)
useHead({ title: () => due.value?.title ?? t('people.title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(again: () => Promise<void>): Promise<void> {
  await again()
  await giveFocusBack()
}

const isOwed = computed(() => due.value?.status === 'open' || due.value?.status === 'partial')
const attachments = computed<Attachment[]>({
  get: () => due.value?.attachments ?? [],
  set: (list) => shown.value && loan.set({ ...shown.value, due: { ...shown.value.due, attachments: list } }),
})
const loadFiles = async (): Promise<Attachment[]> => (await load()).due.attachments

/** Why somebody who may cancel loans may not cancel this one. */
const whyNot = computed(() => {
  if (!shown.value || shown.value.can.cancel || !can('people_ledger.delete') || due.value!.status === 'cancelled') return null
  if (takenOf(due.value!).amount) return 'paid'
  return shown.value.transaction?.is_hidden ? 'hidden' : null
})

/** What moved, when the amount that is owed was changed after that. */
const moved = computed(() => {
  const transaction = shown.value?.transaction
  return transaction?.amount && transaction.status === 'posted' && transaction.amount.amount !== due.value!.amount.amount ? transaction.amount : null
})

// --- a mistake ----------------------------------------------------------------------------------------------------------
const askOpen = ref(false)
const ask = useFormSubmit()
const sender = useOncePost({ statusSaysIt: true })
function question(): void {
  ask.clear()
  askOpen.value = true
}
watch(askOpen, (isOpen) => {
  if (!isOpen) void giveFocusBack()
})

async function cancel(): Promise<void> {
  try {
    loan.set((await sender.post<ApiData<Loan>>(`${path}/cancel`, {})).data)
  } catch (cause) {
    if (isBehind(cause) && stillHere()) {
      await loan.refresh()
      if (isAnswerLost(cause) && !loan.stale.value && due.value?.status === 'cancelled') return
    }
    throw cause
  } finally {
    recorded.balancesChanged()
  }
}
async function confirm(): Promise<void> {
  const { ok } = await ask.run(cancel)
  if (!ok || !stillHere()) return
  askOpen.value = false
  toasts.success(t('people.loan.cancel.done'))
}

const rowClasses = 'flex flex-wrap items-baseline justify-between gap-x-4 py-3'
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView" :to="localePath('/app/people')" :label="t('people.title')" />
    <template v-if="!canView">
      <UiPageHeader :title="t('people.title')" />
      <SettingsNoAccess />
    </template>
    <UiSkeleton v-else-if="loan.pending.value" shape="card" />
    <ContactRecordError v-else-if="!shown || !due" :error="loan.error.value" :gone="t('people.loan.gone')" @retry="retry(loan.load)" />
    <div v-else class="flex flex-col gap-[22px]" data-testid="loan">
      <UiPageHeader :title="due.title" class="mb-0!">
        <template v-if="due.can.settle || due.can.update || shown.can.cancel" #actions>
          <UiButton v-if="due.can.settle" size="sm" :to="localePath(`/app/dues/${id}/pay`)" data-testid="loan-pay">{{ t(`people.loan.pay.${shown.direction}`) }}</UiButton>
          <UiButton v-if="due.can.update" variant="secondary" size="sm" :to="localePath(`/app/dues/${id}/edit`)" data-testid="loan-edit">{{ t('common.edit') }}</UiButton>
          <UiButton v-if="shown.can.cancel" variant="secondary" size="sm" data-testid="loan-undo" @click="question">{{ t('people.loan.cancel.action') }}</UiButton>
        </template>
      </UiPageHeader>
      <UiNotice v-if="loan.stale.value" kind="attention" data-testid="stale">
        {{ t('contacts.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="retry(loan.refresh)">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>
      <p v-if="whyNot" class="text-body text-muted" data-testid="why-not">{{ t(`people.loan.cancel.not.${whyNot}`) }}</p>

      <div class="grid items-start gap-[22px] lg:grid-cols-2">
        <UiCard as="div">
          <p class="text-body text-muted" data-testid="loan-direction">{{ t(`dues.directions.${due.direction}.${isOwed ? 'of_named' : 'of_named_past'}`, { name: isolate(due.contact.name) }) }}</p>
          <p class="text-ink" data-testid="loan-remaining"><UiMoney v-bind="isOwed ? due.remaining : due.amount" class="wrap-anywhere text-page-title" /></p>
          <DueStatusText :due="due" :parts="false" />
          <DueProgress :due="due" />
          <dl class="mt-3 flex flex-col divide-y divide-line border-t border-line text-body text-ink">
            <div :class="rowClasses">
              <dt class="text-muted">{{ t('people.loan.with') }}</dt>
              <dd>
                <NuxtLink v-if="can('contacts.view')" :to="localePath(`/app/contacts/${due.contact.id}`)" class="inline-flex min-h-11 items-center font-semibold text-primary hover:text-primary-strong" data-testid="loan-contact"><bdi>{{ due.contact.name }}</bdi></NuxtLink>
                <bdi v-else data-testid="loan-contact">{{ due.contact.name }}</bdi>
              </dd>
            </div>
            <div :class="rowClasses">
              <dt class="text-muted">{{ t(`people.loan.amount.${shown.direction}`) }}</dt>
              <dd class="text-row"><UiMoney v-bind="due.amount" class="wrap-anywhere" /></dd>
            </div>
            <div :class="rowClasses" data-testid="loan-account">
              <dt class="text-muted">{{ t(`people.loan.account.${shown.direction}`) }}</dt>
              <dd class="text-end">
                <template v-if="!shown.transaction">{{ t('people.loan.no_account') }}</template>
                <template v-else-if="shown.transaction.is_hidden">{{ t('people.loan.hidden') }}</template>
                <NuxtLink v-else :to="localePath(`/app/transactions/${shown.transaction.transaction_id}`)" class="inline-flex min-h-11 items-center font-semibold text-primary hover:text-primary-strong" data-testid="loan-transaction"><bdi>{{ shown.transaction.account!.name }}</bdi></NuxtLink>
              </dd>
            </div>
            <p v-if="moved" class="py-3 text-muted" data-testid="loan-moved">{{ t(`people.loan.moved.${shown.direction}`, { amount: isolate(formatMoney(moved.amount, moved.currency, locale)) }) }}</p>
            <div v-if="shown.transaction?.occurred_on" :class="rowClasses">
              <dt class="text-muted">{{ t('people.lend.day') }}</dt>
              <dd>{{ formatDate(shown.transaction.occurred_on, locale) }}</dd>
            </div>
            <div :class="rowClasses">
              <dt class="text-muted">{{ t('people.lend.due') }}</dt>
              <dd>{{ due.due_on ? formatDate(due.due_on, locale) : t('dues.no_day') }}</dd>
            </div>
            <div v-if="due.notes" class="py-3">
              <dt class="text-muted">{{ t('people.lend.note') }}</dt>
              <dd class="whitespace-pre-line wrap-anywhere" dir="auto" data-testid="loan-notes">{{ due.notes }}</dd>
            </div>
          </dl>
        </UiCard>
        <div class="flex flex-col gap-[22px]">
          <DuePayments :due="due" :reload="loan.refresh" />
          <AttachmentsPanel v-model:attachments="attachments" type="due" :record-id="due.id" :can="due.can" :load="loadFiles" />
        </div>
      </div>
    </div>

    <UiDialog v-model:open="askOpen" :title="t('people.loan.cancel.title')" :description="t(shown?.transaction ? 'people.loan.cancel.text' : 'people.loan.cancel.text_old')" :locked="ask.pending.value">
      <UiNotice v-if="ask.error.value" kind="danger" data-testid="cancel-error">{{ ask.error.value }}</UiNotice>
      <template #actions>
        <UiButton variant="secondary" size="sm" :disabled="ask.pending.value" data-testid="cancel" @click="askOpen = false">{{ t('transactions.void.back') }}</UiButton>
        <UiButton variant="danger" size="sm" :loading="ask.pending.value" data-testid="confirm" @click="confirm">{{ t('people.loan.cancel.action') }}</UiButton>
      </template>
    </UiDialog>
  </div>
</template>
