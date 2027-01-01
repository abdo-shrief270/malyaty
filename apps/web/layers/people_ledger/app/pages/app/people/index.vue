<script setup lang="ts">
import type { DueDirection, DueTotals } from '#layers/contacts/app/types/contacts'
import type { Money } from '~/types/api'
import type { PeoplePage, PersonBalance } from '../../../types/people'

// Who owes whom (packages/contracts/openapi/people_ledger.yaml), the most first. It is one list, by person: whoever owes and is
// owed stands in both cards.
const { t, locale } = useI18n()
const labels = useLabels()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()

useHead({ title: () => t('people.title') })

const canView = computed(() => can('people_ledger.view') && can('dues.view'))
const canLend = computed(() => canView.value && can('people_ledger.create') && can('dues.create'))
const canSplit = computed(() => can('shared_expenses.create') && can('dues.create'))

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

/** Of everybody, as the API adds it up. */
const totals = shallowRef<DueTotals | null>(null)
const list = useCursorList<PersonBalance>(async (cursor) => {
  if (!canView.value) return { data: [], meta: { next_cursor: null } }
  const page = await api.get<PeoplePage>('/people-balances', { query: { cursor, limit: 25 } })
  totals.value = page.meta.totals
  return page
})
/** Somebody can come twice when a rate changes between two pages. */
const sides = computed(() => [...new Map(list.items.value.map((balance) => [balance.contact.id, balance])).values()].flatMap(sidesOf))
const cards = computed(() => (['receivable', 'payable'] as const).map((direction) => ({ direction, rows: sides.value.filter((row) => row.direction === direction) })))

/** The currencies without a rate, which are in no total. */
const missing = computed(() => labels.list((totals.value?.unconverted_currencies ?? []).map((code) => currencyInText(code, locale.value))))
/** What is open in a direction, and null when nothing of it could be converted: a zero would say that nobody owes anything. */
const totalOf = (direction: DueDirection): Money | null => {
  const { remaining } = totals.value![direction]
  const isNobody = !list.hasMore.value && !sides.value.some((row) => row.direction === direction)
  return remaining.amount || !missing.value || isNobody ? remaining : null
}

async function retry(): Promise<void> {
  await list.reload()
  await giveFocusBack()
}
async function more(): Promise<void> {
  const shown = new Set(sides.value.map((row) => `${row.direction} ${row.person.id}`))
  await list.loadMore()
  await nextTick()
  if (!isFocusLost()) return
  const added = sides.value.find((row) => !shown.has(`${row.direction} ${row.person.id}`))
  if (added) root.value?.querySelector<HTMLElement>(`[data-direction="${added.direction}"][data-person-id="${added.person.id}"] a`)?.focus()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiPageHeader :title="t('people.title')">
      <template v-if="canLend || canSplit" #actions>
        <UiButton v-if="canLend" icon="plus" :to="localePath('/app/people/lend')" data-testid="lend">{{ t('people.lend.open') }}</UiButton>
        <UiButton v-if="canSplit" variant="secondary" icon="split" :to="localePath('/app/shared-expenses/new')" data-testid="split">{{ t('people.split') }}</UiButton>
      </template>
    </UiPageHeader>
    <SettingsNoAccess v-if="!canView" />
    <template v-else>
      <UiSkeleton v-if="list.pending.value" shape="tiles" class="mb-[18px]" />
      <template v-else-if="totals && !list.error.value">
        <div class="mb-[18px] grid grid-cols-2 gap-[14px]" data-testid="people-totals">
          <UiStatTile v-for="direction in (['receivable', 'payable'] as const)" :key="direction" :label="t(`people.sides.${direction}`)">
            <UiMoney v-if="totalOf(direction)" v-bind="totalOf(direction)!" class="wrap-anywhere" />
            <span v-else class="block text-caption font-semibold text-attention">{{ t('dues.totals.no_total', { currencies: missing }) }}</span>
          </UiStatTile>
        </div>
        <DueConversionNote v-if="totalOf('receivable')?.amount || totalOf('payable')?.amount" :conversion="totals" class="mb-[18px]" />
      </template>

      <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!list.items.value.length" :skeleton-count="4" @retry="retry">
        <template #empty>
          <UiEmptyState :message="t(canLend ? 'people.empty.add' : 'people.empty.all')" :action-label="canLend ? t('people.lend.open') : undefined" :action-to="canLend ? localePath('/app/people/lend') : undefined" data-testid="people-empty" />
        </template>
        <div class="grid items-start gap-[18px] lg:grid-cols-2 lg:gap-[22px]">
          <div v-for="{ direction, rows } in cards" :key="direction" class="flex min-w-0 flex-col gap-[18px]">
            <UiCard :title="t(`people.sides.${direction}`)" :data-testid="`people-${direction}`">
              <UiList v-if="rows.length"><PersonRow v-for="row in rows" :key="row.person.id" :row="row" /></UiList>
              <p v-else class="text-body text-muted">{{ t(list.hasMore.value ? 'people.empty.further' : `dues.empty.${direction}`) }}</p>
            </UiCard>
            <p v-if="direction === 'payable'" class="flex items-start gap-3 px-1 text-caption text-muted" data-testid="not-counted"><UiIcon name="info" :size="20" class="shrink-0" />{{ t('people.not_counted') }}</p>
          </div>
        </div>
        <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="more" />
      </UiAsync>
    </template>
  </div>
</template>
