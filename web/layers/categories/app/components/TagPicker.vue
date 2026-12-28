<script setup lang="ts">
import { X } from '@lucide/vue'
import type { ApiData, ApiPage } from '~/types/api'
import type { Tag, TagSummary } from '../types/categories'

// A field to choose any number of tags, for the forms of other layers. The value holds `{ id, name }`, as records
// carry their tags; send the ids: `tag_ids: tags.map((tag) => tag.id)`.
//
//   <TagPicker v-model="tags" :label="t('transactions.tags')" :error="form.fieldError('tag_ids')" />
//
//   create     offers a name that is not there yet to who may add tags (default on); it is added at once
//   stayOpen   the list stays open after a choice, for the next one (default on). Off where it covers buttons that come
//              after it, as in a dialog; a click or typing opens it again
//   label, hint, error, disabled, hideLabel   as on <UiInput>
//
// Typing searches the API. Enter or a click adds the marked tag or takes it off again; Backspace in the empty field
// takes off the last one.
const model = defineModel<TagSummary[]>({ default: () => [] })

const props = withDefaults(defineProps<{ label: string; hint?: string; error?: string | null; disabled?: boolean; hideLabel?: boolean; create?: boolean; stayOpen?: boolean }>(), {
  hint: undefined,
  error: undefined,
  disabled: false,
  hideLabel: false,
  create: true,
  stayOpen: true,
})

const { t } = useI18n()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const describe = useApiErrorMessage()
const canView = computed(() => can('categories.view'))

const field = ref<HTMLElement | null>(null)
const input = ref<HTMLInputElement | null>(null)
const popup = ref<HTMLElement | null>(null)

// --- the search -----------------------------------------------------------------------------------------------------
const text = ref('')
const query = computed(() => text.value.trim())
const found = shallowRef<Tag[]>([])
/** What `found` answers; null until the first answer, and after a failure. */
const answered = ref<string | null>(null)
const more = ref(false)
const failure = ref<string | null>(null)
let latest = 0
let timer: number | undefined

async function search(): Promise<void> {
  window.clearTimeout(timer)
  const call = ++latest
  const name = query.value
  try {
    const page = await api.get<ApiPage<Tag>>('/tags', { query: { limit: 20, filter: { name: tagFilter(name) } } })
    if (call !== latest) return
    found.value = page.data
    more.value = page.meta.next_cursor !== null
    answered.value = name
    failure.value = null
  } catch (cause) {
    if (call !== latest) return
    found.value = []
    answered.value = null
    failure.value = describe(cause)
  }
}

watch(query, () => {
  window.clearTimeout(timer)
  failure.value = null
  if (box.open.value) timer = window.setTimeout(() => void search(), 250)
})
onBeforeUnmount(() => window.clearTimeout(timer))

const searching = computed(() => answered.value !== query.value && !failure.value)
const mayAdd = computed(() => props.create && can('categories.create'))
const isNew = computed(() => mayAdd.value && !searching.value && answered.value !== null && nameKey(query.value) !== '' && !found.value.some((tag) => nameKey(tag.name) === nameKey(query.value)))
const count = computed(() => (searching.value ? 0 : found.value.length + (isNew.value ? 1 : 0)))
const has = (id: string): boolean => model.value.some((tag) => tag.id === id)

// --- choosing -------------------------------------------------------------------------------------------------------
const creating = ref(false)
/** Why a new tag did not make it, told after the person went on: the list with its message is closed, or about another name. */
const missed = ref<string | null>(null)

const box = useCombobox(field, popup, {
  count: () => count.value,
  start: () => {
    if (!query.value || searching.value) return -1
    const exact = found.value.findIndex((tag) => nameKey(tag.name) === nameKey(query.value))
    if (exact !== -1) return exact
    // Enter on a tag that is chosen takes it off: only its own name asks for that.
    const other = found.value.findIndex((tag) => !has(tag.id))
    return other === -1 && isNew.value ? found.value.length : other
  },
  choose: (index) => {
    const tag = found.value[index]
    if (tag) {
      if (has(tag.id)) remove(tag.id)
      else {
        add(tag)
        text.value = ''
      }
    } else if (isNew.value) void createTag()
    if (!props.stayOpen) box.hide()
  },
  keepOpen: true,
})
watch([found, isNew], () => {
  if (box.open.value) box.restart()
})
// A tag more or less above the field moves it.
watch(model, box.place, { flush: 'post' })

function add({ id, name }: TagSummary): void {
  model.value = [...model.value, { id, name }]
}

function remove(id: string): void {
  model.value = model.value.filter((tag) => tag.id !== id)
}

function takeOff(id: string): void {
  remove(id)
  // Its button is gone; the focus stays with the field.
  input.value?.focus()
}

async function createTag(): Promise<void> {
  if (creating.value) return
  const name = query.value
  creating.value = true
  failure.value = null
  missed.value = null
  try {
    add((await api.post<ApiData<Tag>>('/tags', { name })).data)
    // What was typed meanwhile is the next one.
    if (query.value === name) text.value = ''
    answered.value = null
    await search()
  } catch (cause) {
    const unsure = isAnswerLost(cause)
    // It may be there: the list shows it then.
    if (unsure && box.open.value) await search()
    const reason = unsure ? t('categories.unsure', { name }) : isApiError(cause) ? (cause.fields.name?.[0] ?? describe(cause)) : describe(cause)
    if (box.open.value && query.value === name) failure.value = reason
    else missed.value = unsure ? reason : t('categories.tags.not_added', { name, reason })
  } finally {
    creating.value = false
  }
}

function show(): void {
  if (props.disabled || !canView.value || (box.open.value && !failure.value)) return
  if (!box.open.value) missed.value = null
  box.show()
  // Tags come and go on other screens and with other people: each opening asks again.
  void search()
}

function onKeydown(event: KeyboardEvent): void {
  const last = model.value.at(-1)
  if (event.key === 'Backspace' && !text.value && last && !event.repeat) {
    remove(last.id)
    return
  }
  if (['ArrowDown', 'ArrowUp'].includes(event.key) && !box.open.value) {
    event.preventDefault()
    show()
    return
  }
  box.onKeydown(event)
}

function onBlur(): void {
  box.hide()
  text.value = ''
}
</script>

<template>
  <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="canView ? hint : t('categories.picker.no_access')" :error="error ?? missed" :hide-label="hideLabel">
    <ul v-if="model.length" class="flex flex-wrap gap-2" :aria-label="t('categories.tags.chosen')" data-testid="tags-chosen">
      <li v-for="tag in model" :key="tag.id" class="max-w-full">
        <button
          v-if="!disabled"
          type="button"
          class="inline-flex min-h-11 max-w-full items-center gap-1.5 rounded-nav bg-primary-soft px-3 text-start text-body text-primary-strong hover:bg-line"
          :aria-label="t('categories.tags.take_off', { name: tag.name })"
          :data-chosen-tag="tag.id"
          @click="takeOff(tag.id)"
        >
          <span class="min-w-0 break-words">{{ tag.name }}</span>
          <UiIcon :icon="X" :size="18" />
        </button>
        <span v-else class="inline-flex min-h-11 items-center rounded-nav bg-surface px-3 text-body text-ink">{{ tag.name }}</span>
      </li>
    </ul>
    <div v-if="!disabled || !model.length" ref="field" class="relative">
      <input
        :id="id"
        ref="input"
        v-model="text"
        type="text"
        role="combobox"
        autocomplete="off"
        :maxlength="50"
        aria-autocomplete="list"
        aria-haspopup="listbox"
        :aria-expanded="box.open.value"
        :aria-controls="box.open.value ? box.listId : undefined"
        :aria-activedescendant="box.activeId.value"
        :aria-describedby="describedBy"
        :aria-invalid="invalid || undefined"
        :disabled="disabled || !canView"
        :placeholder="t(mayAdd ? 'categories.tags.placeholder' : 'categories.tags.search')"
        class="min-h-12 w-full rounded-button border bg-ground ps-4 pe-12 text-start text-body text-ink disabled:bg-surface disabled:text-muted"
        :class="invalid ? 'border-danger' : 'border-muted/70'"
        data-testid="tag-picker"
        @click="show"
        @input="show"
        @keydown="onKeydown"
        @blur="onBlur"
      >
      <UiIcon name="chevron-down" :size="20" class="pointer-events-none absolute end-3.5 top-1/2 -translate-y-1/2 text-muted" />

      <div
        v-if="box.open.value"
        ref="popup"
        popover="manual"
        class="fixed inset-auto z-50 m-0 overflow-y-auto rounded-button border border-line bg-ground p-1.5 text-ink"
        data-testid="tag-options"
        @mousedown.prevent
      >
        <p v-if="failure" role="alert" class="px-3 py-2.5 text-body font-semibold text-danger">{{ failure }}</p>
        <p v-else-if="searching || creating" role="status" class="px-3 py-2.5 text-body text-muted">{{ t('states.loading') }}</p>
        <p v-else-if="!found.length && !isNew" role="status" class="px-3 py-2.5 text-body text-muted">{{ query ? t('categories.search.none', { query }) : t('categories.tags.empty') }}</p>
        <ul v-show="count" :id="box.listId" role="listbox" aria-multiselectable="true" :aria-label="label">
          <li
            v-for="(tag, index) in found"
            :id="box.optionId(index)"
            :key="tag.id"
            role="option"
            :aria-selected="has(tag.id)"
            class="flex min-h-11 cursor-pointer items-center gap-2 rounded-nav px-3 py-1.5 text-body"
            :class="index === box.active.value ? 'bg-primary-soft text-primary-strong' : 'text-ink'"
            :data-option="tag.id"
            @mousemove="box.active.value = index"
            @click="box.choose(index)"
          >
            <span class="min-w-0 flex-1 break-words">{{ tag.name }}</span>
            <UiIcon v-if="has(tag.id)" name="check" :size="20" />
          </li>
          <li
            v-if="isNew"
            :id="box.optionId(found.length)"
            role="option"
            :aria-selected="false"
            class="flex min-h-11 cursor-pointer items-center gap-2 rounded-nav px-3 py-1.5 text-body font-semibold text-primary"
            :class="{ 'bg-primary-soft': box.active.value === found.length }"
            data-option="new"
            @mousemove="box.active.value = found.length"
            @click="box.choose(found.length)"
          >
            <UiIcon name="plus" :size="22" />
            <span class="min-w-0 flex-1 break-words">{{ t('categories.tags.create_named', { name: query }) }}</span>
          </li>
        </ul>
        <p v-if="more && !searching" class="px-3 py-2 text-caption text-muted">{{ t('categories.tags.more') }}</p>
      </div>
    </div>
  </UiField>
</template>
