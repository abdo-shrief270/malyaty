<script setup lang="ts">
// Where the money went, month by month, and what the accounts had (packages/contracts/openapi/reports.yaml). View, period and
// filters are in the address (useReportFilters()); every number is the API's.
const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()

useHead({ title: () => t('reports.title') })

const root = ref<HTMLElement | null>(null)
usePageFocus(root)

const canView = computed(() => can('reports.view'))
const filters = useReportFilters()
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiPageHeader :title="t('reports.title')">
      <template v-if="canView" #actions>
        <UiButton variant="secondary" :to="localePath('/app/reports/make')" data-testid="make-report">{{ t('reports.make.title') }}</UiButton>
      </template>
    </UiPageHeader>
    <SettingsNoAccess v-if="!canView" />
    <div v-else class="flex flex-col gap-[18px] lg:gap-[22px]">
      <ReportTabs :of="filters" />
      <ReportBar :of="filters" />
      <!-- Has the focus when a button in it goes away. -->
      <div id="report" tabindex="-1" class="outline-none" :data-view="filters.view.value">
        <p v-if="filters.problem.value" class="text-body text-muted" data-testid="choose-days">{{ t(`reports.period.${filters.problem.value}`, { years: MAX_REPORT_YEARS }) }}</p>
        <ReportByCategory v-else-if="filters.view.value === 'by-category'" :of="filters" />
        <ReportTrend v-else-if="filters.view.value === 'trend'" :of="filters" />
        <ReportCashFlow v-else :of="filters" />
      </div>
    </div>
  </div>
</template>
