<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Department } from '../../../types/departments'

// The departments of a company, each with its parts, to add and change them; and what they spent in the month of the address.
const { t } = useI18n()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { now, month } = useUnitMonth()
useHead({ title: () => t('departments.title') })

const canView = computed(() => can('departments.view'))
const canAdd = computed(() => canView.value && can('departments.create'))
const seesMoney = computed(() => can('transactions.view'))
const page = useRecord<Department[] | null>(async () => (canView.value ? (await api.get<ApiData<Department[]>>('/departments')).data : null))
const all = computed(() => page.data.value ?? [])
const active = computed(() => all.value.filter((one) => !one.is_archived))
const spending = useTemplateRef<{ refresh: () => Promise<void> }>('spending')
function refresh(): void {
  void page.refresh()
  void spending.value?.refresh()
}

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
const chosen = shallowRef<Department | null>(null)
// What somebody used may be gone when a dialog closes, and again when the changed list arrives.
const keepPlace = () => keepFocusOn(`[data-department-id="${chosen.value?.id ?? ''}"] button`, '[data-testid="add-department"]', '[data-department-id] button')
watch([formOpen, askOpen], (isOpen) => {
  if (!isOpen.includes(true)) void keepPlace()
})
watch(page.data, (_, before) => {
  if (before && !formOpen.value && !askOpen.value) void keepPlace()
})
function edit(department: Department | null): void {
  chosen.value = department
  formOpen.value = true
}
function question(what: 'archive' | 'remove', department = chosen.value): void {
  chosen.value = department
  asking.value = what
  askOpen.value = true
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <template v-if="!canView">
      <UiPageHeader :title="t('departments.title')" />
      <SettingsNoAccess />
    </template>
    <div v-else class="flex flex-col gap-[22px]">
      <UiPageHeader :title="t('departments.title')" class="mb-0!">
        <template #actions>
          <BudgetMonthNav v-if="seesMoney" :month="month" :now="now" path="/app/departments" :ahead="0" />
          <UiButton v-if="canAdd" icon="plus" data-testid="add-department" @click="edit(null)">{{ t('departments.add') }}</UiButton>
        </template>
      </UiPageHeader>
      <UiSkeleton v-if="page.pending.value" shape="card" />
      <UiErrorState v-else-if="page.error.value || !page.data.value" :error="page.error.value" @retry="retry" />
      <template v-else>
        <UiNotice v-if="page.stale.value" kind="attention" data-testid="stale">
          {{ t('contacts.stale') }}
          <template #action><UiButton variant="secondary" size="sm" @click="page.refresh()">{{ t('states.retry') }}</UiButton></template>
        </UiNotice>
        <UiCard>
          <UiEmptyState v-if="!active.length" :message="t(canAdd ? 'departments.empty' : 'departments.empty_viewer')" :action-label="canAdd ? t('departments.add') : undefined" @action="edit(null)" />
          <ul v-else class="divide-y divide-line" data-testid="departments">
            <li v-for="one in active" :key="one.id" class="flex min-h-14 flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2" :class="{ 'ps-[26px]': one.parent_id }" :data-department-id="one.id">
              <p class="min-w-0 flex-1 break-words text-ink" :class="one.parent_id ? 'text-body' : 'text-row'"><bdi>{{ one.name }}</bdi></p>
              <UiButton v-if="one.can.update" variant="secondary" size="sm" :aria-label="t('departments.edit_of', { name: one.name })" data-testid="department-edit" @click="edit(one)">{{ t('common.edit') }}</UiButton>
              <!-- Who may change it finds "delete" in the form. -->
              <UiButton v-else-if="one.can.delete" variant="secondary" size="sm" :aria-label="t('branches.remove.of', { name: one.name })" data-testid="department-remove" @click="question('remove', one)">{{ t('common.delete') }}</UiButton>
            </li>
          </ul>
        </UiCard>
      </template>
      <DepartmentSpending v-if="seesMoney" ref="spending" :month="month" />
      <UnitArchive unit="departments" :items="all.filter((one) => one.is_archived)" @changed="refresh" @remove="(id) => question('remove', all.find((one) => one.id === id))" />
      <DepartmentDialog v-model:open="formOpen" :department="chosen" :departments="all" @saved="refresh" @behind="refresh" @archive="question('archive')" @remove="question('remove')" />
      <UnitQuestion v-model:open="askOpen" unit="departments" :target="chosen" :asking="asking" @changed="refresh" />
    </div>
  </div>
</template>
