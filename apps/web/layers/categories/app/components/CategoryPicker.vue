<script setup lang="ts">
import { X } from '@lucide/vue'
import type { Category, CategoryKind } from '../types/categories'

// A field to choose one category by typing or from the list, for the forms of other layers. The value is the
// category's id, or null. The list is loaded and shared by itself (useCategories()), and asked for again behind the
// one that is shown when somebody opens it after a while.
//
//   <CategoryPicker v-model="line.category_id" kind="expense" :label="t('transactions.category')"
//                   :error="form.fieldError('category_id')" />
//
//   kind       `expense` or `income`. When it changes, a value of the other kind is taken out (null is emitted).
//   required   no way to leave it empty; without it the field has a clear button
//   create     offers "Add a category" to who may add one (default on). It opens the form of a new category and
//              chooses what was saved.
//   label, hint, error, disabled, hideLabel   as on <UiInput>
//
// Categories inside another are listed under it. Archived ones, and those of money that only changes hands, are left
// out, except the one the record has already: the API lets a record keep that.
const model = defineModel<string | null>({ default: null })

const props = withDefaults(
  defineProps<{
    kind: CategoryKind
    label: string
    hint?: string
    error?: string | null
    required?: boolean
    disabled?: boolean
    hideLabel?: boolean
    create?: boolean
  }>(),
  { hint: undefined, error: undefined, required: false, disabled: false, hideLabel: false, create: true },
)

const { t } = useI18n()
const { can } = useCapabilities()
const categories = useCategories()

onMounted(() => void categories.load())

const selected = computed(() => categories.find(model.value))
const ready = computed(() => categories.list.value !== null)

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

// A record can name a category that was added elsewhere after the list was loaded.
const askedFor = new Set<string>()
watch(
  [model, ready],
  ([id]) => {
    if (!id || !ready.value || selected.value || askedFor.has(id)) return
    askedFor.add(id)
    void categories.refresh()
  },
  { immediate: true },
)
watch([() => props.kind, selected], ([kind, category]) => {
  if (category && category.kind !== kind) set(null)
})

// --- the text in the field ----------------------------------------------------------------------------------------
const nameOf = (category: Category): string => {
  const parent = categories.find(category.parent_id)
  return parent ? t('categories.inside', { name: category.name, parent: parent.name }) : category.name
}
const selectedText = computed(() => {
  if (selected.value) return nameOf(selected.value)
  return model.value && ready.value ? t('categories.picker.unknown') : ''
})
/** What is being typed; null while the field shows the choice. */
const typed = ref<string | null>(null)
const text = computed(() => typed.value ?? selectedText.value)
const query = computed(() => (typed.value ?? '').trim())

// --- the options --------------------------------------------------------------------------------------------------
type Option = { key: string; category: Category | null; matches: boolean }

const options = computed<Option[]>(() => {
  const isKept = (category: Category): boolean => [model.value, kept.value].includes(category.id)
  const offered = (categories.list.value ?? [])
    .filter((category) => category.is_counted || isKept(category))
    .map((category) => (category.is_archived && isKept(category) ? { ...category, is_archived: false } : category))
  const rows = filterTree(categoryTree(offered, props.kind), { archived: false, query: query.value }).flatMap((node) => [node.category, ...node.children])
  const result: Option[] = rows.map((category) => ({ key: category.id, category: categories.find(category.id), matches: nameMatches(category.name, query.value) }))
  if (props.create && ready.value && can('categories.create')) result.push({ key: 'new', category: null, matches: true })
  return result
})
const nothingFound = computed(() => ready.value && !options.value.some((option) => option.category))

const field = ref<HTMLElement | null>(null)
const input = ref<HTMLInputElement | null>(null)
const popup = ref<HTMLElement | null>(null)
const box = useCombobox(field, popup, {
  count: () => options.value.length,
  start: () => {
    const wanted = nameKey(query.value)
    const exact = wanted ? options.value.findIndex((option) => option.category && nameKey(option.category.name) === wanted) : -1
    if (exact !== -1) return exact
    const at = options.value.findIndex((option) => (query.value ? option.matches : option.key === model.value))
    return at === -1 && query.value ? 0 : at
  },
  choose: (index) => {
    const option = options.value[index]
    if (!option) return
    if (option.category) set(option.category.id)
    else openForm()
    typed.value = null
  },
})
let markedFor = ''
watch(options, (now, before) => {
  // A newer list behind the same search leaves the mark on the option it is on.
  const marked = query.value === markedFor ? before[box.active.value]?.key : undefined
  markedFor = query.value
  if (!box.open.value) return
  const at = marked ? now.findIndex((option) => option.key === marked) : -1
  if (at === -1) box.restart()
  else box.active.value = at
})
watch(box.open, (isOpen) => {
  if (isOpen) void categories.freshen()
})

function onClick(): void {
  if (props.disabled || !categories.canView.value) return
  if (!box.open.value) input.value?.select()
  if (categories.error.value) void categories.refresh()
  box.show()
}

function onInput(event: Event): void {
  typed.value = (event.target as HTMLInputElement).value
  box.show()
}

function onBlur(): void {
  // Emptied on purpose, and left: no category.
  if (typed.value !== null && query.value === '' && !props.required) set(null)
  typed.value = null
  box.hide()
}

function clear(): void {
  set(null)
  typed.value = null
  input.value?.focus()
}

// --- a new category -----------------------------------------------------------------------------------------------
const formOpen = ref(false)
// Stays once it was opened: a dialog that closes gives the focus back to this field, one that is removed does not.
const formNeeded = ref(false)
const newName = ref('')

function openForm(): void {
  newName.value = query.value
  formNeeded.value = true
  formOpen.value = true
}

function onSaved(category: Category): void {
  if (category.kind === props.kind) set(category.id)
}
</script>

<template>
  <div>
    <UiField v-slot="{ id, describedBy, invalid }" :label="label" :hint="categories.canView.value ? hint : t('categories.picker.no_access')" :error="error" :required="required" :hide-label="hideLabel">
      <div ref="field" class="relative">
        <CategoryIcon v-if="selected && typed === null" :icon="selected.icon" :color="selected.color" size="sm" class="pointer-events-none absolute start-3.5 top-1/2 -translate-y-1/2" />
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
          :aria-describedby="describedBy"
          :aria-invalid="invalid || undefined"
          :aria-required="required || undefined"
          :disabled="disabled || !categories.canView.value"
          :placeholder="t('categories.picker.placeholder')"
          :value="text"
          class="min-h-11 w-full rounded-field border bg-ground pe-12 text-start text-body text-ellipsis text-ink disabled:bg-surface disabled:text-muted"
          :class="[invalid ? 'border-danger' : 'border-muted/70', selected && typed === null ? 'ps-12' : 'ps-4']"
          data-testid="category-picker"
          @click="onClick"
          @input="onInput"
          @keydown="box.onKeydown"
          @blur="onBlur"
        >
        <button
          v-if="model && !required && !disabled"
          type="button"
          class="absolute end-0.5 top-1/2 inline-flex size-11 -translate-y-1/2 items-center justify-center rounded-full text-muted hover:text-ink"
          :aria-label="t('categories.picker.clear')"
          :title="t('categories.picker.clear')"
          data-testid="category-clear"
          @click="clear"
        >
          <UiIcon :icon="X" :size="20" />
        </button>
        <UiIcon v-else name="chevron-down" :size="20" class="pointer-events-none absolute end-3.5 top-1/2 -translate-y-1/2 text-muted" />

        <div
          v-if="box.open.value"
          ref="popup"
          popover="manual"
          class="fixed inset-auto z-50 m-0 overflow-y-auto rounded-field border border-line bg-ground p-1.5 text-ink"
          data-testid="category-options"
          @mousedown.prevent
        >
          <p v-if="categories.pending.value" role="status" class="px-3 py-2.5 text-body text-muted">{{ t('states.loading') }}</p>
          <UiErrorState v-else-if="categories.error.value" :error="categories.error.value" class="px-3" @retry="categories.refresh()" />
          <p v-else-if="nothingFound" role="status" class="px-3 py-2.5 text-body text-muted">{{ query ? t('categories.search.none', { query }) : t(`categories.empty.${kind}`) }}</p>
          <ul v-show="options.length" :id="box.listId" role="listbox" :aria-label="label">
            <li
              v-for="(option, index) in options"
              :id="box.optionId(index)"
              :key="option.key"
              role="option"
              :aria-selected="option.key === model"
              :aria-label="option.category?.parent_id ? nameOf(option.category) : undefined"
              class="flex min-h-11 cursor-pointer items-center gap-2.5 rounded-nav px-3 py-1.5 text-body"
              :class="[
                index === box.active.value ? 'bg-primary-soft text-primary-strong' : 'text-ink',
                option.category?.parent_id ? 'ps-9' : 'font-semibold',
                option.key === 'new' ? 'text-primary' : '',
              ]"
              :data-option="option.key"
              @mousemove="box.active.value = index"
              @click="box.choose(index)"
            >
              <template v-if="option.category">
                <CategoryIcon :icon="option.category.icon" :color="option.category.color" size="sm" />
                <span class="min-w-0 flex-1 break-words">{{ option.category.name }}</span>
                <UiStatus v-if="option.category.is_archived">{{ t('categories.archived') }}</UiStatus>
                <UiIcon v-if="option.key === model" name="check" :size="20" />
              </template>
              <template v-else>
                <UiIcon name="plus" :size="22" />
                <span class="min-w-0 flex-1 break-words">{{ query ? t('categories.picker.create_named', { name: query }) : t('categories.add') }}</span>
              </template>
            </li>
          </ul>
        </div>
      </div>
    </UiField>
    <!-- Outside the form this field is in: what is typed there is not part of it. -->
    <Teleport v-if="formNeeded" to="body">
      <CategoryFormDialog v-model:open="formOpen" :kind="kind" fixed-kind :name="newName" @saved="onSaved" />
    </Teleport>
  </div>
</template>
