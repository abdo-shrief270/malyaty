<script setup lang="ts">
import type { BulkAction } from '../../../types/transactions'

// What was spent, received and moved (packages/contracts/openapi/transactions.yaml), day by day. The filters are in the address;
// the totals are the API's, over everything that matches.
const { t, locale } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const { today } = useExchangeRates()
const toasts = useToasts()

useHead({ title: () => t('transactions.title') })

const canView = computed(() => can('transactions.view'))
const canAdd = computed(() => canView.value && can('transactions.create'))

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const filters = useTransactionFilters()
const list = useTransactionList(() => filters.filter.value)
const days = computed(() => groupByDay(list.items.value))
const dayName = (day: string): string => {
  const date = formatDate(day, locale.value)
  if (day === today.value) return t('transactions.day.today', { date })
  return day === dayBefore(today.value) ? t('transactions.day.yesterday', { date }) : date
}

/** Only what is recorded counts, and a transfer neither comes in nor goes out. */
const hasTotals = computed(() => filters.type.value !== 'transfer' && (!filters.status.value || filters.status.value === 'posted'))
/** A split transaction is there for one of its lines. */
const isByCategory = computed(() => !!filters.filter.value.category_id || filters.uncategorised.value)
const totals = computed(() => {
  const now = list.totals.value
  return now && [
    { name: 'income', money: now.income, plus: now.income.amount > 0 },
    { name: 'expense', money: now.expense, plus: false },
    { name: 'net', money: now.net, plus: false },
  ]
})

// The button that cleared them goes away with the last one.
watch(filters.isFiltered, (is) => !is && void giveFocusBack())

async function retry(): Promise<void> {
  await list.reload()
  await giveFocusBack()
}

async function more(): Promise<void> {
  const shown = list.items.value.length
  await list.loadMore()
  await nextTick()
  // The button was off meanwhile, or is gone: go on with the first new one.
  if (isFocusLost()) root.value?.querySelectorAll<HTMLElement>('[data-transaction-id] :is(a, input)')[shown]?.focus()
}

// --- many at once -----------------------------------------------------------------------------------------------------
const mayChange = computed(() => can('transactions.update') || can('transactions.delete'))
const selecting = ref(false)
const chosenIds = shallowRef<ReadonlySet<string>>(new Set())
const reasons = shallowRef<Record<string, string>>({})
const isUnsure = ref(false)
/** How many of the chosen ones a new list has no more. */
const lostCount = ref(0)
const chosen = computed(() => list.items.value.filter((transaction) => chosenIds.value.has(transaction.id)))
const refusedCount = computed(() => chosen.value.filter((transaction) => reasons.value[transaction.id]).length)

function choose(ids: Iterable<string>): void {
  chosenIds.value = new Set(ids)
}
function toggle(id: string, on: boolean): void {
  choose(on ? [...chosenIds.value, id] : [...chosenIds.value].filter((item) => item !== id))
  reasons.value = Object.fromEntries(Object.entries(reasons.value).filter(([other]) => other !== id))
}
function start(): void {
  selecting.value = true
  void nextTick(() => root.value?.querySelector<HTMLElement>('[data-testid="choose"]')?.focus())
}
async function stop(): Promise<void> {
  selecting.value = isUnsure.value = false
  choose([])
  reasons.value = {}
  await nextTick()
  if (isFocusLost()) root.value?.querySelector<HTMLElement>('[data-testid="start-choosing"]')?.focus()
}

// What was chosen may not be in the new list, and nothing may be done to what nobody sees.
watch(
  () => JSON.stringify(filters.filter.value),
  () => {
    if (chosenIds.value.size) toasts.push(t('transactions.bulk.forgotten'))
    choose([])
    reasons.value = {}
    isUnsure.value = false
  },
)

async function onDone(action: BulkAction, ids: string[]): Promise<void> {
  choose([])
  reasons.value = {}
  isUnsure.value = false
  await list.reloadQuietly()
  // Each has to be seen as recorded to be called that: one that is not on the page can still wait for an approval.
  const statuses = new Map(list.items.value.map((transaction) => [transaction.id, transaction.status]))
  if (action === 'post' && ids.some((id) => statuses.get(id) !== 'posted')) toasts.push(t('transactions.bulk.done.approval'), 'attention')
  else toasts.success(t(`transactions.bulk.done.${action}`, { count: ids.length }))
  await giveFocusBack()
}

function onRefused(why: Record<string, string>): void {
  reasons.value = why
  isUnsure.value = false
  void giveFocusBack()
}
function leaveOut(): void {
  choose(chosen.value.filter((transaction) => !reasons.value[transaction.id]).map((transaction) => transaction.id))
  reasons.value = {}
  void giveFocusBack()
}

async function onUnsure(): Promise<void> {
  reasons.value = {}
  isUnsure.value = true
  const before = chosen.value.length
  await list.reloadQuietly()
  if (!list.error.value) {
    choose(chosen.value.map((transaction) => transaction.id))
    lostCount.value = before - chosen.value.length
  }
  await giveFocusBack()
}

/** With what the list is about. */
const addTo = computed(() => localePath({ path: '/app/transactions/new', query: { ...(filters.type.value ? { type: filters.type.value } : {}), ...(filters.filter.value.account_id ? { account: String(filters.filter.value.account_id) } : {}), ...(filters.filter.value.contact_id ? { contact: String(filters.filter.value.contact_id) } : {}), ...(filters.filter.value.project_id ? { project: String(filters.filter.value.project_id) } : {}), ...(filters.filter.value.cost_center_id ? { cost_center: String(filters.filter.value.cost_center_id) } : {}) } }))
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiPageHeader :title="t('transactions.title')">
      <template v-if="canView" #actions>
        <UiButton variant="secondary" :to="localePath('/app/transactions/templates')" data-testid="to-templates">{{ t('transactions.templates.title') }}</UiButton>
        <UiButton v-if="canAdd" icon="plus" :to="addTo" data-testid="add-transaction">{{ t('transactions.add') }}</UiButton>
      </template>
    </UiPageHeader>

    <SettingsNoAccess v-if="!canView" />
    <div v-else class="flex flex-col gap-[18px] lg:gap-[22px]">
      <div v-if="hasTotals && (list.pending.value || totals)">
        <div v-if="totals" class="grid grid-cols-2 gap-3 lg:grid-cols-3" role="group" :aria-label="t('transactions.totals.label')" data-testid="totals">
          <UiStatTile v-for="total in totals" :key="total.name" :label="t(`transactions.totals.${total.name}`)" :class="{ 'max-lg:col-span-2': total.name === 'net' }" :data-total="total.name">
            <UiMoney v-bind="total.money" :plus="total.plus" class="wrap-anywhere" />
          </UiStatTile>
        </div>
        <UiSkeleton v-else shape="tiles" :count="3" />
        <p class="mt-1.5 text-caption text-muted" data-testid="totals-note">
          {{ t('transactions.totals.note') }}
          <template v-if="isByCategory">{{ t('transactions.totals.split') }}</template>
        </p>
      </div>

      <UiCard as="div">
        <TransactionFilterBar :of="filters" @clear="filters.clear()" />

        <!-- While rows are chosen the bar of <TransactionBulk> covers the bottom: the row with the focus stops above it. -->
        <div class="mt-4" :class="{ '[&_:is(input,button)]:scroll-mb-40': selecting }">
          <UiNotice v-if="isUnsure" kind="attention" class="mb-3 bg-ground" data-testid="bulk-unsure">
            {{ t('transactions.bulk.unsure') }}
            <template v-if="lostCount">{{ t('transactions.bulk.not_there', { count: lostCount }) }}</template>
          </UiNotice>
          <UiNotice v-if="refusedCount" kind="danger" class="mb-3 bg-ground" data-testid="bulk-refused">
            {{ t('transactions.bulk.refused', { count: refusedCount }) }}
            <template #action><UiButton variant="secondary" size="sm" data-testid="leave-out" @click="leaveOut">{{ t('transactions.bulk.leave_out') }}</UiButton></template>
          </UiNotice>

          <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length" :skeleton-count="5" @retry="retry">
            <template #empty>
              <div v-if="filters.isFiltered.value" class="flex flex-col items-start gap-3 py-2" data-testid="no-match">
                <p role="status" class="text-body text-muted">{{ t('transactions.none_match') }}</p>
                <UiButton variant="secondary" size="sm" data-testid="show-all" @click="filters.clear()">{{ t('transactions.filter.clear') }}</UiButton>
              </div>
              <UiEmptyState v-else :message="t(canAdd ? 'transactions.empty' : 'transactions.empty_viewer')" :action-label="canAdd ? t('transactions.add') : undefined" :action-to="canAdd ? addTo : undefined" />
            </template>
            <div v-if="mayChange && !selecting" class="flex justify-end">
              <UiButton variant="link" data-testid="start-choosing" @click="start">{{ t('transactions.bulk.start') }}</UiButton>
            </div>
            <section v-for="group in days" :key="group.day" class="mt-2" :aria-labelledby="`day-${group.day}`" data-testid="day">
              <h2 :id="`day-${group.day}`" class="text-caption font-semibold text-muted">{{ dayName(group.day) }}</h2>
              <UiList>
                <TransactionRow
                  v-for="transaction in group.transactions"
                  :key="transaction.id"
                  :transaction="transaction"
                  :selecting="selecting"
                  :chosen="chosenIds.has(transaction.id)"
                  :problem="reasons[transaction.id]"
                  @update:chosen="(on) => toggle(transaction.id, on)"
                />
              </UiList>
            </section>
            <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="more" />
          </UiAsync>
        </div>
      </UiCard>
      <TransactionBulk
        v-if="selecting"
        :chosen="chosen"
        :all-chosen="chosen.length === list.items.value.length"
        @all="choose(list.items.value.map((transaction) => transaction.id))"
        @close="stop"
        @done="onDone"
        @refused="onRefused"
        @unsure="onUnsure"
      />
    </div>
  </div>
</template>
