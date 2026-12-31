<script setup lang="ts">
import type { Invoice, InvoicePage, InvoiceTotals } from '../../../types/invoicing'
import type { InvoiceChip } from '../../../utils/invoices'

// The invoices of the workspace (packages/contracts/openapi/invoicing.yaml), newest first. The chip and what is searched for are
// in the address, so that "back" returns to them. The totals are of all invoices, whatever the list shows.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { today } = useExchangeRates()

useHead({ title: () => t('invoices.title') })

const canView = computed(() => can('invoicing.view'))
const canAdd = computed(() => canView.value && can('invoicing.create'))
const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const { filters } = useQueryFilters(['show', 'search'] as const)
const chips = Object.keys(invoiceChips) as InvoiceChip[]
const chip = computed<InvoiceChip>(() => oneOf(filters.show, chips) ?? 'all')

// The list waits for a pause in the typing.
const typed = ref(filters.search)
let timer: number | undefined
watch(typed, (text) => {
  window.clearTimeout(timer)
  timer = window.setTimeout(() => (filters.search = text.trim()), 300)
})
watch(
  () => filters.search,
  (now) => {
    if (now !== typed.value.trim()) typed.value = now
  },
)
onBeforeUnmount(() => window.clearTimeout(timer))

const list = useCursorList<Invoice>(
  (cursor) =>
    canView.value
      ? api.get<InvoicePage>('/invoices', { query: { cursor, limit: 25, filter: { status: invoiceChips[chip.value], search: filters.search.slice(0, 100) } } })
      : Promise.resolve({ data: [], meta: { next_cursor: null } }),
  { watch: [chip, () => filters.search] },
)
const totals = useRecord<InvoiceTotals | null>(async () => (canView.value ? (await api.get<InvoicePage>('/invoices', { query: { limit: 1 } })).meta.totals : null))
const month = computed(() => new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'long', timeZone: 'UTC' }).format(new Date(`${today.value}T00:00:00Z`)))
const addTo = computed(() => localePath('/app/invoices/new'))

async function retry(): Promise<void> {
  await Promise.all([list.reload(), totals.load()])
  await giveFocusBack()
}
async function showAll(): Promise<void> {
  typed.value = ''
  window.clearTimeout(timer)
  filters.search = ''
  filters.show = ''
  await nextTick()
  await giveFocusBack()
}
async function more(): Promise<void> {
  const shown = list.items.value.length
  await list.loadMore()
  await nextTick()
  if (isFocusLost()) root.value?.querySelectorAll<HTMLElement>('[data-invoice-id] a')[shown]?.focus()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiPageHeader :title="t('invoices.title')">
      <template v-if="canAdd" #actions>
        <UiButton icon="plus" :to="addTo" data-testid="add-invoice">{{ t('invoices.add') }}</UiButton>
      </template>
    </UiPageHeader>
    <SettingsNoAccess v-if="!canView" />
    <template v-else>
      <UiSkeleton v-if="totals.pending.value" shape="tiles" class="mb-[18px]" />
      <template v-else-if="totals.data.value">
        <div class="mb-[18px] grid grid-cols-2 gap-[14px] lg:grid-cols-3" data-testid="invoice-totals">
          <UiStatTile :label="t('invoices.waiting')" class="max-lg:col-span-2"><UiMoney v-bind="totals.data.value.open" /></UiStatTile>
          <UiStatTile :label="t('invoices.late')"><UiMoney v-bind="totals.data.value.overdue" :class="{ 'text-attention': totals.data.value.overdue.amount }" /></UiStatTile>
          <UiStatTile :label="t('invoices.paid_in', { month })"><UiMoney v-bind="totals.data.value.paid_this_month" plus /></UiStatTile>
        </div>
        <DueConversionNote :conversion="totals.data.value" class="mb-[18px]" />
      </template>

      <div class="mb-[18px] flex flex-wrap items-center gap-3">
        <div role="group" :aria-label="t('invoices.chips.label')" class="flex flex-wrap gap-2">
          <CategoryFilterChip v-for="key in chips" :key="key" :label="t(`invoices.chips.${key}`)" :pressed="chip === key" :data-chip="key" @click="filters.show = key === 'all' ? '' : key" />
        </div>
        <div class="min-w-56 flex-1 sm:ms-auto sm:max-w-xs">
          <UiInput v-model="typed" type="search" name="search" autocomplete="off" :label="t('invoices.search')" hide-label :placeholder="t('invoices.search')" :maxlength="100" />
        </div>
      </div>

      <UiCard as="div">
        <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length" :skeleton-count="6" @retry="retry">
          <template #empty>
            <div v-if="filters.search || chip !== 'all'" class="flex flex-col items-start gap-3 py-2" data-testid="none-match">
              <p role="status" class="text-body text-muted">{{ filters.search ? t('invoices.none_match', { query: isolate(filters.search) }) : t('invoices.none_here') }}</p>
              <UiButton variant="secondary" size="sm" data-testid="show-all" @click="showAll">{{ t('invoices.show_all') }}</UiButton>
            </div>
            <UiEmptyState v-else :message="t(canAdd ? 'invoices.empty' : 'invoices.empty_viewer')" :action-label="canAdd ? t('invoices.add') : undefined" :action-to="canAdd ? addTo : undefined" />
          </template>
          <UiList data-testid="invoices"><InvoiceRow v-for="invoice in list.items.value" :key="invoice.id" :invoice="invoice" /></UiList>
          <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="more" />
        </UiAsync>
      </UiCard>
    </template>
  </div>
</template>
