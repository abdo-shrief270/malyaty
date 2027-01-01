<script setup lang="ts">
import type { ReportFileFormat } from '../../../types/reports'

// The report somebody puts together, and the files of it. What was chosen is in the address (useCustomReport()).
const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
useHead({ title: () => t('reports.make.title') })

const root = ref<HTMLElement | null>(null)
usePageFocus(root)

const canView = computed(() => can('reports.view'))
const custom = useCustomReport()
const { report, question, problem, error, pending } = custom
const files = useReportExport()

const formats = ['pdf', 'xlsx', 'csv'] as const satisfies readonly ReportFileFormat[]
const status = computed(() => {
  if (files.making.value.length) return t('reports.make.file.making')
  return files.saved.value ? t('reports.make.file.saved', { name: isolate(files.saved.value) }) : ''
})
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="localePath('/app/reports')" :label="t('reports.title')" />
    <UiPageHeader :title="t('reports.make.title')">
      <template v-if="canView" #actions>
        <UiButton
          v-for="format in formats"
          :key="format"
          :variant="format === 'pdf' ? 'primary' : 'secondary'"
          icon="download"
          :loading="files.making.value.includes(format)"
          :disabled="!question || !!error"
          :aria-label="t('reports.make.file.save', { format: t(`reports.make.file.${format}`) })"
          :data-testid="`save-${format}`"
          @click="question && files.save(format, question)"
        >
          {{ t(`reports.make.file.${format}`) }}
        </UiButton>
      </template>
    </UiPageHeader>
    <SettingsNoAccess v-if="!canView" />
    <div v-else class="flex flex-col gap-[18px] lg:gap-[22px]">
      <p role="status" class="text-caption text-muted empty:hidden" data-testid="file-status">{{ status }}</p>
      <UiNotice v-if="files.problem.value" kind="danger" data-testid="file-problem">{{ files.problem.value }}</UiNotice>
      <CustomReportBar :of="custom" />
      <!-- Has the focus when a button in it goes away. -->
      <div id="report" tabindex="-1" class="outline-none">
        <ReportState v-if="!problem" :pending="pending" :error="error" @retry="custom.reload()" @clear="custom.filters.account = ''">
          <CustomReportLines v-if="report" :report="report" />
        </ReportState>
      </div>
    </div>
  </div>
</template>
