<script setup lang="ts">
import { X } from '@lucide/vue'
import type { Transaction, TransactionPage } from '#layers/transactions/app/types/transactions'
import type { Money } from '~/types/api'

// A field to name the transaction money for a goal moved with. Offers what the API takes: recorded, in a shared account, in the
// currency of the goal. Typing searches the API.
export interface NamedTransaction {
  id: string
  name: string
  amount: Money
  day: string
}
const model = defineModel<NamedTransaction | null>({ default: null })
const props = withDefaults(defineProps<{ label: string; currency: string; hint?: string; error?: string | null }>(), { hint: undefined, error: undefined })

const { t, locale } = useI18n()
const api = useWorkspaceApi()
const describe = useApiErrorMessage()

const field = ref<HTMLElement | null>(null)
const input = ref<HTMLInputElement | null>(null)
const popup = ref<HTMLElement | null>(null)

/** What is being typed; null while the field shows the choice. */
const typed = ref<string | null>(null)
const text = computed(() => typed.value ?? model.value?.name ?? '')
const query = computed(() => (typed.value ?? '').trim())

const found = shallowRef<Transaction[]>([])
/** What `found` answers; null until the first answer, and after a failure. */
const answered = ref<string | null>(null)
const more = ref(false)
const failure = ref<string | null>(null)
const isSearching = computed(() => answered.value !== query.value && !failure.value)
let latest = 0
let timer: number | undefined

const nameOf = (transaction: Transaction): string => transaction.description || categoriesOf(transaction).map((category) => category?.name).find(Boolean) || transaction.contact?.name || t(`transactions.types.${transaction.type}`)

async function search(): Promise<void> {
  window.clearTimeout(timer)
  const call = ++latest
  const wanted = query.value
  failure.value = null
  try {
    const page = await api.get<TransactionPage>('/transactions', { query: { limit: 25, filter: { status: 'posted', visibility: 'workspace', amount: { currency: props.currency }, search: wanted || undefined } } })
    if (call !== latest) return
    found.value = page.data
    more.value = page.meta.next_cursor !== null
    answered.value = wanted
  } catch (cause) {
    if (call !== latest) return
    found.value = []
    answered.value = null
    failure.value = describe(cause)
  }
}
/** An answer that is on its way is for nobody any more. */
function drop(): void {
  window.clearTimeout(timer)
  latest += 1
  answered.value = null
}
watch([query, () => props.currency], () => {
  drop()
  failure.value = null
  if (box.open.value) timer = window.setTimeout(() => void search(), 250)
})
onBeforeUnmount(drop)

const options = computed<Transaction[]>(() => (isSearching.value || failure.value ? [] : found.value))
const box = useCombobox(field, popup, {
  count: () => options.value.length,
  start: () => (query.value ? (options.value.length ? 0 : -1) : options.value.findIndex((option) => option.id === model.value?.id)),
  choose: (index) => {
    const option = options.value[index]
    if (!option) return
    model.value = { id: option.id, name: nameOf(option), amount: option.amount, day: option.occurred_on }
    typed.value = null
  },
})
watch(options, () => {
  if (box.open.value) box.restart()
})
watch(box.open, (isOpen) => {
  if (!isOpen) drop()
})

function show(): void {
  if (box.open.value && !failure.value) return
  box.show()
  void search()
}
function onClick(): void {
  if (!box.open.value) input.value?.select()
  show()
}
function onInput(event: Event): void {
  const before = query.value
  typed.value = (event.target as HTMLInputElement).value
  if (box.open.value) return
  box.show()
  // Another text is searched for by itself.
  if (query.value === before) void search()
}
function onKeydown(event: KeyboardEvent): void {
  if (['ArrowDown', 'ArrowUp'].includes(event.key) && !box.open.value && !event.isComposing) {
    event.preventDefault()
    show()
    return
  }
  box.onKeydown(event)
}
function onBlur(): void {
  // Emptied on purpose, and left: none.
  if (typed.value !== null && query.value === '') model.value = null
  typed.value = null
  box.hide()
}
function clear(): void {
  model.value = null
  typed.value = null
  input.value?.focus()
}
</script>

<template>
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="hint" :error="error">
    <div ref="field" class="relative">
      <input
        :id="id"
        ref="input"
        type="text"
        role="combobox"
        autocomplete="off"
        spellcheck="false"
        aria-autocomplete="list"
        aria-haspopup="listbox"
        :maxlength="100"
        :aria-expanded="box.open.value"
        :aria-controls="box.open.value ? box.listId : undefined"
        :aria-activedescendant="box.activeId.value"
        :aria-describedby="describedBy"
        :aria-invalid="invalid || undefined"
        :placeholder="t('goals.transaction.placeholder')"
        :value="text"
        class="min-h-11 w-full rounded-field border bg-ground ps-4 pe-12 text-start text-body text-ellipsis text-ink"
        :class="invalid ? 'border-danger' : 'border-muted/70'"
        data-testid="transaction-picker"
        @click="onClick"
        @input="onInput"
        @keydown="onKeydown"
        @blur="onBlur"
      >
      <button v-if="model" type="button" class="absolute end-0.5 top-1/2 inline-flex size-11 -translate-y-1/2 items-center justify-center rounded-full text-muted hover:text-ink" :aria-label="t('goals.transaction.clear')" :title="t('goals.transaction.clear')" data-testid="transaction-clear" @click="clear">
        <UiIcon :icon="X" :size="20" />
      </button>
      <UiIcon v-else name="chevron-down" :size="20" class="pointer-events-none absolute end-3.5 top-1/2 -translate-y-1/2 text-muted" />

      <div v-if="box.open.value" ref="popup" popover="manual" class="fixed inset-auto z-50 m-0 overflow-y-auto rounded-field border border-line bg-ground p-1.5 text-ink" data-testid="transaction-options" @mousedown.prevent>
        <div v-if="failure" class="flex flex-col items-start gap-2 px-3 py-2.5">
          <p role="alert" class="text-body text-ink">{{ failure }}</p>
          <UiButton variant="secondary" size="sm" @click="search">{{ t('states.retry') }}</UiButton>
        </div>
        <p v-else-if="isSearching" role="status" class="px-3 py-2.5 text-body text-muted">{{ t('states.loading') }}</p>
        <p v-else-if="!options.length" role="status" class="px-3 py-2.5 text-body text-muted">{{ query ? t('goals.transaction.none_match', { query: isolate(query) }) : t('goals.transaction.empty') }}</p>
        <ul v-show="options.length" :id="box.listId" role="listbox" :aria-label="label">
          <li
            v-for="(option, index) in options"
            :id="box.optionId(index)"
            :key="option.id"
            role="option"
            :aria-selected="option.id === model?.id"
            class="flex min-h-11 cursor-pointer items-center gap-3 rounded-nav px-3 py-1.5 text-body"
            :class="index === box.active.value ? 'bg-primary-soft text-primary-strong' : 'text-ink'"
            :data-option="option.id"
            @mousemove="box.active.value = index"
            @click="box.choose(index)"
          >
            <span class="min-w-0 flex-1 break-words">
              <bdi>{{ nameOf(option) }}</bdi>
              <span class="block text-caption text-muted">{{ formatDate(option.occurred_on, locale) }} · <bdi>{{ option.account.name }}</bdi></span>
            </span>
            <UiMoney v-bind="option.amount" class="shrink-0" />
          </li>
        </ul>
        <p v-if="more && !isSearching" class="px-3 py-2 text-caption text-muted">{{ t('goals.transaction.more') }}</p>
      </div>
    </div>
  </UiField>
</template>
