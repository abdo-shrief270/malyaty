<script setup lang="ts">
import type { BudgetGroup, Category, CategoryInput, CategoryKind } from '../types/categories'

// Add a category, or change one (`category`). A change sends only what is different. A category the app itself records
// in has a fixed place and purpose: only its name and looks are offered.
//
//   <CategoryFormDialog v-model:open="open" kind="expense" :parent-id="food.id" @saved="(category) => ..." />
//
// `archive` and `remove` are asked for here and carried out by the page, after its own question.
const open = defineModel<boolean>('open', { default: false })

const props = withDefaults(
  defineProps<{
    category?: Category | null
    /** What a new category is for. `fixedKind` leaves no choice about it. */
    kind?: CategoryKind
    fixedKind?: boolean
    /** Where a new category goes, and its name so far. */
    parentId?: string | null
    name?: string
  }>(),
  { category: null, kind: 'expense', fixedKind: false, parentId: null, name: '' },
)

const emit = defineEmits<{ saved: [category: Category]; archive: [category: Category]; remove: [category: Category] }>()

const { t } = useI18n()
const categories = useCategories()
const toasts = useToasts()
const form = useFormSubmit()
const formId = useId()
/** The name of a new one no answer came back for: it may be there. Names can repeat, so trying again could add a second. */
const unsure = ref<string | null>(null)

/** What the fields hold; '' stands for "none" in a select. */
const draft = reactive({ name: '', kind: 'expense' as CategoryKind, parent: '', group: '', icon: null as string | null, color: null as string | null })
// The choices start afresh each time the form opens.
const opened = ref(0)

const isSystem = computed(() => !!props.category?.system_key)
const hasChildren = computed(() => !!props.category && (categories.list.value ?? []).some((item) => item.parent_id === props.category?.id))

// A new one starts with the colour and the budget group of the category it goes into, unless the person chose others.
function inherit(from: Category | null, before: Category | null = null): void {
  if (!from) return
  if (!draft.color || draft.color === before?.color) draft.color = from.color
  if (!draft.group || draft.group === before?.budget_group) draft.group = from.budget_group ?? ''
}

watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    const from = props.category
    form.clear()
    unsure.value = null
    draft.name = from?.name ?? props.name
    draft.kind = from?.kind ?? props.kind
    draft.parent = (from ? from.parent_id : props.parentId) ?? ''
    draft.group = from?.budget_group ?? ''
    draft.icon = from?.icon ?? null
    draft.color = from?.color ?? null
    if (!from) inherit(categories.find(draft.parent))
    opened.value += 1
  },
  { immediate: true },
)

const kinds = computed(() => (['expense', 'income'] as const).map((value) => ({ value, label: t(`categories.kinds.${value}`) })))
// Two levels: only a main category can hold others, and one of money that only changes hands holds none. An archived one takes nothing new, but may be where this one is.
const parents = computed(() =>
  categoryTree(categories.list.value ?? [], draft.kind)
    .map((node) => node.category)
    .filter((item) => item.id !== props.category?.id && item.is_counted && (!item.is_archived || item.id === props.category?.parent_id))
    .map((item) => ({ value: item.id, label: item.is_archived ? t('categories.name_archived', { name: item.name }) : item.name })),
)
const groups = computed(() => (['needs', 'wants', 'savings'] as const).map((value) => ({ value, label: t(`categories.groups.${value}_long`) })))

function changeKind(value: string): void {
  draft.kind = value as CategoryKind
  // The one it was inside is of the other kind.
  draft.parent = ''
}

function changeParent(value: string): void {
  const before = categories.find(draft.parent)
  draft.parent = value
  if (!props.category) inherit(categories.find(value), before)
}

function input(): CategoryInput {
  return {
    name: draft.name.trim(),
    kind: draft.kind,
    parent_id: draft.parent || null,
    icon: draft.icon,
    color: draft.color,
    budget_group: draft.kind === 'expense' ? ((draft.group || null) as BudgetGroup | null) : null,
  }
}

function changes(category: Category): Partial<CategoryInput> {
  return Object.fromEntries(Object.entries(input()).filter(([key, value]) => category[key as keyof CategoryInput] !== value))
}

async function save(): Promise<void> {
  const category = props.category
  unsure.value = null
  const { ok, value } = await form.run(async () => {
    if (!category) {
      const added = input()
      return categories.create(added).catch((cause: unknown) => {
        if (isAnswerLost(cause)) unsure.value = added.name
        throw cause
      })
    }
    const changed = changes(category)
    return Object.keys(changed).length ? categories.update(category.id, changed) : category
  })
  if (!ok) return
  open.value = false
  toasts.success(category ? t('common.saved') : t('categories.added', { name: value.name }))
  emit('saved', value)
}

// The same code means "archive it instead" when deleting; here it is the kind that cannot change.
const failure = computed(() => (form.errorCode.value === 'category_in_use' ? t('categories.form.kind_in_use') : form.error.value))

function leaveFor(event: 'archive' | 'remove'): void {
  if (!props.category) return
  open.value = false
  if (event === 'archive') emit('archive', props.category)
  else emit('remove', props.category)
}
</script>

<template>
  <UiDialog v-model:open="open" :title="category ? t('categories.form.edit_title', { name: category.name }) : t('categories.form.add_title')" :locked="form.pending.value">
    <form :id="formId" :key="opened" class="flex flex-col gap-4" novalidate data-testid="category-form" @submit.prevent="save">
      <UiNotice v-if="isSystem" data-testid="category-system">{{ t('categories.form.system') }}</UiNotice>
      <UiNotice v-if="unsure" kind="attention" data-testid="category-unsure">{{ t('categories.unsure', { name: unsure }) }}</UiNotice>
      <UiNotice v-else-if="failure" kind="danger" data-testid="category-form-error">{{ failure }}</UiNotice>
      <UiInput v-model="draft.name" :label="t('categories.form.name')" name="name" :maxlength="100" required autocomplete="off" :error="form.fieldError('name')" />
      <template v-if="!isSystem">
        <UiSelect
          v-if="!fixedKind"
          :model-value="draft.kind"
          :label="t('categories.form.kind')"
          :options="kinds"
          name="kind"
          :disabled="hasChildren"
          :error="form.fieldError('kind')"
          @update:model-value="(value: string) => changeKind(value)"
        />
        <UiSelect
          :model-value="draft.parent"
          :label="t('categories.form.parent')"
          :options="parents"
          :placeholder="t('categories.form.no_parent')"
          name="parent_id"
          :disabled="hasChildren"
          :hint="hasChildren ? t('categories.form.has_children') : undefined"
          :error="form.fieldError('parent_id')"
          @update:model-value="(value: string) => changeParent(value)"
        />
        <UiSelect
          v-if="draft.kind === 'expense'"
          v-model="draft.group"
          :label="t('categories.form.group')"
          :hint="t('categories.form.group_hint')"
          :options="groups"
          :placeholder="t('categories.groups.none')"
          name="budget_group"
          :error="form.fieldError('budget_group')"
        />
      </template>
      <CategoryIconChoice v-model="draft.icon" :color="draft.color" :error="form.fieldError('icon')" />
      <CategoryColorChoice v-model="draft.color" :error="form.fieldError('color')" />
    </form>
    <div v-if="category && ((category.can.archive && !category.is_archived) || category.can.delete)" class="flex flex-wrap gap-2 border-t border-line pt-4">
      <UiButton v-if="category.can.archive && !category.is_archived" variant="secondary" size="sm" :disabled="form.pending.value" data-testid="category-archive" @click="leaveFor('archive')">{{ t('categories.archive.action') }}</UiButton>
      <UiButton v-if="category.can.delete" variant="secondary" size="sm" :disabled="form.pending.value" data-testid="category-delete" @click="leaveFor('remove')">{{ t('common.delete') }}</UiButton>
    </div>
    <template #actions>
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" @click="open = false">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" :form="formId" size="sm" :loading="form.pending.value" data-testid="category-save">{{ category ? t('common.save') : t('categories.form.add') }}</UiButton>
    </template>
  </UiDialog>
</template>
