<script setup lang="ts">
import type { TagSummary } from '#layers/categories/app/types/categories'
import type { ContactSummary } from '#layers/contacts/app/types/contacts'
import type { TransactionType } from '../types/transactions'
import type { TransactionFilter, TransactionFilters } from '../composables/useTransactionFilters'

// The search and the filters of the list (useTransactionFilters()). What is typed a character at a time is taken over
// after a pause.
const props = defineProps<{ of: TransactionFilters }>()
const emit = defineEmits<{ clear: [] }>()

const { t } = useI18n()
const { can, capabilities } = useCapabilities()
const accounts = useAccounts()
const categories = useCategories()
const names = useNamesOf()
const id = useId()

const { filters, search, type, status, uncategorised, moreCount, isFiltered, amountCurrency, clearings } = props.of
const seesCategories = computed(() => can('categories.view'))
const isOpen = ref(moreCount.value > 0)
onMounted(() => {
  void accounts.load()
  if (seesCategories.value) void categories.load()
})

// --- typed bit by bit -------------------------------------------------------------------------------------------------
const timers = new Set<number>()
function typed<T>(key: TransactionFilter, read: (value: string) => T, write: (value: T) => string | null) {
  const value = ref(read(filters[key])) as Ref<T>
  let timer: number | undefined
  watch(value, (now) => {
    window.clearTimeout(timer)
    const text = write(now)
    if (text === null || text === filters[key]) return
    timer = window.setTimeout(() => (filters[key] = text), 400)
    timers.add(timer)
  })
  watch(
    () => filters[key],
    (now) => {
      if (write(value.value) === now) return
      window.clearTimeout(timer)
      value.value = read(now)
    },
  )
  // Cleared before the pause was over: the address never had it, so it does not say that it is gone.
  watch(clearings, () => {
    window.clearTimeout(timer)
    value.value = read('')
  })
  return value
}
onBeforeUnmount(() => timers.forEach((timer) => window.clearTimeout(timer)))

const dayOf = (value: string): string => (isEntryDay(value) ? value : '')
// A day is typed a digit at a time, and passes through the year 0002.
const writeDay = (value: string): string | null => (!value || isEntryDay(value) ? value : null)
const from = typed('from', dayOf, writeDay)
const to = typed('to', dayOf, writeDay)
const units = (value: string): number | null => (/^\d{1,15}$/.test(value) ? Number(value) : null)
const writeUnits = (value: number | null): string => (value === null ? '' : String(value))
const min = typed('min', units, writeUnits)
const max = typed('max', units, writeUnits)
const endsBefore = computed(() => !!from.value && !!to.value && to.value < from.value)
const isLess = computed(() => min.value !== null && max.value !== null && max.value < min.value)

// --- records whose id is in the address ---------------------------------------------------------------------------------
const contact = shallowRef<ContactSummary | null>(null)
const project = shallowRef<{ id: string; name: string } | null>(null)
const costCenter = shallowRef<{ id: string; name: string } | null>(null)
const tags = shallowRef<TagSummary[]>([])
async function name(key: 'contact' | 'project' | 'cost_center' | 'tag', find: (id: string) => Promise<{ id: string; name: string } | null>, put: (item: { id: string; name: string } | null) => void): Promise<void> {
  const wanted = filters[key]
  put(null)
  if (!wanted) return
  const found = await find(wanted)
  if (filters[key] === wanted) put(found ?? { id: wanted, name: t('transactions.filter.unknown') })
}
watch(
  () => filters.contact,
  (now) => now !== (contact.value?.id ?? '') && void name('contact', names.contact, (item) => (contact.value = item)),
  { immediate: true },
)
watch(
  () => filters.project,
  (now) => now !== (project.value?.id ?? '') && void name('project', names.project, (item) => (project.value = item)),
  { immediate: true },
)
watch(
  () => filters.cost_center,
  (now) => now !== (costCenter.value?.id ?? '') && void name('cost_center', names.costCenter, (item) => (costCenter.value = item)),
  { immediate: true },
)
watch(
  () => filters.tag,
  (now) => now !== (tags.value[0]?.id ?? '') && void name('tag', names.tag, (item) => (tags.value = item ? [item] : [])),
  { immediate: true },
)
function setContact(item: ContactSummary | null): void {
  contact.value = item
  filters.contact = item?.id ?? ''
}
function setProject(item: { id: string; name: string } | null): void {
  project.value = item
  filters.project = item?.id ?? ''
}
function setCostCenter(item: { id: string; name: string } | null): void {
  costCenter.value = item
  filters.cost_center = item?.id ?? ''
}
/** One at a time: the last one chosen. */
function setTag(items: TagSummary[]): void {
  tags.value = items.slice(-1)
  filters.tag = tags.value[0]?.id ?? ''
}

// --- choices ----------------------------------------------------------------------------------------------------------
function setType(value: TransactionType): void {
  const now = type.value === value ? '' : value
  filters.type = now
  if (now && now !== categories.find(filters.category)?.kind) filters.category = ''
  // A transfer is for nothing in particular.
  if (now === 'transfer') filters.uncategorised = ''
}
function setUncategorised(): void {
  filters.uncategorised = uncategorised.value ? '' : 'true'
  filters.category = ''
}
const kinds = computed(() => (type.value === 'transfer' ? [] : type.value ? [type.value] : (['expense', 'income'] as const)))
const categoryOf = (kind: string): string | null => (categories.find(filters.category)?.kind === kind ? filters.category : null)
function setCategory(value: string | null): void {
  filters.category = value ?? ''
  if (value) filters.uncategorised = ''
}
const statuses = computed(() => transactionStatuses.map((value) => ({ value, label: t(`transactions.statuses.${value}`) })))
const currencies = computed(() => {
  const codes = new Set([capabilities.value?.workspace.base_currency ?? 'EGP', ...(accounts.list.value ?? []).map((account) => account.currency), ...(filters.currency ? [filters.currency] : [])])
  return [...codes].map((value) => ({ value, label: value }))
})

const dayClasses = 'min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink'
</script>

<template>
  <div class="flex flex-col gap-3" role="search" :aria-label="t('transactions.filter.label')">
    <UiInput v-model="search" type="search" :label="t('transactions.filter.search')" hide-label :placeholder="t('transactions.filter.search')" name="search" autocomplete="off" :maxlength="100" />
    <div class="flex flex-wrap items-center gap-2">
      <CategoryFilterChip v-for="value in transactionTypes" :key="value" :label="t(`transactions.types.${value}`)" :pressed="type === value" :data-type="value" @click="setType(value)" />
      <CategoryFilterChip v-if="type !== 'transfer' && seesCategories" :label="t('transactions.no_category')" :pressed="uncategorised" data-testid="uncategorised" @click="setUncategorised" />
      <div class="min-w-40 flex-1 sm:max-w-56">
        <UiSelect :model-value="status ?? ''" :label="t('transactions.filter.status')" hide-label :options="statuses" :placeholder="t('transactions.filter.any_status')" name="status" @update:model-value="(value: string) => (filters.status = value)" />
      </div>
      <UiButton variant="secondary" size="sm" icon="filter" :aria-expanded="isOpen" :aria-controls="`${id}-more`" data-testid="more-filters" @click="isOpen = !isOpen">{{ moreCount ? t('transactions.filter.more_count', { count: moreCount }) : t('transactions.filter.more') }}</UiButton>
      <UiButton v-if="isFiltered" variant="link" data-testid="clear-filters" @click="emit('clear')">{{ t('transactions.filter.clear') }}</UiButton>
    </div>
    <div v-show="isOpen" :id="`${id}-more`" class="grid items-start gap-3 rounded-tile bg-ground p-4 sm:grid-cols-2 lg:grid-cols-3" data-testid="filters">
      <AccountPicker :model-value="filters.account || null" :label="t('transactions.form.account')" @update:model-value="(value) => (filters.account = value ?? '')" />
      <template v-if="seesCategories">
        <CategoryPicker v-for="kind in kinds" :key="kind" :model-value="categoryOf(kind)" :kind="kind" :create="false" :label="t(kinds.length > 1 ? `transactions.filter.category_${kind}` : 'transactions.form.category')" @update:model-value="setCategory" />
        <TagPicker :model-value="tags" :create="false" :label="t('transactions.filter.tag')" @update:model-value="setTag" />
      </template>
      <ContactPicker v-if="can('contacts.view')" :model-value="contact" :create="false" :label="t('transactions.form.contact')" @update:model-value="setContact" />
      <ProjectPicker v-if="can('projects.view')" :model-value="project" :label="t('transactions.form.project')" @update:model-value="setProject" />
      <CostCenterPicker v-if="can('cost_centers.view')" :model-value="costCenter" :label="t('transactions.form.cost_center')" @update:model-value="setCostCenter" />
      <BranchPicker v-if="can('branches.view')" :model-value="filters.branch || null" :label="t('transactions.form.branch')" @update:model-value="(id) => (filters.branch = id ?? '')" />
      <DepartmentPicker v-if="can('departments.view')" :model-value="filters.department || null" :label="t('transactions.form.department')" @update:model-value="(id) => (filters.department = id ?? '')" />
      <UiField v-slot="{ id: field, describedBy }" :label="t('transactions.filter.from')">
        <input :id="field" v-model="from" type="date" name="from" :min="FIRST_ENTRY_DAY" :max="LAST_ENTRY_DAY" :aria-describedby="describedBy" :class="[dayClasses, 'border-muted/70']">
      </UiField>
      <UiField v-slot="{ id: field, describedBy, invalid }" :label="t('transactions.filter.to')" :error="endsBefore ? t('transactions.filter.ends_before') : undefined">
        <input :id="field" v-model="to" type="date" name="to" :min="FIRST_ENTRY_DAY" :max="LAST_ENTRY_DAY" :aria-describedby="describedBy" :aria-invalid="invalid || undefined" :class="[dayClasses, invalid ? 'border-danger' : 'border-muted/70']">
      </UiField>
      <UiSelect v-if="currencies.length > 1" :model-value="filters.currency" :label="t('transactions.filter.currency')" :options="currencies" :placeholder="t('transactions.filter.any_currency')" name="currency" @update:model-value="(value: string) => (filters.currency = value)" />
      <MoneyInput v-model="min" :currency="amountCurrency" :label="t('transactions.filter.min')" name="min" />
      <MoneyInput v-model="max" :currency="amountCurrency" :label="t('transactions.filter.max')" name="max" :error="isLess ? t('transactions.filter.less') : undefined" />
    </div>
  </div>
</template>
