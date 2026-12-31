<script setup lang="ts">
import type { UnbilledProject } from '../utils/time'

// Opens a new invoice with the hours that are on none yet. An invoice is for one client, so with hours of several projects
// it asks which.
const props = defineProps<{ minutes: number; projectId?: string }>()

const { t } = useI18n()
const localePath = useLocalePath()
const toasts = useToasts()
const describe = useApiErrorMessage()
const stillHere = useStillHere()
const { duration } = useWorkText()
const { unbilled } = useTimeTotals()

const isLoading = ref(false)
const open = ref(false)
const projects = shallowRef<UnbilledProject[]>([])
const to = (project: string): string => localePath(`/app/invoices/new?project=${project}&hours=all`)

async function start(): Promise<void> {
  if (props.projectId) return void (await navigateTo(to(props.projectId)))
  isLoading.value = true
  try {
    const found = unbilledByProject(await unbilled())
    if (!stillHere()) return
    projects.value = found
    if (found.length === 1) await navigateTo(to(found[0]!.id))
    else open.value = true
  } catch (cause) {
    if (stillHere()) toasts.error(describe(cause))
  } finally {
    isLoading.value = false
  }
}
</script>

<template>
  <span>
    <UiButton variant="soft" size="sm" icon="file-plus" :loading="isLoading" data-testid="invoice-hours" @click="start">{{ t('time.invoice', { time: duration(minutes) }) }}</UiButton>
    <UiDialog v-model:open="open" :title="t('time.which.title')" :description="t(projects.length ? 'time.which.text' : 'time.which.none')">
      <UiList v-if="open && projects.length">
        <li v-for="project in projects" :key="project.id">
          <NuxtLink :to="to(project.id)" class="flex min-h-14 items-center justify-between gap-4 py-2 text-row text-ink hover:text-primary" :data-invoice-project="project.id">
            <bdi class="min-w-0 break-words">{{ project.name }}</bdi><span class="text-amount whitespace-nowrap">{{ duration(project.minutes) }}</span>
          </NuxtLink>
        </li>
      </UiList>
      <template #actions><UiButton variant="secondary" size="sm" @click="open = false">{{ t('common.cancel') }}</UiButton></template>
    </UiDialog>
  </span>
</template>
