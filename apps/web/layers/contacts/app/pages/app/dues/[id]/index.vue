<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Attachment } from '#layers/attachments/app/types/attachments'
import type { Due } from '../../../../types/contacts'

// One amount somebody owes (packages/contracts/openapi/contacts.yaml): what is left of it, since when and what for, where it
// came from, what was paid of it, and its files. What a person may do comes from `can`.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const stillHere = useStillHere()

const id = String(route.params.id)
const canView = computed(() => can('dues.view'))
const load = async () => (await api.get<ApiData<Due>>(`/dues/${id}`)).data
const due = useRecord<Due | null>(async () => (canView.value ? load() : null))
const shown = computed(() => due.data.value)
useHead({ title: () => shown.value?.title ?? t('dues.title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(again: () => Promise<void>): Promise<void> {
  await again()
  await giveFocusBack()
}

const isOwed = computed(() => shown.value?.status === 'open' || shown.value?.status === 'partial')
const attachments = computed<Attachment[]>({
  get: () => shown.value?.attachments ?? [],
  set: (list) => shown.value && due.set({ ...shown.value, attachments: list }),
})
const loadFiles = async (): Promise<Attachment[]> => (await load()).attachments

// --- change ---------------------------------------------------------------------------------------------------------
const asking = ref<'cancel' | 'remove'>('cancel')
const askOpen = ref(false)
const ask = useFormSubmit()

function question(what: 'cancel' | 'remove'): void {
  asking.value = what
  ask.clear()
  askOpen.value = true
}
watch(askOpen, (isOpen) => {
  if (!isOpen) void giveFocusBack()
})

async function setCancelled(cancelled: boolean): Promise<void> {
  try {
    due.set((await api.patch<ApiData<Due>>(`/dues/${id}`, { is_cancelled: cancelled })).data)
  } catch (cause) {
    if (!isBehind(cause) || !stillHere()) throw cause
    await due.refresh()
    if (!shown.value || (shown.value.status === 'cancelled') !== cancelled || !isAnswerLost(cause)) throw cause
  }
}

async function remove(): Promise<void> {
  try {
    await api.delete(`/dues/${id}`)
  } catch (cause) {
    // Somebody else deleted it: that is what was wanted.
    if (isGone(cause)) return
    if (isBehind(cause) && stillHere()) {
      await due.refresh()
      if (isAnswerLost(cause) && isGone(due.error.value)) return
    }
    throw cause
  }
}

async function confirm(): Promise<void> {
  const cancelling = asking.value === 'cancel'
  const { ok } = await ask.run(() => (cancelling ? setCancelled(true) : remove()))
  if (!ok || !stillHere()) return
  askOpen.value = false
  toasts.success(t(cancelling ? 'dues.cancel.done' : 'dues.remove.done'))
  if (!cancelling) await navigateTo(localePath('/app/dues'), { replace: true })
}

const reopening = useFormSubmit()
async function reopen(): Promise<void> {
  const { ok } = await reopening.run(() => setCancelled(false))
  if (!stillHere()) return
  if (ok) toasts.success(t('dues.reopen.done'))
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView" :to="localePath('/app/dues')" :label="t('dues.title')" />
    <template v-if="!canView">
      <UiPageHeader :title="t('dues.title')" />
      <SettingsNoAccess />
    </template>
    <UiSkeleton v-else-if="due.pending.value" shape="card" />
    <ContactRecordError v-else-if="!shown" :error="due.error.value" :gone="t('dues.gone')" @retry="retry(due.load)" />
    <div v-else class="flex flex-col gap-[22px]" data-testid="due">
      <UiPageHeader :title="shown.title" class="mb-0!">
        <template v-if="shown.can.settle || shown.can.update || shown.can.cancel || shown.can.delete" #actions>
          <UiButton v-if="shown.can.settle" size="sm" :to="localePath(`/app/dues/${id}/pay`)" data-testid="due-pay">{{ t(`dues.pay.title.${shown.direction}`) }}</UiButton>
          <UiButton v-if="shown.can.update" variant="secondary" size="sm" :to="localePath(`/app/dues/${id}/edit`)" data-testid="due-edit">{{ t('common.edit') }}</UiButton>
          <UiButton v-if="shown.can.cancel && shown.status === 'cancelled'" variant="secondary" size="sm" :loading="reopening.pending.value" data-testid="due-reopen" @click="reopen">{{ t('dues.reopen.action') }}</UiButton>
          <UiButton v-else-if="shown.can.cancel" variant="secondary" size="sm" data-testid="due-cancel" @click="question('cancel')">{{ t('dues.cancel.action') }}</UiButton>
          <UiButton v-if="shown.can.delete" variant="secondary" size="sm" data-testid="due-delete" @click="question('remove')">{{ t('common.delete') }}</UiButton>
        </template>
      </UiPageHeader>

      <UiNotice v-if="reopening.error.value" kind="danger" data-testid="reopen-error">{{ reopening.error.value }}</UiNotice>
      <UiNotice v-if="due.stale.value" kind="attention" data-testid="stale">
        {{ t('contacts.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="retry(due.refresh)">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>
      <UiNotice v-if="shown.origin" data-testid="due-origin">
        {{ shown.kind === 'other' ? t('dues.origin.other') : t('dues.origin.of_kind', { kind: t(`dues.kinds.${shown.kind}`) }) }}
        {{ t('dues.origin.changed_there') }}
        <template v-if="shown.origin.type === 'invoice' && can('invoicing.view')" #action>
          <UiButton :to="localePath(`/app/invoices/${shown.origin.id}`)" variant="secondary" size="sm" data-testid="due-invoice">{{ t('dues.origin.open_invoice') }}</UiButton>
        </template>
        <template v-else-if="shown.origin.type === 'shared_expense' && can('shared_expenses.view')" #action>
          <UiButton :to="localePath(`/app/shared-expenses/${shown.origin.id}`)" variant="secondary" size="sm" data-testid="due-split">{{ t('dues.origin.open_split') }}</UiButton>
        </template>
      </UiNotice>
      <UiNotice v-else-if="shown.kind === 'loan' && can('people_ledger.view')" data-testid="due-loan">
        {{ t('dues.origin.loan') }}
        <template #action>
          <UiButton :to="localePath(`/app/people/loans/${shown.id}`)" variant="secondary" size="sm" data-testid="open-loan">{{ t('dues.origin.open_loan') }}</UiButton>
        </template>
      </UiNotice>

      <div class="grid items-start gap-[22px] lg:grid-cols-2">
        <UiCard as="div">
          <p class="text-body text-muted" data-testid="due-direction">{{ t(`dues.directions.${shown.direction}.${isOwed ? 'of_named' : 'of_named_past'}`, { name: isolate(shown.contact.name) }) }}</p>
          <p class="text-ink" data-testid="due-remaining"><UiMoney v-bind="isOwed ? shown.remaining : shown.amount" :plus="isOwed && shown.direction === 'receivable'" class="wrap-anywhere text-page-title" /></p>
          <DueStatusText :due="shown" :parts="false" />
          <DueProgress :due="shown" />
          <dl class="mt-3 flex flex-col divide-y divide-line border-t border-line">
            <div class="flex flex-wrap items-baseline justify-between gap-x-4 py-3">
              <dt class="text-body text-muted">{{ t('dues.facts.contact') }}</dt>
              <dd class="text-body text-ink">
                <NuxtLink v-if="can('contacts.view')" :to="localePath(`/app/contacts/${shown.contact.id}`)" class="inline-flex min-h-11 items-center font-semibold text-primary hover:text-primary-strong" data-testid="due-contact"><bdi>{{ shown.contact.name }}</bdi></NuxtLink>
                <bdi v-else data-testid="due-contact">{{ shown.contact.name }}</bdi>
              </dd>
            </div>
            <div class="flex flex-wrap items-baseline justify-between gap-x-4 py-3">
              <dt class="text-body text-muted">{{ t('dues.facts.amount') }}</dt>
              <dd class="text-row text-ink"><UiMoney v-bind="shown.amount" class="wrap-anywhere" /></dd>
            </div>
            <div class="flex flex-wrap items-baseline justify-between gap-x-4 py-3">
              <dt class="text-body text-muted">{{ t('dues.facts.day') }}</dt>
              <dd class="text-body text-ink" data-testid="due-day">{{ shown.due_on ? formatDate(shown.due_on, locale) : t('dues.no_day') }}</dd>
            </div>
            <div v-if="shown.kind !== 'other'" class="flex flex-wrap items-baseline justify-between gap-x-4 py-3">
              <dt class="text-body text-muted">{{ t('dues.facts.kind') }}</dt>
              <dd class="text-body text-ink">{{ t(`dues.kinds.${shown.kind}`) }}</dd>
            </div>
            <div class="flex flex-wrap items-baseline justify-between gap-x-4 py-3">
              <dt class="text-body text-muted">{{ t('dues.facts.added') }}</dt>
              <dd class="text-body text-ink">{{ formatDate(shown.created_at, locale) }}</dd>
            </div>
            <div v-if="shown.notes" class="py-3">
              <dt class="text-body text-muted">{{ t('dues.form.notes') }}</dt>
              <dd class="text-body whitespace-pre-line wrap-anywhere text-ink" dir="auto" data-testid="due-notes">{{ shown.notes }}</dd>
            </div>
          </dl>
        </UiCard>

        <div class="flex flex-col gap-[22px]">
          <DuePayments :due="shown" :reload="due.refresh" />
          <AttachmentsPanel v-model:attachments="attachments" type="due" :record-id="shown.id" :can="shown.can" :load="loadFiles" />
        </div>
      </div>
    </div>

    <UiConfirmDialog
      v-model:open="askOpen"
      :title="t(`dues.${asking}.title`, { title: isolate(shown?.title) })"
      :message="t(`dues.${asking}.text`)"
      :confirm-label="t(asking === 'remove' ? 'common.delete' : 'dues.cancel.action')"
      :danger="asking === 'remove'"
      :pending="ask.pending.value"
      :error="ask.error.value"
      @confirm="confirm"
    />
  </div>
</template>
