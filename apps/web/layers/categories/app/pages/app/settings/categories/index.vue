<script setup lang="ts">
import type { Category, CategoryKind } from '../../../../types/categories'

// The categories of the workspace (packages/contracts/openapi/categories.yaml): expenses and income apart, main categories with
// the ones inside them. What a person may do with each comes from its `can`; adding needs `categories.create`, and the
// order, which moves everybody's, `categories.update` with `categories.manage`.
const { t } = useI18n()
const { can } = useCapabilities()
const categories = useCategories()
const toasts = useToasts()
const describe = useApiErrorMessage()
const id = useId()

useHead({ title: () => t('categories.title') })

const canCreate = computed(() => can('categories.create'))
const canOrder = computed(() => can('categories.update') && can('categories.manage'))

// Another screen may have loaded the list a while ago: show it, and ask for the newest behind it.
onMounted(() => void (categories.list.value ? categories.refresh() : categories.load()))

// --- what is shown ------------------------------------------------------------------------------------------------
const kind = ref<CategoryKind>('expense')
const query = ref('')
const archived = ref(false)
const ordering = ref(false)

/** The button of the kind that is shown, which is always there. */
const shownKind = '[data-testid^="kind-"][aria-pressed="true"]'
const placeOf = (id = '') => rowPlace('data-category-id', id, `[data-testid="add-category"], ${shownKind}`)

const treeOf = (of: CategoryKind) => categoryTree(categories.list.value ?? [], of)
const nodes = computed(() => filterTree(treeOf(kind.value), { archived: archived.value, query: query.value }))
const archivedCount = computed(() => (categories.list.value ?? []).filter((category) => category.kind === kind.value && category.is_archived).length)
const hasAny = computed(() => (categories.list.value ?? []).some((category) => category.kind === kind.value && !category.is_archived))

// A search that finds nothing here says where it would.
const matchesIn = (of: CategoryKind, inArchive: boolean): number =>
  filterTree(treeOf(of), { archived: inArchive, query: query.value }).reduce((sum, node) => sum + node.children.length + (node.category.is_archived === inArchive && nameMatches(node.category.name, query.value) ? 1 : 0), 0)
const elsewhere = computed(() => {
  if (!query.value.trim() || nodes.value.length) return []
  const other: CategoryKind = kind.value === 'expense' ? 'income' : 'expense'
  return [
    { kind: other, archived: false, label: t(`categories.search.in_${other}`) },
    { kind: kind.value, archived: !archived.value, label: t(archived.value ? 'categories.search.in_active' : 'categories.search.in_archive') },
  ].filter((place) => matchesIn(place.kind, place.archived) > 0)
})

function look(place: { kind: CategoryKind; archived: boolean }): void {
  kind.value = place.kind
  archived.value = place.archived
  void keepFocus(shownKind)
}

watch([kind, archivedCount], () => {
  if (!archivedCount.value) archived.value = false
})

// Main categories are closed until somebody opens them; a search and the archive show everything they found.
const openIds = ref<Set<string>>(new Set())
const pinned = computed(() => !!query.value.trim() || archived.value)
const isOpen = (category: Category): boolean => pinned.value || openIds.value.has(category.id)
function toggle(category: Category): void {
  const next = new Set(openIds.value)
  if (!next.delete(category.id)) next.add(category.id)
  openIds.value = next
}

// --- order --------------------------------------------------------------------------------------------------------
const order = useCategoryOrder()
const spoken = ref('')

function startOrdering(): void {
  query.value = ''
  archived.value = false
  spoken.value = ''
  ordering.value = true
  void keepFocus('[data-testid="order-done"]')
}

function stopOrdering(): void {
  ordering.value = false
  void keepFocus('[data-testid="order-start"]')
}

async function move(category: Category, step: -1 | 1): Promise<void> {
  const siblings = () => (category.parent_id ? (nodes.value.find((node) => node.category.id === category.parent_id)?.children ?? []) : nodes.value.map((node) => node.category)).map((item) => item.id)
  if (!order.move(category, siblings(), step)) return
  const now = siblings()
  spoken.value = t('categories.order.moved', { name: category.name, position: now.indexOf(category.id) + 1, total: now.length })
  // The row went to another place in the page and took the focus off its button; at an end that button is off.
  await nextTick()
  const buttons = [step, -step].map((side) => document.querySelector<HTMLButtonElement>(`[data-category-id="${category.id}"] [data-move="${side}"]`))
  buttons.find((button) => button && !button.disabled)?.focus()
}

// --- add and change -----------------------------------------------------------------------------------------------
const formOpen = ref(false)
const askOpen = ref(false)
const editing = ref<Category | null>(null)
const addTo = ref<string | null>(null)

// The button that opened a dialog can be gone when it closes: with its row, or the empty list it stood in.
let giveBack = placeOf()
watch([formOpen, askOpen], (open) => {
  if (!open.includes(true)) void giveBack()
})

function add(parent: Category | null = null): void {
  editing.value = null
  addTo.value = parent?.id ?? null
  giveBack = placeOf()
  formOpen.value = true
}

function edit(category: Category): void {
  editing.value = category
  giveBack = placeOf(category.id)
  formOpen.value = true
}

// What was saved is on screen, wherever it went.
function onSaved(category: Category): void {
  if (!editing.value) giveBack = placeOf(category.id)
  kind.value = category.kind
  if (!category.is_archived) archived.value = false
  if (query.value && !nameMatches(category.name, query.value)) query.value = ''
  if (category.parent_id) openIds.value = new Set([...openIds.value, category.parent_id])
}

// --- archive, restore, delete ---------------------------------------------------------------------------------------
const target = ref<Category | null>(null)
const asking = ref<'archive' | 'remove'>('archive')
const ask = useFormSubmit()

function question(what: 'archive' | 'remove', category: Category): void {
  target.value = category
  asking.value = what
  giveBack = placeOf(category.id)
  inUse.value = false
  ask.clear()
  askOpen.value = true
}

const activeInside = computed(() => (categories.list.value ?? []).filter((item) => item.parent_id === target.value?.id && !item.is_archived).length)
// What is recorded in a category keeps it from being deleted; archiving does what the person wants.
const inUse = ref(false)
const instead = computed(() => inUse.value && !!target.value?.can.archive && !target.value.is_archived)

const dialog = computed(() => {
  const name = target.value?.name ?? ''
  if (inUse.value) {
    return {
      title: t('categories.in_use.title', { name }),
      message: t(instead.value ? 'categories.in_use.text' : target.value?.is_archived ? 'categories.in_use.archived' : 'categories.in_use.ask_manager'),
      confirm: t('categories.in_use.action'),
    }
  }
  if (asking.value === 'remove') return { title: t('categories.remove.title', { name }), message: t('categories.remove.text'), confirm: t('common.delete') }
  return {
    title: t('categories.archive.title', { name }),
    message: activeInside.value ? t('categories.archive.text_inside', { count: activeInside.value }) : t('categories.archive.text'),
    confirm: t('categories.archive.action'),
  }
})

async function confirm(): Promise<void> {
  const category = target.value
  if (!category) return
  const archive = asking.value === 'archive' || instead.value
  const { ok } = await ask.run(async () => {
    if (archive) await categories.setArchived(category.id, true)
    else await categories.remove(category.id)
  })
  if (!ok) {
    inUse.value ||= !archive && ask.errorCode.value === 'category_in_use'
    if (inUse.value && !archive) ask.clear()
    return
  }
  askOpen.value = false
  toasts.success(t(archive ? 'categories.archive.done' : 'categories.remove.done', { name: category.name }))
}

const restoring = ref<string | null>(null)
const rowErrors = ref<Record<string, string>>({})

async function restore(category: Category): Promise<void> {
  const back = placeOf(category.id)
  restoring.value = category.id
  rowErrors.value = {}
  const inside = (categories.list.value ?? []).some((item) => item.parent_id === category.id && item.is_archived)
  try {
    await categories.setArchived(category.id, false)
    toasts.success(t(inside ? 'categories.restore.done_inside' : 'categories.restore.done', { name: category.name }))
  } catch (cause) {
    rowErrors.value = { [category.id]: describe(cause) }
  } finally {
    restoring.value = null
    void back()
  }
}
</script>

<template>
  <SettingsNoAccess v-if="!categories.canView.value" />
  <UiCard v-else :title="t('categories.title')" :description="t('categories.text')">
    <template v-if="canCreate && !ordering" #action>
      <UiButton size="sm" icon="plus" data-testid="add-category" @click="add()">{{ t('categories.add') }}</UiButton>
    </template>
    <CategoriesTabs />

    <UiAsync :pending="categories.pending.value" :error="categories.error.value" :skeleton-count="8" @retry="categories.refresh()">
      <div class="mb-2 flex flex-col gap-3">
        <div class="flex flex-wrap items-center gap-2" role="group" :aria-label="t('categories.filter')">
          <CategoryFilterChip v-for="option in ['expense', 'income'] as const" :key="option" :label="t(`categories.kinds.${option}`)" :pressed="kind === option" :data-testid="`kind-${option}`" @click="kind = option" />
          <template v-if="!ordering">
            <CategoryFilterChip v-if="archivedCount" :label="t('categories.show_archived', { count: archivedCount })" :pressed="archived" data-testid="show-archived" @click="archived = !archived" />
            <UiButton v-if="canOrder && hasAny" variant="link" class="ms-auto" data-testid="order-start" @click="startOrdering">{{ t('categories.order.start') }}</UiButton>
          </template>
        </div>
        <div v-if="ordering" class="flex flex-wrap items-center justify-between gap-3 rounded-tile bg-ground p-4">
          <p class="min-w-0 flex-1 text-body text-ink">{{ t('categories.order.text') }}</p>
          <UiButton size="sm" data-testid="order-done" @click="stopOrdering">{{ t('categories.order.done') }}</UiButton>
        </div>
        <div v-else class="max-w-md">
          <UiInput v-model="query" type="search" name="search" :label="t('categories.search.label')" hide-label :placeholder="t('categories.search.label')" :maxlength="100" />
        </div>
      </div>
      <p class="sr-only" role="status" data-testid="order-status">{{ spoken }}</p>
      <p v-if="archived" class="mb-1 text-caption text-muted">{{ t('categories.archived_text') }}</p>

      <ul v-if="nodes.length" class="divide-y divide-line" data-testid="categories">
        <li v-for="(node, index) in nodes" :key="node.category.id">
          <CategoryRow
            :category="node.category"
            :inside="node.children.map((child) => child.name)"
            :expanded="isOpen(node.category)"
            :pinned="pinned"
            :controls="`${id}-${node.category.id}`"
            :ordering="ordering"
            :first="index === 0"
            :last="index === nodes.length - 1"
            :busy="restoring === node.category.id"
            :error="rowErrors[node.category.id]"
            @toggle="toggle(node.category)"
            @edit="edit(node.category)"
            @restore="restore(node.category)"
            @remove="question('remove', node.category)"
            @move="(step) => move(node.category, step)"
          />
          <ul v-if="node.children.length && isOpen(node.category)" :id="`${id}-${node.category.id}`" class="mb-2 divide-y divide-line border-t border-line" :aria-label="node.category.name">
            <li v-for="(child, at) in node.children" :key="child.id">
              <CategoryRow
                :category="child"
                :ordering="ordering"
                :first="at === 0"
                :last="at === node.children.length - 1"
                :busy="restoring === child.id"
                :error="rowErrors[child.id]"
                @edit="edit(child)"
                @restore="restore(child)"
                @remove="question('remove', child)"
                @move="(step) => move(child, step)"
              />
            </li>
            <li v-if="canCreate && !ordering && !pinned" class="ps-4 sm:ps-8">
              <UiButton variant="link" icon="plus" :data-testid="`add-inside-${node.category.id}`" @click="add(node.category)">{{ t('categories.add_inside', { name: node.category.name }) }}</UiButton>
            </li>
          </ul>
        </li>
      </ul>
      <div v-else-if="query.trim()" class="flex flex-col items-start gap-3 py-2" data-testid="no-match">
        <p role="status" class="text-body text-muted">{{ t('categories.search.none', { query: query.trim() }) }}</p>
        <div v-if="elsewhere.length" class="flex flex-wrap gap-2">
          <UiButton v-for="place in elsewhere" :key="place.label" variant="secondary" size="sm" data-testid="look-elsewhere" @click="look(place)">{{ place.label }}</UiButton>
        </div>
      </div>
      <UiEmptyState v-else :message="t(`categories.empty.${kind}`)" :action-label="canCreate ? t('categories.add') : undefined" @action="add()" />
    </UiAsync>

    <CategoryFormDialog
      v-model:open="formOpen"
      :category="editing"
      :kind="kind"
      :parent-id="addTo"
      @saved="onSaved"
      @archive="(category) => question('archive', category)"
      @remove="(category) => question('remove', category)"
    />
    <UiConfirmDialog
      v-model:open="askOpen"
      :title="dialog.title"
      :message="dialog.message"
      :confirm-label="dialog.confirm"
      :danger="asking === 'remove' && !inUse"
      :pending="ask.pending.value"
      :error="ask.error.value"
      :confirm-disabled="inUse && !instead"
      @confirm="confirm"
    />
  </UiCard>
</template>
