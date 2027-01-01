<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { BranchesSummary, Branch } from '../../../types/branches'

// The branches of a company and what came in and went out in each, in the month of the address; and what its departments spent, while
// that feature is on.
const { t } = useI18n()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { now, month } = useUnitMonth()
useHead({ title: () => t('branches.title') })

const canView = computed(() => can('branches.view'))
const canAdd = computed(() => canView.value && can('branches.create'))
const seesMoney = computed(() => can('transactions.view'))
const page = useRecord<{ all: Branch[]; summary: BranchesSummary | null } | null>(async () => {
  if (!canView.value) return null
  const [all, summary] = await Promise.all([api.get<ApiData<Branch[]>>('/branches'), seesMoney.value ? api.get<ApiData<BranchesSummary>>('/branches/summary', { query: budgetMonthDays(month.value) }) : null])
  return { all: all.data, summary: summary?.data ?? null }
})
watch(month, () => void page.refresh())
const all = computed(() => page.data.value?.all ?? [])
const summary = computed(() => page.data.value?.summary ?? null)
const cards = computed(() => summary.value?.branches ?? all.value.filter((branch) => !branch.is_archived).map((branch) => ({ branch, flow: null })))
const without = computed(() => (summary.value && (summary.value.without.in.amount || summary.value.without.out.amount) ? summary.value.without : null))

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
async function retry(): Promise<void> {
  await page.load()
  await giveFocusBack()
}

// --- add, change, archive, delete -------------------------------------------------------------------------------------------
const formOpen = ref(false)
const askOpen = ref(false)
const asking = ref<'archive' | 'remove'>('archive')
const chosen = shallowRef<Branch | null>(null)
// What somebody used may be gone when a dialog closes, and again when the changed list arrives.
const keepPlace = () => keepFocusOn(`[data-branch-id="${chosen.value?.id ?? ''}"] button`, '[data-testid="add-branch"]', '[data-branch-id] button')
watch([formOpen, askOpen], (isOpen) => {
  if (!isOpen.includes(true)) void keepPlace()
})
watch(page.data, (_, before) => {
  if (before && !formOpen.value && !askOpen.value) void keepPlace()
})
function edit(branch: Branch | null): void {
  chosen.value = branch
  formOpen.value = true
}
function question(what: 'archive' | 'remove', branch = chosen.value): void {
  chosen.value = branch
  asking.value = what
  askOpen.value = true
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <template v-if="!canView">
      <UiPageHeader :title="t('branches.title')" />
      <SettingsNoAccess />
    </template>
    <div v-else class="flex flex-col gap-[22px]">
      <UiPageHeader :title="t('branches.title')" class="mb-0!">
        <template #actions>
          <BudgetMonthNav v-if="seesMoney" :month="month" :now="now" path="/app/branches" :ahead="0" />
          <UiButton v-if="canAdd" icon="plus" data-testid="add-branch" @click="edit(null)">{{ t('branches.add') }}</UiButton>
        </template>
      </UiPageHeader>
      <UiSkeleton v-if="page.pending.value" shape="card" />
      <UiErrorState v-else-if="page.error.value || !page.data.value" :error="page.error.value" @retry="retry" />
      <template v-else>
        <UiNotice v-if="page.stale.value" kind="attention" data-testid="stale">
          {{ t('contacts.stale') }}
          <template #action><UiButton variant="secondary" size="sm" @click="page.refresh()">{{ t('states.retry') }}</UiButton></template>
        </UiNotice>
        <UiCard v-if="!cards.length"><UiEmptyState :message="t(canAdd ? 'branches.empty' : 'branches.empty_viewer')" :action-label="canAdd ? t('branches.add') : undefined" @action="edit(null)" /></UiCard>
        <div v-else class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,300px),1fr))] gap-4" data-testid="branches">
          <BranchCard v-for="{ branch, flow } in cards" :key="branch.id" :branch="branch" :flow="flow" @more="edit(branch)" />
        </div>
        <p v-if="without && cards.length" class="flex flex-wrap gap-x-4 text-body text-muted" data-testid="without-branch">
          {{ t('branches.without') }}
          <span v-for="key in ['in', 'out'] as const" :key="key">{{ t(`branches.flow.${key}`) }} <UiMoney :amount="without[key].amount" :currency="without[key].currency" class="font-semibold" /></span>
        </p>
      </template>
      <DepartmentSpending v-if="seesMoney && can('departments.view')" :month="month" linked />
      <UnitArchive unit="branches" :items="all.filter((branch) => branch.is_archived)" @changed="page.refresh()" @remove="(id) => question('remove', all.find((branch) => branch.id === id))" />
      <BranchDialog v-model:open="formOpen" :branch="chosen" :branches="all" @saved="page.refresh()" @behind="page.refresh()" @archive="question('archive')" @remove="question('remove')" />
      <UnitQuestion v-model:open="askOpen" unit="branches" :target="chosen" :asking="asking" @changed="page.refresh()" />
    </div>
  </div>
</template>
