<script setup lang="ts">
import type { ActiveProjectsData, Project } from '../types/projects'

// The dashboard widget `projects_active`: what is being worked on, and how far it is paid.
defineProps<{ widgetKey?: string; size?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { counted, money } = useWorkText()

const projects = useRecord(async () => {
  const { widgets } = await api.get<{ widgets: { key: string; data: ActiveProjectsData | null }[] }>('/dashboard', { query: { keys: 'projects_active' } })
  const data = widgets[0]?.data
  if (!data) throw new Error('The dashboard has no data for this widget.')
  return data
})
const shown = computed(() => projects.data.value?.data ?? [])

const progressOf = ({ milestone_counts: stages, contract_amount: price, amounts }: Project): number => (stages.total ? percentOf(stages.paid, stages.total) : price ? percentOf(amounts.paid.amount, price.amount) : 0)
/** The best that can be said about it in a few words. */
function aboutOf({ milestone_counts: stages, hourly_rate: rate, billing_type: billing, contract_amount: price, amounts }: Project): string {
  if (stages.total) return counted('projects.widget.stages', stages.paid, { total: String(stages.total) })
  if (billing === 'hourly' && rate) return t('projects.widget.hourly', { amount: money(rate) })
  return price ? t('projects.widget.paid_of', { paid: money(amounts.paid), amount: money(price) }) : t('projects.widget.no_price')
}
const hasBar = ({ milestone_counts: stages, contract_amount: price }: Project): boolean => stages.total > 0 || !!price
</script>

<template>
  <UiCard :title="t('projects.widget.title')" data-testid="projects-widget">
    <template v-if="shown.length" #action>
      <NuxtLink :to="localePath('/app/projects')" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-all-projects">{{ t('work.see_all') }}</NuxtLink>
    </template>
    <UiAsync :pending="projects.pending.value" :error="projects.error.value" :empty="!shown.length" @retry="projects.load()">
      <template #empty>
        <UiEmptyState :message="t('projects.widget.empty')" :action-label="can('projects.create') ? t('projects.add') : undefined" :action-to="can('projects.create') ? localePath('/app/projects/new') : undefined" />
      </template>
      <UiList>
        <li v-for="project in shown" :key="project.id" class="flex min-h-[68px] items-center justify-between gap-4 py-3" :data-project-id="project.id">
          <div class="min-w-0">
            <NuxtLink :to="localePath(`/app/projects/${project.id}`)" class="-my-2 inline-flex min-h-11 max-w-full items-center text-row text-ink hover:text-primary"><bdi class="min-w-0 break-words">{{ project.name }}</bdi></NuxtLink>
            <p class="text-caption break-words text-muted"><bdi>{{ project.contact.name }}</bdi></p>
          </div>
          <div class="max-w-1/2 text-end">
            <p class="text-button text-ink">{{ aboutOf(project) }}</p>
            <WorkProgress v-if="hasBar(project)" plain :percent="progressOf(project)" class="mt-1.5" />
          </div>
        </li>
      </UiList>
    </UiAsync>
  </UiCard>
</template>
