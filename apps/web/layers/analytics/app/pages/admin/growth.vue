<script setup lang="ts">
import type { AdminModulesResult } from '#layers/admin/app/types/admin'
import type { ApiData } from '~/types/api'
import type { Growth, GrowthStep } from '../../types/analytics'

// How many people sign up, how far they get, what they use and who comes back (GET /admin/growth). The range and the type of
// account are in the address.
const { t } = useI18n()
const api = useAdminApi()
const labels = useAdminLabels()
const { has } = useAdminSections()

useHead({ title: () => t('admin.nav.growth') })

const TYPES = ['all', 'personal', 'freelance'] as const
const { filters } = useQueryFilters(['days', 'account_type'])
const range = useAdminRange(filters)
const type = computed<string>({ get: () => oneOf(filters.account_type, TYPES) ?? 'all', set: (value) => (filters.account_type = value === 'all' ? '' : value) })
const types = computed(() => TYPES.map((value) => ({ value, label: t(`analytics.growth.types.${value}`) })))

const growth = useLoad(async () => (await api.get<ApiData<Growth>>('/growth', { query: { days: range.days.value, account_type: type.value } })).data, { watch: [() => `${range.days.value} ${type.value}`] })
// The answer has only what somebody used. Which modules there are is asked beside it; without that the list is shorter.
const modules = useLoad(async () => (await api.get<AdminModulesResult>('/modules')).data, { immediate: has('modules') })

const signups = computed(() => t('analytics.growth.in_last', { count: labels.count(growth.data.value?.users.new ?? 0), range: range.name.value }))

const share = (count: number, whole: number): number => (whole ? Math.round((count / whole) * 100) : 0)

// --- how far they get -------------------------------------------------------------------------------------------------
/** Nobody can have come back a week after they signed up when the range itself is a week. */
const isTooSoon = (key: GrowthStep): boolean => key === 'came_back' && range.days.value === 7
const steps = computed(() => {
  const all = growth.data.value?.steps ?? []
  const joined = all[0]?.count ?? 0
  return all.map(({ key, count }) => ({
    key,
    name: t(`analytics.growth.steps.${key}`),
    value: isTooSoon(key) ? t('analytics.growth.not_yet') : labels.count(count),
    percent: isTooSoon(key) ? null : share(count, joined),
    note: isTooSoon(key) ? undefined : labels.percent(share(count, joined)),
  }))
})
/** Before which step most of them stop, if it is one alone. Coming back is none: some of them signed up less than a week ago. */
const stop = computed(() => {
  const all = (growth.data.value?.steps ?? []).filter((step) => step.key !== 'came_back')
  const losses = all.slice(1).map((step, index) => ({ key: step.key, count: all[index]!.count - step.count }))
  const most = Math.max(0, ...losses.map((loss) => loss.count))
  const [worst, another] = losses.filter((loss) => loss.count === most)
  return most && worst && !another ? `${t(`analytics.growth.stop_before.${worst.key}`)}: ${labels.plural('analytics.growth.count_people', most)}` : undefined
})

// --- what they use ----------------------------------------------------------------------------------------------------
const week = computed(() => growth.data.value?.active.week ?? 0)
const uses = computed(() => {
  const used = growth.data.value?.modules ?? []
  const unused = (modules.data.value ?? []).filter((module) => !used.some((item) => item.key === module.key)).map((module) => ({ key: module.key, people: 0 }))
  return [...used, ...unused].map(({ key, people }) => ({ key, name: labels.moduleName(key), value: labels.count(people), percent: share(people, week.value), note: labels.percent(share(people, week.value)) }))
})
</script>

<template>
  <div class="flex flex-col gap-[22px]">
    <UiPageHeader :title="t('admin.nav.growth')" class="!mb-0">
      <template #actions><AdminChips v-model="range.chosen.value" :label="t('admin.range.label')" name="range" :options="range.options.value" /></template>
    </UiPageHeader>
    <AdminChips v-model="type" :label="t('analytics.growth.types.label')" name="account-type" :options="types" />

    <UiAsync :pending="growth.pending.value" :error="growth.error.value" @retry="growth.reload()">
      <template #loading>
        <UiSkeleton shape="card" />
        <UiSkeleton shape="card" />
      </template>
      <template v-if="growth.data.value">
        <UiCard :title="t('analytics.growth.signups')" :description="signups">
          <SignupsChart :days="growth.data.value.signups" />
        </UiCard>

        <div class="grid items-start gap-[22px] xl:grid-cols-2">
          <UiCard :title="t('analytics.growth.steps_title')" :description="stop">
            <UiEmptyState v-if="!steps[0] || !growth.data.value.steps[0]?.count" :message="t('analytics.growth.no_signups')" />
            <AdminBars v-else :rows="steps" data-testid="steps" />
          </UiCard>
          <UiCard :title="t('analytics.growth.uses')" :description="t('analytics.growth.uses_of', { count: labels.count(week) })">
            <UiEmptyState v-if="!uses.length" :message="t('analytics.growth.no_uses')" />
            <AdminBars v-else :rows="uses" data-testid="uses" />
          </UiCard>
        </div>

        <UiCard :title="t('analytics.growth.retention')" :description="t('analytics.growth.retention_text')">
          <UiEmptyState v-if="!growth.data.value.retention.length" :message="t('analytics.growth.no_retention')" />
          <RetentionTable v-else :weeks="growth.data.value.retention" />
        </UiCard>
      </template>
    </UiAsync>
    <p class="text-caption text-muted">{{ t('analytics.growth.privacy') }}</p>
  </div>
</template>
