<script setup lang="ts">
import type { ScheduledOccurrence, UpcomingData } from '../types/scheduled'

// The dashboard widget `upcoming`: what is late, due and coming within a month, and a way to say that it was paid. Where the
// member sees the forecast, its next movements are here instead, also those of cards, dues and goals, in and out; what waits
// for them keeps its buttons.
defineProps<{ widgetKey?: string; size?: string }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can, capabilities } = useCapabilities()

const load = async () => {
  const { widgets } = await api.get<{ widgets: { key: string; data: UpcomingData | null }[] }>('/dashboard', { query: { keys: 'upcoming' } })
  const data = widgets[0]?.data
  if (!data) throw new Error('The dashboard has no data for this widget.')
  return data
}
const upcoming = useRecord(load)
const hasForecast = computed(() => can('forecast.view') && can('accounts.view'))
const safe = useSafeToSpend(() => hasForecast.value)
const actions = useOccurrenceActions(async () => {
  await Promise.all([upcoming.refresh(), hasForecast.value ? safe.refresh() : undefined])
})
const canAdd = computed(() => can('scheduled.create') && can('transactions.create'))
const more = computed(() => (upcoming.data.value && !hasForecast.value ? upcoming.data.value.count - upcoming.data.value.occurrences.length : 0))

const movements = computed(() => (hasForecast.value ? (safe.data.value?.coming_up ?? []) : []))
/** What waits for the member; without an answer there are only no buttons. */
const waiting = computed(() => new Map((upcoming.data.value?.occurrences ?? []).filter(isWaitingForYou).flatMap((occurrence) => [[occurrence.id, occurrence] as const, ...(occurrence.transaction ? [[occurrence.transaction.id, occurrence] as const] : [])])))
/** Once its day has come the forecast has the transaction that waits, and no longer the day. */
const waitingOf = (record: { type: string; id: string }) => (record.type === 'scheduled_occurrence' || record.type === 'transaction' ? (waiting.value.get(record.id) ?? null) : null)
const pending = computed(() => (hasForecast.value ? safe.pending.value : upcoming.pending.value))
const error = computed(() => (hasForecast.value ? safe.error.value : upcoming.error.value))
const isEmpty = computed(() => (hasForecast.value ? !movements.value.length : !upcoming.data.value?.occurrences.length))

const calendar = computed(() => capabilities.value?.nav.find((entry) => entry.key === 'calendar'))
const all = computed(() => (calendar.value ? { to: calendar.value.route, text: t('calendar.title') } : { to: '/app/scheduled', text: t('scheduled.widget.all') }))
const about = (action: string, { item, due_on: day }: ScheduledOccurrence): string => t('scheduled.action_of', { action, title: isolate(item.title), date: formatDate(day, locale.value) })

async function retry(): Promise<void> {
  await Promise.all([upcoming.error.value ? upcoming.load() : undefined, hasForecast.value ? safe.retry() : undefined])
}
</script>

<template>
  <UiCard :title="t('scheduled.widget.title')" data-testid="upcoming">
    <template v-if="!isEmpty" #action>
      <NuxtLink :to="localePath(all.to)" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-all">{{ all.text }}</NuxtLink>
    </template>
    <UiAsync :pending="pending" :error="error" :empty="isEmpty" @retry="retry">
      <template #empty>
        <UiEmptyState :message="t('scheduled.widget.empty')" :action-label="canAdd ? t('scheduled.add') : undefined" :action-to="canAdd ? localePath('/app/scheduled/new') : undefined" />
      </template>
      <UiList v-if="hasForecast">
        <ForecastMovementRow v-for="movement in movements" :key="`${movement.record.type} ${movement.record.id} ${movement.planned_on}`" :movement="movement">
          <template v-if="waitingOf(movement.record)" #actions>
            <UiButton v-if="waitingOf(movement.record)!.can.confirm" variant="secondary" size="sm" :aria-label="about(t(`scheduled.confirm.${waitingOf(movement.record)!.item.direction}.action`), waitingOf(movement.record)!)" data-testid="occurrence-confirm" @click="actions.confirm(waitingOf(movement.record)!)">{{ t(`scheduled.confirm.${waitingOf(movement.record)!.item.direction}.action`) }}</UiButton>
            <UiButton v-if="waitingOf(movement.record)!.can.skip" variant="secondary" size="sm" :aria-label="about(t('scheduled.skip.action'), waitingOf(movement.record)!)" data-testid="occurrence-skip" @click="actions.skip(waitingOf(movement.record)!)">{{ t('scheduled.skip.action') }}</UiButton>
          </template>
        </ForecastMovementRow>
      </UiList>
      <UiList v-else>
        <OccurrenceRow
          v-for="occurrence in upcoming.data.value?.occurrences"
          :key="occurrence.id"
          :occurrence="occurrence"
          :actions="isWaitingForYou(occurrence) ? 'all' : 'none'"
          @confirm="actions.confirm(occurrence)"
          @skip="actions.skip(occurrence)"
        />
      </UiList>
      <p v-if="more > 0" class="pt-2 text-caption text-muted" data-testid="upcoming-more">{{ t('scheduled.widget.more', { count: more }) }}</p>
    </UiAsync>
    <OccurrenceDialogs :actions="actions" />
  </UiCard>
</template>
