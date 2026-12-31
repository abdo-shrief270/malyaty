<script setup lang="ts">
import type { UpcomingData } from '../types/scheduled'

// The dashboard widget `upcoming`: what is late, due and coming within a month, and a way to say that it was paid.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()

const load = async () => {
  const { widgets } = await api.get<{ widgets: { key: string; data: UpcomingData | null }[] }>('/dashboard', { query: { keys: 'upcoming' } })
  const data = widgets[0]?.data
  if (!data) throw new Error('The dashboard has no data for this widget.')
  return data
}
const upcoming = useRecord(load)
const actions = useOccurrenceActions(upcoming.refresh)
const canAdd = computed(() => can('scheduled.create') && can('transactions.create'))
const more = computed(() => (upcoming.data.value ? upcoming.data.value.count - upcoming.data.value.occurrences.length : 0))
</script>

<template>
  <UiCard :title="t('scheduled.widget.title')" data-testid="upcoming">
    <template v-if="upcoming.data.value?.count" #action>
      <NuxtLink :to="localePath('/app/scheduled')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-all">{{ t('scheduled.widget.all') }}</NuxtLink>
    </template>
    <UiAsync :pending="upcoming.pending.value" :error="upcoming.error.value" :empty="!upcoming.data.value?.occurrences.length" @retry="upcoming.load()">
      <template #empty>
        <UiEmptyState :message="t('scheduled.widget.empty')" :action-label="canAdd ? t('scheduled.add') : undefined" :action-to="canAdd ? localePath('/app/scheduled/new') : undefined" />
      </template>
      <UiList>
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
