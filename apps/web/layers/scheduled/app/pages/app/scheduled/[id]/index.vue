<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { ScheduledItem, ScheduledOccurrence } from '../../../../types/scheduled'

// One thing that repeats: what it is, the days that come, and what was recorded of it. What a person may do comes from `can`.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const accounts = useAccounts()
const toasts = useToasts()
const stillHere = useStillHere()
const { rhythm } = useScheduleText()
const planText = usePlanText()

const id = String(route.params.id)
const canView = computed(() => can('scheduled.view'))
const item = useRecord<ScheduledItem | null>(async () => (canView.value ? (await api.get<ApiData<ScheduledItem>>(`/scheduled-items/${id}`)).data : null))
const shown = computed(() => item.data.value)
useHead({ title: () => shown.value?.title ?? t('scheduled.title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const coming = useOccurrences(() => ({ limit: 6, filter: { scheduled_item_id: id, status: 'open' } }))
const past = useOccurrences(() => ({ sort: '-due_on', limit: 10, filter: { scheduled_item_id: id, status: 'posted,skipped' } }))
async function refresh(): Promise<void> {
  await Promise.all([item.refresh(), coming.reloadQuietly(), past.reloadQuietly()])
  await giveFocusBack()
}
const actions = useOccurrenceActions(refresh)
const actionsOf = (occurrence: ScheduledOccurrence) => (mayConfirmAhead(coming.items.value, occurrence) ? 'all' : 'skip')

const facts = computed(() => {
  const now = shown.value
  if (!now) return []
  const { schedule } = now
  return [
    { key: 'kind', text: t(`scheduled.kinds.${now.kind}`) },
    ...(now.plan ? [] : [{ key: 'often', text: rhythm(schedule) }]),
    ...(now.next_on && now.status !== 'completed' ? [{ key: 'next', text: formatDate(now.next_on, locale.value) }] : []),
    ...(schedule.last_on ? [{ key: 'last', text: formatDate(schedule.last_on, locale.value) }] : []),
    { key: 'mode', text: t(now.amount_is_estimate ? 'scheduled.modes.estimate' : `scheduled.modes.${now.posting_mode}.title`) },
    { key: `account_${now.direction}`, text: isolate(now.account.name) },
    ...(now.category ? [{ key: 'category', text: isolate(now.category.name) }] : []),
    ...(now.contact ? [{ key: 'contact', text: isolate(now.contact.name) }] : []),
  ]
})

// --- change ---------------------------------------------------------------------------------------------------------------
const pausing = useFormSubmit()
async function setPaused(isPaused: boolean): Promise<void> {
  const { ok } = await pausing.run(async () => {
    try {
      item.set((await api.post<ApiData<ScheduledItem>>(`/scheduled-items/${id}/${isPaused ? 'pause' : 'resume'}`)).data)
    } catch (cause) {
      if (!isBehind(cause) || !stillHere()) throw cause
      await item.refresh()
      // It is as it was wanted, by this or by somebody else.
      if (!shown.value || (shown.value.status === 'paused') !== isPaused) throw cause
    }
  })
  if (!stillHere()) return
  if (ok) {
    toasts.success(t(isPaused ? 'scheduled.pause.done' : 'scheduled.resume.done'))
    await Promise.all([coming.reloadQuietly(), past.reloadQuietly()])
  }
  await giveFocusBack()
}

// --- all that is left, paid at once ----------------------------------------------------------------------------------------
const settleOpen = ref(false)
watch(settleOpen, (isOpen) => !isOpen && void giveFocusBack())
async function onSettled(now: ScheduledItem): Promise<void> {
  item.set(now)
  settleOpen.value = false
  toasts.success(t(`scheduled.settle.done.${now.direction}`))
  await refresh()
}
async function onSettleBehind(message: string): Promise<void> {
  settleOpen.value = false
  toasts.push(message, 'attention')
  await refresh()
}

const askOpen = ref(false)
const removing = useFormSubmit()
watch(askOpen, (isOpen) => {
  removing.clear()
  if (!isOpen) void giveFocusBack()
})
async function remove(): Promise<void> {
  const { ok } = await removing.run(async () => {
    try {
      await api.delete(`/scheduled-items/${id}`)
    } catch (cause) {
      // Somebody else deleted it: that is what was wanted.
      if (isGone(cause)) return
      if (isBehind(cause) && stillHere()) {
        await item.refresh()
        if (isAnswerLost(cause) && isGone(item.error.value)) return
      }
      throw cause
    }
  })
  if (!ok || !stillHere()) return
  void accounts.balancesChanged()
  askOpen.value = false
  toasts.success(t('scheduled.remove.done'))
  await navigateTo(localePath('/app/scheduled'), { replace: true })
}

async function retry(): Promise<void> {
  await item.load()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView" :to="localePath('/app/scheduled')" :label="t('scheduled.title')" />
    <template v-if="!canView">
      <UiPageHeader :title="t('scheduled.title')" />
      <SettingsNoAccess />
    </template>
    <UiSkeleton v-else-if="item.pending.value" shape="card" />
    <ContactRecordError v-else-if="!shown" :error="item.error.value" :gone="t('scheduled.gone')" @retry="retry" />
    <div v-else class="flex flex-col gap-[22px]" data-testid="scheduled-item">
      <UiPageHeader :title="shown.title" class="mb-0!">
        <template v-if="Object.values(shown.can).some(Boolean)" #actions>
          <UiButton v-if="shown.can.settle_early && shown.plan" size="sm" data-testid="item-settle" @click="settleOpen = true">{{ t(`scheduled.settle.action.${shown.direction}`) }}</UiButton>
          <UiButton v-if="shown.can.update" variant="secondary" size="sm" :to="localePath(`/app/scheduled/${id}/edit`)" data-testid="item-edit">{{ t('common.edit') }}</UiButton>
          <UiButton v-if="shown.can.pause" variant="secondary" size="sm" :loading="pausing.pending.value" data-testid="item-pause" @click="setPaused(true)">{{ t('scheduled.pause.action') }}</UiButton>
          <UiButton v-if="shown.can.resume" size="sm" :loading="pausing.pending.value" data-testid="item-resume" @click="setPaused(false)">{{ t('scheduled.resume.action') }}</UiButton>
          <UiButton v-if="shown.can.delete" variant="secondary" size="sm" data-testid="item-delete" @click="askOpen = true">{{ t('common.delete') }}</UiButton>
        </template>
      </UiPageHeader>

      <UiNotice v-if="pausing.error.value" kind="danger" data-testid="pause-error">{{ pausing.error.value }}</UiNotice>
      <UiNotice v-if="shown.status !== 'active'" data-testid="item-status">{{ t(`scheduled.status_text.${shown.status}`) }}</UiNotice>
      <UiNotice v-if="item.stale.value" kind="attention" data-testid="stale">
        {{ t('contacts.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="refresh">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>

      <div class="grid items-start gap-[22px] lg:grid-cols-2">
        <UiCard as="div">
          <section v-if="shown.plan" class="flex flex-col gap-2 pb-3" data-testid="plan-progress">
            <h2 class="text-body text-muted">{{ t(`scheduled.plan.still.${planText.sort(shown)}`) }}</h2>
            <UiMoney v-bind="shown.plan.left" class="self-start text-page-title wrap-anywhere text-ink" />
            <WorkProgress :percent="percentOf(shown.plan.paid, shown.plan.count)" plain />
            <p class="flex flex-wrap justify-between gap-x-4 text-caption text-muted">
              <span>{{ planText.progress(shown) }}</span>
              <span v-if="planText.turn(shown)">{{ planText.turn(shown) }}</span>
            </p>
          </section>
          <SchedulePlanTerms v-if="shown.plan" :item="shown" class="border-t border-line" />
          <p v-if="!shown.plan" class="text-body text-muted">{{ t(`scheduled.each_time.${shown.direction}`) }}</p>
          <p v-if="!shown.plan" class="flex flex-wrap items-baseline gap-x-1.5 text-ink" data-testid="item-amount">
            <span v-if="shown.amount_is_estimate" class="text-body text-muted">{{ t('scheduled.about') }}</span>
            <UiMoney v-bind="shown.amount" :plus="shown.direction === 'inflow'" class="wrap-anywhere text-page-title" />
          </p>
          <AccountPrivateMark v-if="shown.visibility === 'private'" long />
          <dl class="flex flex-col divide-y divide-line border-t border-line" :class="{ 'mt-3': !shown.plan }" data-testid="item-facts">
            <div v-for="fact in facts" :key="fact.key" class="flex flex-wrap items-baseline justify-between gap-x-4 py-3">
              <dt class="text-body text-muted">{{ t(`scheduled.facts.${fact.key}`) }}</dt>
              <dd class="text-body text-ink" :data-fact="fact.key">{{ fact.text }}</dd>
            </div>
          </dl>
        </UiCard>

        <div class="flex flex-col gap-[22px]">
          <UiCard v-if="shown.status !== 'completed'" :title="t('scheduled.coming')" data-testid="coming">
            <UiAsync :pending="coming.pending.value" :error="coming.error.value" :empty="!coming.items.value.length" :empty-message="t('scheduled.coming_empty')" @retry="coming.reload()">
              <UiList>
                <OccurrenceRow
                  v-for="occurrence in coming.items.value"
                  :key="occurrence.id"
                  :occurrence="occurrence"
                  of="item"
                  :actions="shown.status === 'paused' && !occurrence.transaction ? 'none' : actionsOf(occurrence)"
                  @confirm="actions.confirm(occurrence)"
                  @skip="actions.skip(occurrence)"
                />
              </UiList>
              <UiLoadMore :has-more="coming.hasMore.value" :loading="coming.loadingMore.value" :error="coming.moreError.value" @more="coming.loadMore()" />
            </UiAsync>
          </UiCard>
          <UiCard v-if="past.items.value.length || past.error.value" :title="t('scheduled.past')" data-testid="past">
            <UiAsync :pending="past.pending.value" :error="past.error.value" @retry="past.reload()">
              <UiList>
                <OccurrenceRow v-for="occurrence in past.items.value" :key="occurrence.id" :occurrence="occurrence" of="item" :pending="actions.reopening.value === occurrence.id" @reopen="actions.reopen(occurrence)" />
              </UiList>
              <UiLoadMore :has-more="past.hasMore.value" :loading="past.loadingMore.value" :error="past.moreError.value" @more="past.loadMore()" />
            </UiAsync>
          </UiCard>
        </div>
      </div>
    </div>

    <OccurrenceDialogs :actions="actions" />
    <ScheduledSettleDialog v-if="shown?.plan" v-model:open="settleOpen" :item="shown" :plan="shown.plan" @settled="onSettled" @behind="onSettleBehind" />
    <UiConfirmDialog v-model:open="askOpen" :title="t('scheduled.remove.title', { title: isolate(shown?.title) })" :message="t(`scheduled.remove.${!shown?.can.settle_early ? 'text' : shown.kind === 'card_installment' ? 'text_card' : 'text_debt'}`)" :confirm-label="t('common.delete')" danger :pending="removing.pending.value" :error="removing.error.value" @confirm="remove" />
  </div>
</template>
