<script setup lang="ts">
import { RefreshCw } from '@lucide/vue'
import type { SystemReport } from '../../types/operations'
import type { ApiData } from '~/types/api'

// How the platform itself is doing (GET /admin/system), and the background tasks that failed. They are two questions: one that
// is not answered leaves the other.
const { t } = useI18n()
const api = useAdminApi()
const labels = useAdminLabels()

useHead({ title: () => t('admin.nav.system') })
registerIcons({ 'refresh-cw': RefreshCw })

const report = useRecord(async () => (await api.get<ApiData<SystemReport>>('/system')).data)
const failedTasks = useTemplateRef<{ reload: () => Promise<void> }>('failedTasks')

// "Just now" is true for a minute.
const isFresh = ref(true)
let timer: number | undefined
watch(report.data, () => {
  isFresh.value = true
  window.clearTimeout(timer)
  timer = window.setTimeout(() => (isFresh.value = false), 60_000)
})
onBeforeUnmount(() => window.clearTimeout(timer))
const checked = computed(() => {
  const at = report.data.value?.checked_at
  if (!at) return report.pending.value ? t('operations.checking') : undefined
  return isFresh.value && !report.stale.value ? t('operations.checked_now') : t('operations.checked', { when: labels.recent(at) })
})

const checking = ref(false)
async function check(): Promise<void> {
  checking.value = true
  await Promise.all([report.refresh(), failedTasks.value?.reload()])
  checking.value = false
  await keepFocus('[data-testid="check-again"]')
}
</script>

<template>
  <div class="flex flex-col gap-[22px]">
    <UiPageHeader :title="t('admin.nav.system')" :caption="checked" class="!mb-0">
      <template #actions><UiButton variant="secondary" icon="refresh-cw" :loading="checking" data-testid="check-again" @click="check">{{ t('operations.check_again') }}</UiButton></template>
    </UiPageHeader>
    <UiNotice v-if="report.stale.value" kind="attention" data-testid="stale">{{ t('operations.stale') }}</UiNotice>

    <UiSkeleton v-if="report.pending.value" shape="tiles" :count="4" />
    <div v-else-if="report.error.value || !report.data.value" class="rounded-card bg-surface px-5 py-3" data-testid="report-error"><UiErrorState :error="report.error.value" @retry="report.load()" /></div>
    <SystemTiles v-else :report="report.data.value" />

    <div class="grid items-start gap-[22px] xl:grid-cols-2">
      <div v-if="!report.error.value" class="min-w-0">
        <UiSkeleton v-if="!report.data.value" :count="6" />
        <SystemServices v-else :report="report.data.value" />
      </div>
      <div class="flex min-w-0 flex-col gap-[22px]">
        <SystemFailedTasks ref="failedTasks" @changed="report.refresh()" />
        <SystemTimed v-if="report.data.value" :tasks="report.data.value.timed" />
      </div>
    </div>
  </div>
</template>
