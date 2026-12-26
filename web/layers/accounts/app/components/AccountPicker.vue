<script setup lang="ts">
import { X } from '@lucide/vue'
import type { Account } from '../types/accounts'

// A field to choose an account by typing or from the list, for the forms of other layers. The value is the account's id,
// or null. The list is loaded and shared by itself (useAccounts()), and asked for again behind the one that is shown when
// somebody opens it after a while.
//
//   <AccountPicker v-model="draft.from" :exclude="draft.to" :label="t('transactions.from')" required
//                  :error="form.fieldError('from_account_id')" />
//
//   exclude    the id of an account that is not offered: the other side of a transfer
//   required   no way to leave it empty; without it the field has a clear button
//   label, hint, error, disabled, hideLabel   as on <UiInput>
//
// Each account shows its balance in its own currency, and a private one its lock. Under the field stands the balance of
// the chosen one. Archived accounts are left out, except the one the record has already: the API lets a record keep that.
// The chosen account itself (its currency, for the amount beside it) is useAccounts().find(id).
const model = defineModel<string | null>({ default: null })

const props = withDefaults(
  defineProps<{
    label: string
    exclude?: string | null
    hint?: string
    error?: string | null
    required?: boolean
    disabled?: boolean
    hideLabel?: boolean
  }>(),
  { exclude: null, hint: undefined, error: undefined, required: false, disabled: false, hideLabel: false },
)

const { t } = useI18n()
const accounts = useAccounts()

onMounted(() => void accounts.freshen())

const selected = computed(() => accounts.find(model.value))
const ready = computed(() => accounts.list.value !== null)

// What came from the record, not from a choice made here: it stays on offer when it is archived.
const kept = ref<string | null>(null)
let chosen: string | null | undefined
watch(
  model,
  (id) => {
    if (id !== chosen) kept.value = id
    chosen = undefined
  },
  { immediate: true },
)
function set(id: string | null): void {
  if (id === model.value) return
  chosen = id
  model.value = id
}

// A record can name an account that was added elsewhere after the list was loaded.
const askedFor = new Set<string>()
watch(
  [model, ready],
  ([id]) => {
    if (!id || !ready.value || selected.value || askedFor.has(id)) return
    askedFor.add(id)
    void accounts.refresh()
  },
  { immediate: true },
)

// --- the text in the field ----------------------------------------------------------------------------------------
const selectedText = computed(() => selected.value?.name ?? (model.value && ready.value ? t('accounts.picker.unknown') : ''))
/** What is being typed; null while the field shows the choice. */
const typed = ref<string | null>(null)
const text = computed(() => typed.value ?? selectedText.value)
const query = computed(() => (typed.value ?? '').trim())

// --- the options --------------------------------------------------------------------------------------------------
const groups = computed(() => {
  const offered = (accounts.list.value ?? []).filter(
    (account) => account.id !== props.exclude && (!account.is_archived || [model.value, kept.value].includes(account.id)) && accountMatches(account, query.value, t(`accounts.types.${account.type}`)),
  )
  return groupAccounts(offered)
})
/** In the order of the list, group after group. */
const options = computed<Account[]>(() => groups.value.flatMap((group) => group.accounts))
const indexOf = (account: Account): number => options.value.indexOf(account)

function detailOf({ holder, institution, last_four: digits }: Account): string {
  return [holder ? t('accounts.balance.held_by', { name: holder.name }) : null, institution, digits ? t('accounts.ends_in', { digits }) : null].filter(Boolean).join(' · ')
}

const field = ref<HTMLElement | null>(null)
const input = ref<HTMLInputElement | null>(null)
const popup = ref<HTMLElement | null>(null)
const box = useCombobox(field, popup, {
  count: () => options.value.length,
  start: () => {
    if (!query.value) return options.value.findIndex((account) => account.id === model.value)
    const wanted = nameKey(query.value)
    const exact = options.value.findIndex((account) => nameKey(account.name) === wanted)
    if (exact !== -1) return exact
    // Its name before its bank or its type.
    return Math.max(0, options.value.findIndex((account) => nameMatches(account.name, query.value)))
  },
  choose: (index) => {
    const account = options.value[index]
    if (!account) return
    set(account.id)
    typed.value = null
  },
})
let markedFor = ''
watch(options, (now, before) => {
  // A newer list behind the same search leaves the mark on the option it is on.
  const marked = query.value === markedFor ? before[box.active.value]?.id : undefined
  markedFor = query.value
  if (!box.open.value) return
  const at = marked ? now.findIndex((account) => account.id === marked) : -1
  if (at === -1) box.restart()
  else box.active.value = at
})
watch(box.open, (isOpen) => {
  if (isOpen) void accounts.freshen()
})

function onClick(): void {
  if (props.disabled || !accounts.canView.value) return
  if (!box.open.value) input.value?.select()
  if (accounts.error.value) void accounts.refresh()
  box.show()
}

function onInput(event: Event): void {
  typed.value = (event.target as HTMLInputElement).value
  box.show()
}

function onBlur(): void {
  // Emptied on purpose, and left: no account.
  if (typed.value !== null && query.value === '' && !props.required) set(null)
  typed.value = null
  box.hide()
}

function clear(): void {
  set(null)
  typed.value = null
  input.value?.focus()
}
</script>

<template>
  <div>
    <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="accounts.canView.value ? hint : t('accounts.picker.no_access')" :error="error" :required="required" :hide-label="hideLabel">
      <div ref="field" class="relative">
        <AccountIcon v-if="selected && typed === null" :type="selected.type" size="sm" class="pointer-events-none absolute start-3.5 top-1/2 -translate-y-1/2" />
        <input
          :id="id"
          ref="input"
          type="text"
          role="combobox"
          autocomplete="off"
          spellcheck="false"
          aria-autocomplete="list"
          aria-haspopup="listbox"
          :aria-expanded="box.open.value"
          :aria-controls="box.open.value ? box.listId : undefined"
          :aria-activedescendant="box.activeId.value"
          :aria-describedby="[describedBy, selected ? `${id}-balance` : null].filter(Boolean).join(' ') || undefined"
          :aria-invalid="invalid || undefined"
          :aria-required="required || undefined"
          :disabled="disabled || !accounts.canView.value"
          :placeholder="t('accounts.picker.placeholder')"
          :value="text"
          class="min-h-12 w-full rounded-button border bg-ground pe-12 text-start text-body text-ellipsis text-ink disabled:bg-surface disabled:text-muted"
          :class="[invalid ? 'border-danger' : 'border-muted/70', selected && typed === null ? 'ps-12' : 'ps-4']"
          data-testid="account-picker"
          @click="onClick"
          @input="onInput"
          @keydown="box.onKeydown"
          @blur="onBlur"
        >
        <button
          v-if="model && !required && !disabled"
          type="button"
          class="absolute end-0.5 top-1/2 inline-flex size-11 -translate-y-1/2 items-center justify-center rounded-full text-muted hover:text-ink"
          :aria-label="t('accounts.picker.clear')"
          :title="t('accounts.picker.clear')"
          data-testid="account-clear"
          @click="clear"
        >
          <UiIcon :icon="X" :size="20" />
        </button>
        <UiIcon v-else name="chevron-down" :size="20" class="pointer-events-none absolute end-3.5 top-1/2 -translate-y-1/2 text-muted" />

        <div
          v-if="box.open.value"
          ref="popup"
          popover="manual"
          class="fixed inset-auto z-50 m-0 overflow-y-auto rounded-button border border-line bg-ground p-1.5 text-ink"
          data-testid="account-options"
          @mousedown.prevent
        >
          <p v-if="accounts.pending.value" role="status" class="px-3 py-2.5 text-body text-muted">{{ t('states.loading') }}</p>
          <UiErrorState v-else-if="accounts.error.value" :error="accounts.error.value" class="px-3" @retry="accounts.refresh()" />
          <p v-else-if="!options.length" role="status" class="px-3 py-2.5 text-body text-muted">{{ query ? t('accounts.picker.no_match', { query }) : t('accounts.picker.none') }}</p>
          <div v-show="options.length" :id="box.listId" role="listbox" :aria-label="label">
            <div v-for="group in groups" :key="group.key" role="group" :aria-labelledby="`${box.listId}-${group.key}`">
              <p :id="`${box.listId}-${group.key}`" class="px-3 pt-2 pb-0.5 text-caption font-semibold text-muted">{{ t(`accounts.groups.${group.key}`) }}</p>
              <div
                v-for="account in group.accounts"
                :id="box.optionId(indexOf(account))"
                :key="account.id"
                role="option"
                :aria-selected="account.id === model"
                class="flex min-h-12 cursor-pointer flex-wrap items-center gap-x-2.5 gap-y-0.5 rounded-nav px-3 py-1.5 text-body"
                :class="indexOf(account) === box.active.value ? 'bg-primary-soft text-primary-strong' : 'text-ink'"
                :data-option="account.id"
                @mousemove="box.active.value = indexOf(account)"
                @click="box.choose(indexOf(account))"
              >
                <AccountIcon :type="account.type" size="sm" />
                <span class="min-w-0 flex-1 basis-32">
                  <span class="block font-semibold break-words">{{ account.name }}</span>
                  <span v-if="detailOf(account)" class="block text-caption break-words text-muted">{{ detailOf(account) }}</span>
                  <AccountPrivateMark v-if="account.visibility === 'private'" />
                  <UiStatus v-if="account.is_archived">{{ t('accounts.archived') }}</UiStatus>
                </span>
                <AccountBalance :type="account.type" :balance="account.current_balance" class="ms-auto" />
                <UiIcon v-if="account.id === model" name="check" :size="20" />
              </div>
            </div>
          </div>
        </div>
      </div>
      <p v-if="selected" :id="`${id}-balance`" class="flex flex-wrap items-center gap-x-2 text-caption text-muted" data-testid="account-picker-balance">
        <span v-if="balanceState(selected.type, selected.current_balance.amount) === 'plain'">{{ t('accounts.details.balance') }}</span>
        <AccountBalance :type="selected.type" :balance="selected.current_balance" class="[&_.text-amount]:text-caption" />
        <AccountPrivateMark v-if="selected.visibility === 'private'" />
      </p>
    </UiField>
  </div>
</template>
