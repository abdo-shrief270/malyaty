<script setup lang="ts">
import type { TagSummary } from '#layers/categories/app/types/categories'
import type { ContactSummary } from '#layers/contacts/app/types/contacts'
import type { ReportFilters, ReportNarrowing } from '../composables/useReportFilters'


// The period of a report and what narrows it down (useReportFilters()). Each view shows only the filters it has. A day is
// taken over after a pause: it is typed a digit at a time.
const props = defineProps<{ of: ReportFilters }>()

const { t } = useI18n()
const { can } = useCapabilities()
const accounts = useAccounts()
const categories = useCategories()
const names = useNamesOf()
const id = useId()

const { filters, view, period, interval, type, used, unused, problem } = props.of
const [seesAccounts, seesCategories, seesContacts] = [computed(() => can('accounts.view')), computed(() => can('categories.view')), computed(() => can('contacts.view'))]
const hasMore = computed(() => seesAccounts.value || (view.value !== 'cash-flow' && (seesCategories.value || seesContacts.value)))
const isOpen = ref(used.value.length > 0)
onMounted(() => {
  if (seesAccounts.value) void accounts.load()
  if (seesCategories.value) void categories.load()
})

const periods = computed(() => reportPeriods.map((value) => ({ value, label: t(`reports.period.${value}`) })))
const intervals = computed(() => (['month', 'week'] as const).map((value) => ({ value, label: t(`reports.interval.${value}`) })))

// --- own days ---------------------------------------------------------------------------------------------------------
const timers = new Set<number>()
function typedDay(key: 'from' | 'to'): Ref<string> {
  const read = (): string => (isReportDay(filters[key]) ? filters[key] : '')
  const value = ref(read())
  let timer: number | undefined
  watch(value, (now) => {
    window.clearTimeout(timer)
    // Halfway through a year it is a day of the year 2.
    if (now === filters[key] || (now && !isReportDay(now))) return
    timer = window.setTimeout(() => (filters[key] = now), 400)
    timers.add(timer)
  })
  watch(
    () => filters[key],
    () => {
      window.clearTimeout(timer)
      value.value = read()
    },
  )
  return value
}
const from = typedDay('from')
const to = typedDay('to')
onBeforeUnmount(() => timers.forEach((timer) => window.clearTimeout(timer)))
const problemText = computed(() => (problem.value && problem.value !== 'missing' ? t(`reports.period.${problem.value}`, { years: MAX_REPORT_YEARS }) : undefined))

// --- records whose id is in the address ---------------------------------------------------------------------------------
const contact = shallowRef<ContactSummary | null>(null)
const tags = shallowRef<TagSummary[]>([])
async function name(key: 'contact' | 'tag', find: (wanted: string) => Promise<{ id: string; name: string } | null>, put: (item: { id: string; name: string } | null) => void): Promise<void> {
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
  () => filters.tag,
  (now) => now !== (tags.value[0]?.id ?? '') && void name('tag', names.tag, (item) => (tags.value = item ? [item] : [])),
  { immediate: true },
)
function setContact(item: ContactSummary | null): void {
  contact.value = item
  filters.contact = item?.id ?? ''
}
/** One at a time: the last one chosen. */
function setTag(items: TagSummary[]): void {
  tags.value = items.slice(-1)
  filters.tag = tags.value[0]?.id ?? ''
}

const kinds = computed(() => (view.value === 'by-category' ? [type.value] : (['expense', 'income'] as const)))
const categoryOf = (kind: string): string | null => (categories.find(filters.category)?.kind === kind ? filters.category : null)

const nameOf = (keys: ReportNarrowing[]): string => keys.map((key) => t(`reports.filter.${key}`)).join(t('categories.comma'))

async function clear(): Promise<void> {
  props.of.clear()
  // The button goes away with the filters.
  await nextTick()
  await keepFocus(`[aria-controls="${id}-more"]`)
}

const dayClasses = 'min-h-12 w-full rounded-button border bg-ground px-4 text-body text-ink'
</script>

<template>
  <div class="flex flex-col gap-3 rounded-card bg-surface p-4 lg:px-[22px]" role="group" :aria-label="t('reports.filter.label')" data-testid="report-bar">
    <div class="flex flex-wrap items-end gap-3">
      <div class="min-w-44 flex-1 sm:max-w-60">
        <UiSelect :model-value="period" :label="t('reports.period.label')" :options="periods" name="period" @update:model-value="(value: string) => of.setPeriod(value as ReportPeriodKey)" />
      </div>
      <div v-if="view !== 'by-category'" class="min-w-44 flex-1 sm:max-w-60">
        <UiSelect :model-value="interval" :label="t('reports.interval.label')" :options="intervals" name="interval" @update:model-value="(value: string) => (filters.interval = value)" />
      </div>
      <div v-if="view === 'by-category'" class="flex min-h-12 items-center gap-2" role="group" :aria-label="t('reports.type.label')">
        <CategoryFilterChip v-for="value in (['expense', 'income'] as const)" :key="value" :label="t(`reports.type.${value}`)" :pressed="type === value" :data-type="value" @click="of.setType(value)" />
      </div>
      <div class="flex min-h-12 flex-wrap items-center gap-3">
        <UiButton v-if="hasMore" variant="secondary" size="sm" icon="filter" :aria-expanded="isOpen" :aria-controls="`${id}-more`" data-testid="more-filters" @click="isOpen = !isOpen">{{ used.length ? t('reports.filter.more_count', { count: used.length }) : t('reports.filter.more') }}</UiButton>
        <UiButton v-if="used.length" variant="link" data-testid="clear-filters" @click="clear">{{ t('reports.filter.clear') }}</UiButton>
      </div>
    </div>
    <div v-if="period === 'days'" class="grid max-w-2xl items-start gap-3 sm:grid-cols-2" data-testid="own-days">
      <UiField v-slot="{ id: field, describedBy }" :label="t('reports.period.from')">
        <input :id="field" v-model="from" type="date" name="from" :min="FIRST_ENTRY_DAY" :max="LAST_ENTRY_DAY" :aria-describedby="describedBy" :class="[dayClasses, 'border-muted/70']">
      </UiField>
      <UiField v-slot="{ id: field, describedBy, invalid }" :label="t('reports.period.to')" :error="problemText">
        <input :id="field" v-model="to" type="date" name="to" :min="FIRST_ENTRY_DAY" :max="LAST_ENTRY_DAY" :aria-describedby="describedBy" :aria-invalid="invalid || undefined" :class="[dayClasses, invalid ? 'border-danger' : 'border-muted/70']">
      </UiField>
    </div>
    <div v-if="hasMore" v-show="isOpen" :id="`${id}-more`" class="grid items-start gap-3 sm:grid-cols-2 lg:grid-cols-3" data-testid="filters">
      <AccountPicker v-if="seesAccounts" :model-value="filters.account || null" :label="t('reports.filter.account')" @update:model-value="(value) => (filters.account = value ?? '')" />
      <template v-if="view !== 'cash-flow'">
        <template v-if="seesCategories">
          <CategoryPicker v-for="kind in kinds" :key="kind" :model-value="categoryOf(kind)" :kind="kind" :create="false" :label="t(kinds.length > 1 ? `transactions.filter.category_${kind}` : 'reports.filter.category')" @update:model-value="of.setCategory" />
          <TagPicker :model-value="tags" :create="false" :label="t('reports.filter.tag')" @update:model-value="setTag" />
        </template>
        <ContactPicker v-if="seesContacts" :model-value="contact" :create="false" :label="t('reports.filter.contact')" @update:model-value="setContact" />
      </template>
    </div>
    <p v-if="unused.length" class="text-caption text-muted" data-testid="unused-filters">{{ t('reports.filter.unused', { filters: nameOf(unused) }) }}</p>
    <p v-if="used.length" class="text-caption text-muted" data-testid="used-filters">{{ t('reports.filter.applied') }}</p>
  </div>
</template>
