<script setup lang="ts">
import type { ApiData, ApiPage } from '~/types/api'
import type { Tag } from '../../../../types/categories'

// The tags of the workspace (packages/contracts/openapi/categories.yaml): free words on entries. Adding needs
// `categories.create`; renaming and deleting follow the `can` of each tag. Deleting takes it off every entry.
const { t } = useI18n()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()

useHead({ title: () => t('categories.tags.title') })

const canView = computed(() => can('categories.view'))
const canCreate = computed(() => can('categories.create'))

// The list waits for a pause in the typing.
const search = ref('')
const wanted = ref('')
let timer: number | undefined
watch(search, (text) => {
  window.clearTimeout(timer)
  timer = window.setTimeout(() => (wanted.value = text.trim()), 300)
})
onBeforeUnmount(() => window.clearTimeout(timer))

const tags = useCursorList<Tag>(
  (cursor) =>
    canView.value
      ? api.get<ApiPage<Tag>>('/tags', { query: { cursor, limit: 50, filter: { name: tagFilter(wanted.value) } } })
      : Promise.resolve({ data: [], meta: { next_cursor: null } }),
  { watch: [wanted] },
)

/** Shows everything again, from the first page: the place of a new or renamed tag is the API's to know. */
async function showAll(): Promise<void> {
  window.clearTimeout(timer)
  search.value = ''
  window.clearTimeout(timer)
  if (wanted.value) wanted.value = ''
  else await tags.reload()
}

/** Sends a change. Somebody else deleted the tag, or no answer came back: the list on screen is behind. */
async function change<T>(send: () => Promise<T>): Promise<T> {
  try {
    return await send()
  } catch (cause) {
    if (isAnswerLost(cause) || (isApiError(cause) && cause.is('not_found'))) void tags.reload()
    throw cause
  }
}

// The button that opened a dialog can be gone when it closes: with its row, or the empty list it stood in.
const placeOf = (id = '') => rowPlace('data-tag-id', id, '[data-testid="add-tag"], [data-testid="tab-tags"]')
let giveBack = placeOf()

// --- add and rename -------------------------------------------------------------------------------------------------
const formId = useId()
const formOpen = ref(false)
const editing = ref<Tag | null>(null)
const name = ref('')
const form = useFormSubmit()
/** The name of a new one no answer came back for: it may be there. */
const unsure = ref<string | null>(null)

function openForm(tag: Tag | null): void {
  editing.value = tag
  name.value = tag?.name ?? ''
  form.clear()
  unsure.value = null
  giveBack = placeOf(tag?.id)
  formOpen.value = true
}

async function save(): Promise<void> {
  const tag = editing.value
  const body = { name: name.value.trim() }
  unsure.value = null
  const { ok, value } = await form.run(() =>
    change(async () => (await (tag ? api.patch<ApiData<Tag>>(`/tags/${tag.id}`, body) : api.post<ApiData<Tag>>('/tags', body))).data).catch((cause: unknown) => {
      if (!tag && isAnswerLost(cause)) unsure.value = body.name
      throw cause
    }),
  )
  if (!ok) return
  formOpen.value = false
  toasts.success(tag ? t('common.saved') : t('categories.tags.added', { name: value.name }))
  // A renamed one stays where the person sees it.
  if (tag) tags.items.value = tags.items.value.map((item) => (item.id === value.id ? value : item))
  else await showAll()
}

// --- delete ---------------------------------------------------------------------------------------------------------
const target = ref<Tag | null>(null)
const askOpen = ref(false)
const ask = useFormSubmit()
watch([formOpen, askOpen], (open) => {
  if (!open.includes(true)) void giveBack()
})

function question(tag: Tag): void {
  target.value = tag
  ask.clear()
  giveBack = placeOf(tag.id)
  askOpen.value = true
}

async function remove(): Promise<void> {
  const tag = target.value
  if (!tag) return
  const { ok } = await ask.run(() => change(() => api.delete(`/tags/${tag.id}`)))
  if (!ok) return
  askOpen.value = false
  toasts.success(t('categories.tags.deleted', { name: tag.name }))
  tags.items.value = tags.items.value.filter((item) => item.id !== tag.id)
  if (!tags.items.value.length) await tags.reload()
}
</script>

<template>
  <SettingsNoAccess v-if="!canView" />
  <UiCard v-else :title="t('categories.tags.title')" :description="t('categories.tags.text')">
    <template v-if="canCreate" #action>
      <UiButton size="sm" icon="plus" data-testid="add-tag" @click="openForm(null)">{{ t('categories.tags.add') }}</UiButton>
    </template>
    <CategoriesTabs />

    <div class="mb-2 max-w-md">
      <UiInput v-model="search" type="search" name="search" :label="t('categories.tags.search')" hide-label :placeholder="t('categories.tags.search')" :maxlength="50" />
    </div>

    <UiAsync :pending="tags.pending.value" :error="tags.error.value" :empty="!tags.items.value.length" @retry="tags.reload()">
      <template #empty>
        <p v-if="wanted" role="status" class="py-2 text-body text-muted" data-testid="no-match">{{ t('categories.search.none', { query: wanted }) }}</p>
        <UiEmptyState v-else :message="t('categories.tags.empty')" :action-label="canCreate ? t('categories.tags.add') : undefined" @action="openForm(null)" />
      </template>
      <UiList data-testid="tags">
        <UiListRow v-for="tag in tags.items.value" :key="tag.id" :title="tag.name" :data-tag-id="tag.id">
          <template #end>
            <UiButton v-if="tag.can.update" variant="secondary" size="sm" :aria-label="t('categories.tags.rename_of', { name: tag.name })" :data-testid="`tag-rename-${tag.id}`" @click="openForm(tag)">{{ t('categories.tags.rename') }}</UiButton>
            <UiButton v-if="tag.can.delete" variant="secondary" size="sm" :aria-label="t('categories.tags.delete_of', { name: tag.name })" :data-testid="`tag-delete-${tag.id}`" @click="question(tag)">{{ t('common.delete') }}</UiButton>
          </template>
        </UiListRow>
      </UiList>
      <UiLoadMore :has-more="tags.hasMore.value" :loading="tags.loadingMore.value" :error="tags.moreError.value" @more="tags.loadMore()" />
    </UiAsync>

    <UiDialog v-model:open="formOpen" :title="editing ? t('categories.tags.rename_title', { name: editing.name }) : t('categories.tags.add')" :description="editing ? t('categories.tags.rename_text') : undefined" :locked="form.pending.value">
      <form :id="formId" class="flex flex-col gap-4" novalidate data-testid="tag-form" @submit.prevent="save">
        <UiNotice v-if="unsure" kind="attention" data-testid="tag-unsure">{{ t('categories.unsure', { name: unsure }) }}</UiNotice>
        <UiNotice v-else-if="form.error.value && !form.fieldError('name')" kind="danger">{{ form.error.value }}</UiNotice>
        <UiInput v-model="name" :label="t('categories.tags.name')" name="name" required autocomplete="off" :maxlength="50" :error="form.fieldError('name')" />
      </form>
      <template #actions>
        <UiButton variant="secondary" size="sm" :disabled="form.pending.value" @click="formOpen = false">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" :form="formId" size="sm" :loading="form.pending.value" data-testid="tag-save">{{ editing ? t('common.save') : t('categories.tags.add') }}</UiButton>
      </template>
    </UiDialog>
    <UiConfirmDialog
      v-model:open="askOpen"
      :title="t('categories.tags.delete_title', { name: target?.name ?? '' })"
      :message="t('categories.tags.delete_text')"
      :confirm-label="t('common.delete')"
      danger
      :pending="ask.pending.value"
      :error="ask.error.value"
      @confirm="remove"
    />
  </UiCard>
</template>
