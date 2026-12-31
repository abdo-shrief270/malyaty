<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { WorkTime } from '../types/projects'

// The newest hours of a project, for who may see time entries (time_tracking.yaml).
const props = defineProps<{ projectId: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { duration, day, invoiceName } = useWorkText()

const time = useRecord(async () => (await api.get<ApiPage<WorkTime>>('/time-entries', { query: { limit: 3, filter: { project_id: props.projectId } } })).data)
</script>

<template>
  <UiCard :title="t('projects.time.title')" data-testid="project-time">
    <template v-if="time.data.value?.length" #action>
      <NuxtLink :to="localePath(`/app/time?project=${projectId}`)" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-all-time">{{ t('work.see_all') }}</NuxtLink>
    </template>
    <UiAsync :pending="time.pending.value" :error="time.error.value" :empty="!time.data.value?.length" :empty-message="t(can('time_tracking.create') ? 'projects.time.empty' : 'projects.time.empty_viewer')" @retry="time.load()">
      <UiList>
        <UiListRow v-for="entry in time.data.value" :key="entry.id">
          <template #title><bdi v-if="entry.note">{{ entry.note }}</bdi><template v-else>{{ t('projects.time.no_note') }}</template></template>
          <template #caption>{{ day(entry.worked_on) }}</template>
          <template #end>
            <div class="flex flex-col items-end">
              <span class="text-amount text-ink">{{ duration(entry.minutes) }}</span>
              <NuxtLink v-if="entry.invoice" :to="localePath(`/app/invoices/${entry.invoice.id}`)" class="touch-area text-caption text-primary hover:underline">{{ invoiceName(entry.invoice) }}</NuxtLink>
              <span v-else-if="!entry.billable" class="text-caption text-muted">{{ t('work.not_paid_for') }}</span>
            </div>
          </template>
        </UiListRow>
      </UiList>
    </UiAsync>
  </UiCard>
</template>
