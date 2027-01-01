<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { DepartmentsSummary } from '../types/departments'

// What each department spent in a month, the largest first, each with its parts under it. `linked` leads to the list of them.
const props = withDefaults(defineProps<{ month: string; linked?: boolean }>(), { linked: false })

const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const summary = useRecord(async () => (await api.get<ApiData<DepartmentsSummary>>('/departments/summary', { query: budgetMonthDays(props.month) })).data)
watch(() => props.month, () => void summary.refresh())
defineExpose({ refresh: summary.refresh })

const shown = computed(() => summary.data.value)
const rows = computed(() => {
  const { departments, without } = shown.value ?? { departments: [], without: { amount: 0, currency: '' } }
  const largest = Math.max(without.amount, ...departments.map(({ amount }) => amount.amount))
  return [
    ...departments.map(({ department, amount }) => ({ id: department.id, name: department.name, isPart: !!department.parent_id, amount })),
    ...(without.amount ? [{ id: 'none', name: t('departments.without'), isPart: false, amount: without }] : []),
  ].map((row) => ({ ...row, share: departmentShare(row.amount.amount, largest) }))
})
/** With a single part its name says more than the rule. */
const about = computed(() => {
  const parts = (shown.value?.departments ?? []).filter(({ department }) => department.parent_id).map(({ department }) => department)
  if (parts.length !== 1) return parts.length ? t('departments.spending.parts') : undefined
  const parent = shown.value!.departments.find(({ department }) => department.id === parts[0]!.parent_id)
  return parent && t('departments.spending.part_of', { part: parts[0]!.name, parent: parent.department.name })
})
</script>

<template>
  <UiCard :title="t('departments.spending.title')" :description="about" data-testid="department-spending">
    <template v-if="linked" #action><UiButton variant="link" :to="localePath('/app/departments')" data-testid="to-departments">{{ t('departments.edit_all') }}</UiButton></template>
    <UiAsync :pending="summary.pending.value" :error="summary.error.value" :empty="!rows.length" :skeleton-count="3" @retry="summary.load()">
      <template #empty><p class="text-body text-muted">{{ t('departments.spending.empty') }}</p></template>
      <p v-if="summary.stale.value" role="alert" class="mb-2 flex flex-wrap items-center gap-x-2 text-caption text-muted">
        {{ t('contacts.stale') }}
        <UiButton variant="link" @click="summary.refresh()">{{ t('states.retry') }}</UiButton>
      </p>
      <ul>
        <li v-for="row in rows" :key="row.id" class="flex flex-col gap-1.5 py-2.5" :class="{ 'ps-[26px]': row.isPart }" :data-spending-id="row.id">
          <div class="flex flex-wrap items-baseline justify-between gap-x-3">
            <span class="min-w-0 text-body font-semibold break-words text-ink"><bdi>{{ row.name }}</bdi></span>
            <UiMoney class="text-body font-bold" :amount="row.amount.amount" :currency="row.amount.currency" />
          </div>
          <div class="h-2 overflow-hidden rounded-full bg-line" aria-hidden="true" data-testid="share" :data-share="row.share">
            <div class="h-full rounded-full" :class="row.isPart ? 'bg-primary/45' : row.id === 'none' ? 'bg-muted' : 'bg-primary'" :style="{ inlineSize: `${row.share}%` }" />
          </div>
        </li>
      </ul>
    </UiAsync>
  </UiCard>
</template>
