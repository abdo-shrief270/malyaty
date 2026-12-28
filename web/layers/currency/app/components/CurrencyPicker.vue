<script setup lang="ts">
import { X } from '@lucide/vue'
import type { Currency } from '../types/currency'

// A field to choose a currency by typing its code or its name in either language, or from the list. The value is the
// ISO code, or null. The list is loaded and shared by itself (useCurrencies()) and works without a workspace and
// while the module is off.
//
//   <CurrencyPicker v-model="account.currency" :label="t('accounts.currency')" required
//                   :error="form.fieldError('currency')" />
//
//   required   no way to leave it empty; without it the field has a clear button
//   exclude    codes that are not offered (the other currency of a pair)
//   label, name, hint, error, disabled, hideLabel   as on <UiInput>
//
// The workspace's own currency comes first, then the ones people in the region use, then the others.
const model = defineModel<string | null>({ default: null })

const props = withDefaults(
  defineProps<{
    label: string
    name?: string
    hint?: string
    error?: string | null
    required?: boolean
    disabled?: boolean
    hideLabel?: boolean
    exclude?: string[]
  }>(),
  { name: undefined, hint: undefined, error: undefined, required: false, disabled: false, hideLabel: false, exclude: () => [] },
)

const { t, locale } = useI18n()
const workspaces = useWorkspaces()
const session = useSession()
const currencies = useCurrencies()

onMounted(() => watch(locale, () => void currencies.load(), { immediate: true }))

const own = computed(() => workspaces.current.value?.base_currency ?? session.user.value?.display_currency)
const offered = computed(() => orderCurrencies(currencies.list.value ?? [], own.value).filter((currency) => !props.exclude.includes(currency.code)))

// --- the text in the field ----------------------------------------------------------------------------------------
/** What is being typed; null while the field shows the choice. */
const typed = ref<string | null>(null)
// A saved code that is not in the list any more is shown as well.
const text = computed(() => typed.value ?? (model.value ? t('currency.code_and_name', { code: model.value, name: currencies.nameOf(model.value) }) : ''))
const query = computed(() => (typed.value ?? '').trim())

// --- the options --------------------------------------------------------------------------------------------------
const options = computed<Currency[]>(() => searchCurrencies(offered.value, query.value))
const ready = computed(() => currencies.list.value !== null)

const field = ref<HTMLElement | null>(null)
const input = ref<HTMLInputElement | null>(null)
const popup = ref<HTMLElement | null>(null)
const box = useCombobox(field, popup, {
  count: () => options.value.length,
  start: () => (query.value ? 0 : options.value.findIndex((currency) => currency.code === model.value)),
  choose: (index) => {
    model.value = options.value[index]?.code ?? null
    typed.value = null
  },
})
watch(options, () => {
  if (box.open.value) box.restart()
})

function onClick(): void {
  if (props.disabled) return
  if (!box.open.value) input.value?.select()
  if (currencies.error.value) void currencies.load()
  box.show()
}

function onInput(event: Event): void {
  typed.value = (event.target as HTMLInputElement).value
  box.show()
}

function onBlur(): void {
  // Emptied on purpose, and left: no currency.
  if (typed.value !== null && query.value === '' && !props.required) model.value = null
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
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="hint" :error="error" :required="required" :hide-label="hideLabel">
    <div ref="field" class="relative">
      <input
        :id="id"
        ref="input"
        type="text"
        role="combobox"
        autocomplete="off"
        autocapitalize="off"
        spellcheck="false"
        aria-autocomplete="list"
        aria-haspopup="listbox"
        :name="name"
        :aria-expanded="box.open.value"
        :aria-controls="box.open.value ? box.listId : undefined"
        :aria-activedescendant="box.activeId.value"
        :aria-describedby="describedBy"
        :aria-invalid="invalid || undefined"
        :aria-required="required || undefined"
        :disabled="disabled"
        :placeholder="t('currency.picker.placeholder')"
        :value="text"
        class="min-h-12 w-full rounded-button border bg-ground ps-4 pe-12 text-start text-body text-ellipsis text-ink disabled:bg-surface disabled:text-muted"
        :class="invalid ? 'border-danger' : 'border-muted/70'"
        data-testid="currency-picker"
        @click="onClick"
        @input="onInput"
        @keydown="box.onKeydown"
        @blur="onBlur"
      >
      <button
        v-if="model && !required && !disabled"
        type="button"
        class="absolute end-0.5 top-1/2 inline-flex size-11 -translate-y-1/2 items-center justify-center rounded-full text-muted hover:text-ink"
        :aria-label="t('currency.picker.clear')"
        :title="t('currency.picker.clear')"
        data-testid="currency-clear"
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
        data-testid="currency-options"
        @mousedown.prevent
      >
        <p v-if="currencies.pending.value" role="status" class="px-3 py-2.5 text-body text-muted">{{ t('states.loading') }}</p>
        <UiErrorState v-else-if="currencies.error.value" :error="currencies.error.value" class="px-3" @retry="currencies.load()" />
        <p v-else-if="ready && !options.length" role="status" class="px-3 py-2.5 text-body text-muted">{{ t('currency.search.none', { query }) }}</p>
        <ul v-show="options.length" :id="box.listId" role="listbox" :aria-label="label">
          <li
            v-for="(currency, index) in options"
            :id="box.optionId(index)"
            :key="currency.code"
            role="option"
            :aria-selected="currency.code === model"
            class="flex min-h-11 cursor-pointer items-center gap-3 rounded-nav px-3 py-1.5 text-body"
            :class="index === box.active.value ? 'bg-primary-soft text-primary-strong' : 'text-ink'"
            :data-option="currency.code"
            @mousemove="box.active.value = index"
            @click="box.choose(index)"
          >
            <span class="w-10 shrink-0 font-semibold">{{ currency.code }}</span>
            <span class="min-w-0 flex-1 break-words">{{ currency.name }}</span>
            <UiIcon v-if="currency.code === model" name="check" :size="20" />
          </li>
        </ul>
      </div>
    </div>
  </UiField>
</template>
