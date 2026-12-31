<script setup lang="ts">
import type { PeoplePage } from '../types/people'
import type { PersonSide } from '../composables/usePeopleText'

// The dashboard widget `people_balances`: the people with the most open, both ways.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()

const people = useRecord(async () => {
  const { widgets } = await api.get<{ widgets: { key: string; data: PeoplePage | null }[] }>('/dashboard', { query: { keys: 'people_balances' } })
  // Null for who may not see what is owed.
  return { page: widgets[0]?.data ?? null }
})
const page = computed(() => people.data.value?.page ?? null)
const rows = computed<PersonSide[]>(() => (page.value?.data ?? []).flatMap((balance) => sidesOf(balance)).slice(0, 5))
const canLend = computed(() => can('people_ledger.create') && can('dues.create'))
</script>

<template>
  <UiCard :title="t('dashboard.widgets.people_balances')" data-testid="people-widget">
    <template v-if="rows.length" #action>
      <NuxtLink :to="localePath('/app/people')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-all-people">{{ t('work.see_all') }}</NuxtLink>
    </template>
    <UiAsync :pending="people.pending.value" :error="people.error.value" :empty="!rows.length" @retry="people.load()">
      <template #empty>
        <p v-if="!page" class="text-body text-muted" data-testid="people-unseen">{{ t('people.widget.unseen') }}</p>
        <UiEmptyState v-else :message="t('people.empty.all')" :action-label="canLend ? t('people.lend.open') : undefined" :action-to="canLend ? localePath('/app/people/lend') : undefined" />
      </template>
      <UiList><PersonRow v-for="row in rows" :key="`${row.person.id} ${row.direction}`" :row="row" signed /></UiList>
    </UiAsync>
  </UiCard>
</template>
