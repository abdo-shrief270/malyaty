<script setup lang="ts">
import { noDueFilter, type DueFilter } from '../../../utils/contacts'

// What people owe the workspace and what it owes them (packages/contracts/openapi/contacts.yaml), the two directions apart, the
// most urgent first. The totals are the API's, over everything that matches. A role can see this without the contacts.
const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()

useHead({ title: () => t('dues.title') })

const canView = computed(() => can('dues.view'))
const seesContacts = computed(() => can('contacts.view'))
// Noting an amount starts with choosing who it is about.
const canAdd = computed(() => canView.value && can('dues.create') && seesContacts.value)

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const filter = useDueFilter()
useKeptFilter(() => (filter.value = noDueFilter()))
// A link can say which way. Taken out of the address, so that coming back here shows what was chosen since.
const route = useRoute()
const wanted = (['receivable', 'payable'] as const).find((direction) => direction === route.query.direction)
if (wanted) filter.value = { ...noDueFilter(), direction: wanted }
onMounted(() => wanted && void navigateTo({ path: route.path, query: {} }, { replace: true }))

// A day is typed a digit at a time, and passes through the year 0002.
const days = ref({ from: filter.value.from, to: filter.value.to })
let timer: number | undefined
watch(
  () => [filter.value.from, filter.value.to],
  ([from = '', to = '']) => {
    window.clearTimeout(timer)
    timer = window.setTimeout(() => {
      if ((from && !isDueDay(from)) || (to && !isDueDay(to))) return
      days.value = { from, to }
    }, 400)
  },
)
onBeforeUnmount(() => window.clearTimeout(timer))
const endsBefore = computed(() => !!days.value.from && !!days.value.to && days.value.to < days.value.from)

const queryOf = (direction: string) => () => {
  const { status, late, kind, contact } = filter.value
  return {
    // What is late comes first by itself; of what is over, the newest is the interesting one.
    sort: status === 'owed' ? 'due_on' : '-created_at',
    filter: {
      direction,
      status: status === 'owed' ? 'open,partial' : status,
      overdue: late ? 'true' : '',
      kind,
      contact_id: contact?.id,
      due_on: days.value,
    },
  }
}
const lists = { receivable: useDueList(queryOf('receivable')), payable: useDueList(queryOf('payable')) }
const list = computed(() => lists[filter.value.direction])
/** One of the two totals holds other currencies. */
const isConverted = computed(() => filter.value.status !== 'cancelled' && Object.values(lists).some(({ totals }) => totals.value?.is_converted))

const statuses = computed(() => (['owed', 'settled', 'cancelled'] as const).map((value) => ({ value, label: t(`dues.filter.${value}`) })))
const kinds = computed(() => dueKinds.map((value) => ({ value, label: t(`dues.kinds.${value}`) })))

function setStatus(status: string): void {
  filter.value.status = status as DueFilter['status']
  // Nothing that is paid or cancelled is late.
  if (status !== 'owed') filter.value.late = false
}

/** Filters behind the button: how many are set. */
const moreCount = computed(() => [filter.value.kind, filter.value.contact, filter.value.from || filter.value.to].filter(Boolean).length)
const moreOpen = ref(moreCount.value > 0)
const moreId = useId()
const isFiltered = computed(() => filter.value.status !== 'owed' || filter.value.late || moreCount.value > 0)

async function showAll(): Promise<void> {
  const { direction } = filter.value
  filter.value = { ...noDueFilter(), direction }
  window.clearTimeout(timer)
  days.value = { from: '', to: '' }
  await giveFocusBack()
}

async function retry(): Promise<void> {
  await list.value.reload()
  await giveFocusBack()
}

async function more(): Promise<void> {
  const shown = list.value.items.value.length
  await list.value.loadMore()
  await nextTick()
  // The button was off meanwhile, or is gone: go on with the first new one.
  if (isFocusLost()) root.value?.querySelectorAll<HTMLElement>('[data-due-id] a')[shown]?.focus()
}

const addTo = computed(() => localePath({ path: '/app/dues/new', query: { direction: filter.value.direction } }))
const dayClasses = 'min-h-11 w-full rounded-field border border-muted/70 bg-ground px-4 text-body text-ink'
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiPageHeader :title="t('dues.title')">
      <template v-if="canAdd" #actions>
        <UiButton icon="plus" :to="addTo" data-testid="add-due">{{ t('dues.add') }}</UiButton>
      </template>
    </UiPageHeader>

    <SettingsNoAccess v-if="!canView" />
    <div v-else class="flex flex-col gap-[18px] lg:gap-[22px]">
      <div class="grid grid-cols-2 gap-3 lg:max-w-2xl" role="group" :aria-label="t('dues.directions.label')">
        <DueDirectionTab
          v-for="direction in (['receivable', 'payable'] as const)"
          :key="direction"
          :direction="direction"
          :pressed="filter.direction === direction"
          :status="filter.status"
          :totals="lists[direction].totals.value"
          :pending="lists[direction].pending.value"
          @click="filter.direction = direction"
        />
      </div>
      <p v-if="isConverted" class="text-caption text-muted" data-testid="converted">{{ t('dues.totals.converted') }}</p>

      <UiCard as="div">
        <div class="mb-3 flex flex-col gap-3">
          <div class="flex flex-wrap items-center gap-2" role="group" :aria-label="t('dues.filter.label')">
            <div class="min-w-40 flex-1 sm:max-w-56">
              <UiSelect :model-value="filter.status" :label="t('dues.filter.status')" hide-label :options="statuses" :placeholder="t('dues.filter.all')" name="status" @update:model-value="(value: string) => setStatus(value)" />
            </div>
            <CategoryFilterChip v-if="filter.status === 'owed'" :label="t('dues.filter.late')" :pressed="filter.late" data-testid="late-only" @click="filter.late = !filter.late" />
            <UiButton variant="secondary" size="sm" icon="filter" :aria-expanded="moreOpen" :aria-controls="moreId" data-testid="more-filters" @click="moreOpen = !moreOpen">{{ moreCount ? t('dues.filter.more_count', { count: moreCount }) : t('dues.filter.more') }}</UiButton>
          </div>
          <div v-show="moreOpen" :id="moreId" class="grid gap-3 rounded-tile bg-ground p-4 sm:grid-cols-2" data-testid="filters">
            <ContactPicker v-if="seesContacts" v-model="filter.contact" :create="false" :label="t('dues.filter.contact')" />
            <UiSelect v-model="filter.kind as string" :label="t('dues.filter.kind')" :options="kinds" :placeholder="t('dues.filter.any_kind')" name="kind" />
            <UiField v-slot="{ id, describedBy }" :label="t('dues.filter.from')">
              <input :id="id" v-model="filter.from" type="date" name="from" :min="FIRST_DUE_DAY" :max="LAST_DUE_DAY" :aria-describedby="describedBy" :class="dayClasses">
            </UiField>
            <UiField v-slot="{ id, describedBy, invalid }" :label="t('dues.filter.to')" :error="endsBefore ? t('dues.filter.ends_before') : undefined">
              <input :id="id" v-model="filter.to" type="date" name="to" :min="FIRST_DUE_DAY" :max="LAST_DUE_DAY" :aria-describedby="describedBy" :aria-invalid="invalid || undefined" :class="dayClasses">
            </UiField>
          </div>
        </div>

        <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length" :skeleton-count="5" @retry="retry">
          <template #empty>
            <div v-if="isFiltered" class="flex flex-col items-start gap-3 py-2" data-testid="no-match">
              <p role="status" class="text-body text-muted">{{ t('dues.none_match') }}</p>
              <UiButton variant="secondary" size="sm" data-testid="show-all" @click="showAll">{{ t('dues.show_all') }}</UiButton>
            </div>
            <UiEmptyState v-else :message="t(`dues.empty.${filter.direction}`)" :action-label="canAdd ? t('dues.add') : undefined" :action-to="canAdd ? addTo : undefined" />
          </template>
          <UiList data-testid="dues"><DueRow v-for="due in list.items.value" :key="due.id" :due="due" of="direction" /></UiList>
          <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="more" />
        </UiAsync>
      </UiCard>
    </div>
  </div>
</template>
