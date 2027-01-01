<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Holding } from '../../../../types/holdings'

// One thing that is owned: what it is worth and why, how that went, what it pays, and what can be done with it.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const stillHere = useStillHere()
const { day, about } = useHoldingText()

const id = String(route.params.id)
const canView = computed(() => can('holdings.view'))
const holding = useRecord<Holding | null>(async () => (canView.value ? (await api.get<ApiData<Holding>>(`/holdings/${id}`)).data : null))
const shown = computed(() => holding.data.value)
useHead({ title: () => shown.value?.name ?? t('worth.title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(): Promise<void> {
  await holding.load()
  await giveFocusBack()
}
const valuations = useTemplateRef<{ reload: () => Promise<void> }>('valuations')
const refresh = async (): Promise<void> => void (await Promise.all([holding.refresh(), valuations.value?.reload()]))

const valueOpen = ref(false)
const endOpen = ref(false)
watch(valueOpen, (isOpen) => {
  if (!isOpen) void keepFocusOn('[data-testid="holding-value"]', '[data-testid="holding-edit"]')
})
watch(endOpen, (isOpen) => {
  if (!isOpen) void keepFocusOn('[data-testid="holding-end"]', '[data-testid="change-end"]', '[data-testid="holding-edit"]')
})
function onValued(now: Holding): void {
  holding.set(now)
  toasts.success(t('worth.value.done'))
  void valuations.value?.reload()
}
function onEnded(now: Holding): void {
  holding.set(now)
  toasts.success(t('worth.end.done'))
}

const restoring = useFormSubmit()
async function restore(): Promise<void> {
  const { ok, value } = await restoring.run(async () => {
    try {
      return (await api.patch<ApiData<Holding>>(`/holdings/${id}`, { is_archived: false })).data
    } catch (cause) {
      if (isBehind(cause) && stillHere()) {
        await holding.refresh()
        if (isAnswerLost(cause) && shown.value && !shown.value.is_archived) return shown.value
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  holding.set(value)
  toasts.success(t('worth.end.restored'))
  await keepFocusOn('[data-testid="holding-end"]')
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView" :to="localePath('/app/worth')" :label="t('worth.title')" />
    <template v-if="!canView">
      <UiPageHeader :title="t('worth.title')" />
      <SettingsNoAccess />
    </template>
    <UiSkeleton v-else-if="holding.pending.value" shape="card" />
    <ContactRecordError v-else-if="!shown" :error="holding.error.value" :gone="t('worth.gone')" @retry="retry" />
    <div v-else class="flex flex-col gap-[22px]" data-testid="holding">
      <UiPageHeader :title="shown.name" class="mb-0!">
        <template #actions>
          <UiButton v-if="shown.can.update && shown.type !== 'gold'" icon="pencil" data-testid="holding-value" @click="valueOpen = true">{{ t('worth.value.action') }}</UiButton>
          <UiButton v-if="shown.can.update && !shown.is_archived" variant="secondary" icon="archive" data-testid="holding-end" @click="endOpen = true">{{ t('worth.end.action') }}</UiButton>
          <UiButton v-if="shown.can.update || shown.can.delete" variant="secondary" :to="localePath(`/app/worth/${id}/edit`)" data-testid="holding-edit">{{ t('common.edit') }}</UiButton>
        </template>
      </UiPageHeader>

      <UiNotice v-if="holding.stale.value" kind="attention" data-testid="stale">
        {{ t('contacts.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="refresh">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>
      <UiNotice v-if="shown.is_archived" data-testid="holding-ended">
        {{ shown.ended_on ? t('worth.end.is', { date: day(shown.ended_on) }) : t('worth.ended') }}
        <template v-if="can('transactions.create')">{{ t('worth.end.note_income') }}</template>
        <p v-if="restoring.error.value" role="alert" class="mt-1 font-semibold text-danger">{{ restoring.error.value }}</p>
        <div class="mt-3 flex flex-wrap gap-2 empty:hidden">
          <UiButton v-if="can('transactions.create')" variant="secondary" size="sm" class="bg-ground!" :to="localePath('/app/transactions/new?type=income')" data-testid="note-income">{{ t('worth.end.to_income') }}</UiButton>
          <UiButton v-if="shown.can.update" variant="secondary" size="sm" class="bg-ground!" data-testid="change-end" @click="endOpen = true">{{ t('worth.end.change_day') }}</UiButton>
          <UiButton v-if="shown.can.update" variant="secondary" size="sm" class="bg-ground!" :loading="restoring.pending.value" data-testid="holding-restore" @click="restore">{{ t('worth.end.restore') }}</UiButton>
        </div>
      </UiNotice>

      <section aria-live="polite" data-testid="holding-hero">
        <h2 class="text-body text-muted">{{ t(shown.is_archived ? 'worth.last_worth' : 'worth.form.today') }}</h2>
        <AccountFigure v-if="shown.worth.amount" v-bind="shown.worth.amount" />
        <p v-else class="text-body text-ink">{{ t('worth.price.unknown_gold') }}</p>
        <p v-if="shown.worth.base && shown.worth.amount && shown.worth.base.currency !== shown.worth.amount.currency" class="text-body text-muted">{{ t('worth.about_in') }} <UiMoney v-bind="shown.worth.base" /></p>
        <p v-if="!shown.is_archived" class="text-body text-muted">{{ about(shown) }}</p>
        <p v-if="shown.visibility === 'private'" class="mt-1 flex items-center gap-1.5 text-caption text-muted" data-testid="is-private"><UiIcon name="lock" :size="16" />{{ t('worth.private') }}</p>
      </section>

      <div v-if="shown.purchase_amount || shown.purchased_on || shown.return_rate" class="grid grid-cols-2 gap-[14px] lg:grid-cols-3" data-testid="holding-tiles">
        <UiStatTile v-if="shown.purchase_amount" :label="t(isSavingsHolding(shown.type) ? 'worth.form.put' : 'worth.paid')"><UiMoney v-bind="shown.purchase_amount" class="max-w-full flex-wrap" /></UiStatTile>
        <UiStatTile v-if="shown.purchased_on" :label="t(isSavingsHolding(shown.type) ? 'worth.form.started' : 'worth.bought')"><span class="text-section">{{ day(shown.purchased_on) }}</span></UiStatTile>
        <UiStatTile v-if="shown.return_rate" :label="t('worth.rate')">{{ shown.return_rate }}%</UiStatTile>
      </div>

      <HoldingPayouts v-if="isSavingsHolding(shown.type) && (shown.payout || !shown.is_archived)" :holding="shown" :reload="holding.refresh" @saved="holding.set" />
      <GoldPriceCard v-if="shown.type === 'gold'" :holding="shown" @saved="refresh" />
      <HoldingValuations v-else ref="valuations" :holding="shown" />
      <HoldingValueDialog v-model:open="valueOpen" :holding="shown" @saved="onValued" @behind="refresh" />
      <HoldingEndDialog v-model:open="endOpen" :holding="shown" :reload="holding.refresh" @saved="onEnded" />
    </div>
  </div>
</template>
