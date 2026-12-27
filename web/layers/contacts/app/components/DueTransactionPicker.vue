<script setup lang="ts">
import type { Transaction, TransactionPage } from '#layers/transactions/app/types/transactions'
import type { ApiPage } from '~/types/api'
import type { Due } from '../types/contacts'

// Chooses the transaction that paid a due: the ones that go its way, with its contact or none, the newest first. What
// pays this due already is left out. Once one is chosen the list makes room, and can be asked back.
const model = defineModel<Transaction | null>({ required: true })
const props = defineProps<{ due: Due; error?: string | null }>()

const { t, locale } = useI18n()
const api = useWorkspaceApi()
const id = useId()

const search = ref('')
const wanted = ref('')
let timer: ReturnType<typeof setTimeout> | undefined
watch(search, (text) => {
  clearTimeout(timer)
  timer = setTimeout(() => (wanted.value = text.trim()), 300)
})
onScopeDispose(() => clearTimeout(timer))

const tied = computed(() => new Set((props.due.payments ?? []).map((payment) => payment.transaction_id)))
const fits = ({ id: own, contact }: Transaction): boolean => (!contact || contact.id === props.due.contact.id) && !tied.value.has(own)

/** The API has no filter for "this contact or none", so a page here can take a few of its pages. */
const ENOUGH = 8
const MOST_PAGES = 5
async function page(cursor: string | null): Promise<ApiPage<Transaction>> {
  const found: Transaction[] = []
  let next = cursor
  for (let asked = 0; asked < MOST_PAGES; asked += 1) {
    const answer: TransactionPage = await api.get<TransactionPage>('/transactions', {
      query: { filter: { type: props.due.direction === 'receivable' ? 'income' : 'expense', ...(wanted.value ? { search: wanted.value } : {}) }, cursor: next, limit: 50 },
    })
    found.push(...answer.data.filter(fits))
    next = answer.meta.next_cursor
    if (!next || found.length >= ENOUGH) break
  }
  return { data: found, meta: { next_cursor: next } }
}
const list = useCursorList<Transaction>(page, { watch: [wanted] })
/** The ones that got tied to this due since the list was loaded. */
const rows = computed(() => list.items.value.filter(fits))

const titleOf = (transaction: Transaction): string => transaction.description || transaction.lines[0]?.category?.name || t(`transactions.types.${transaction.type}`)
const factsOf = (transaction: Transaction): string => [formatDate(transaction.occurred_on, locale.value), isolate(transaction.account.name), ...(transaction.contact ? [isolate(transaction.contact.name)] : [])].join(' · ')

const root = useTemplateRef<HTMLElement>('root')
async function focus(selector: string): Promise<void> {
  await nextTick()
  if (isFocusLost()) root.value?.querySelector<HTMLElement>(selector)?.focus()
}
async function choose(transaction: Transaction): Promise<void> {
  model.value = transaction
  await focus('[data-testid="choose-another"]')
}
async function chooseAnother(): Promise<void> {
  const before = model.value?.id
  model.value = null
  await focus(`[data-choice="${before}"], [name="transaction_search"]`)
}
async function more(): Promise<void> {
  const shown = rows.value.length
  await list.loadMore()
  await nextTick()
  if (isFocusLost()) (root.value?.querySelectorAll<HTMLElement>('[data-choice]')[shown] ?? root.value?.querySelector<HTMLElement>('[name="transaction_search"]'))?.focus()
}
async function retry(): Promise<void> {
  await list.reload()
  await focus('[name="transaction_search"]')
}
</script>

<template>
  <div ref="root" role="group" :aria-labelledby="`${id}-label`" data-testid="transaction-choice">
    <p :id="`${id}-label`" class="mb-1.5 text-body font-semibold text-ink">{{ t(`dues.link.which.${due.direction}`) }} <span aria-hidden="true" class="text-danger">*</span></p>

    <div v-if="model" class="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-button border bg-ground px-4 py-3" :class="error ? 'border-danger' : 'border-primary'" data-testid="chosen">
      <div class="min-w-32 flex-1">
        <p class="text-row wrap-anywhere text-ink"><bdi>{{ titleOf(model) }}</bdi></p>
        <p class="text-caption text-muted">{{ factsOf(model) }}</p>
        <TransactionStatusText :transaction="model" />
      </div>
      <UiMoney v-bind="model.amount" class="wrap-anywhere text-amount text-ink" />
      <UiButton variant="link" class="basis-full justify-start!" :aria-invalid="!!error || undefined" :aria-describedby="error ? `${id}-error` : undefined" data-testid="choose-another" @click="chooseAnother">{{ t('dues.link.another') }}</UiButton>
    </div>

    <div v-else class="flex flex-col gap-2 rounded-tile bg-surface p-4">
      <!-- Enter would send the form around it. -->
      <UiInput v-model="search" type="search" :label="t('dues.link.search')" name="transaction_search" :maxlength="100" autocomplete="off" :error="error" @keydown.enter.prevent />
      <UiAsync :pending="list.pending.value" :error="list.error.value" :empty="!rows.length && !list.hasMore.value" :skeleton-count="3" @retry="retry">
        <template #empty><p role="status" class="py-2 text-body text-muted" data-testid="no-choices">{{ t(wanted ? 'dues.link.none_match' : `dues.link.none.${due.direction}`, { query: wanted, name: isolate(due.contact.name) }) }}</p></template>
        <ul class="flex flex-col divide-y divide-line" data-testid="choices">
          <li v-for="transaction in rows" :key="transaction.id">
            <button type="button" class="flex min-h-[60px] w-full flex-wrap items-center gap-x-4 gap-y-1 rounded-nav px-2 py-2 text-start hover:bg-line" :data-choice="transaction.id" @click="choose(transaction)">
              <span class="min-w-32 flex-1">
                <span class="block text-row wrap-anywhere text-ink"><bdi>{{ titleOf(transaction) }}</bdi></span>
                <span class="block text-caption text-muted">{{ factsOf(transaction) }}</span>
                <span v-if="transaction.status !== 'posted' || transaction.visibility === 'private'" class="flex flex-wrap items-center gap-x-3">
                  <TransactionStatusText :transaction="transaction" />
                  <AccountPrivateMark v-if="transaction.visibility === 'private'" />
                </span>
                <!-- It may have something left all the same. -->
                <span v-if="transaction.in_use_by" class="block text-caption text-muted">{{ transaction.in_use_by.message }}</span>
              </span>
              <UiMoney v-bind="transaction.amount" class="wrap-anywhere text-amount text-ink" />
            </button>
          </li>
        </ul>
        <p v-if="!rows.length" role="status" class="py-2 text-body text-muted">{{ t('dues.link.none_yet') }}</p>
        <UiLoadMore :has-more="list.hasMore.value" :loading="list.loadingMore.value" :error="list.moreError.value" @more="more" />
      </UiAsync>
    </div>
    <p v-if="error && model" :id="`${id}-error`" role="alert" class="mt-1.5 text-caption font-semibold text-danger" data-testid="choice-error">{{ error }}</p>
  </div>
</template>
