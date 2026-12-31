<script setup lang="ts">
import type { ApiPage } from '~/types/api'
import type { Contact } from '../../../types/contacts'
import { noContactFilter } from '../../../utils/contacts'

// The people and companies the workspace deals with (packages/contracts/openapi/contacts.yaml), by name, with what is open with
// each for who may see that. Adding needs `contacts.create`; everything else is on the contact's own page.
const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { current: workspace } = useWorkspaces()
const labels = useLabels()

useHead({ title: () => t('contacts.title') })

const canView = computed(() => can('contacts.view'))
const canCreate = computed(() => can('contacts.create'))

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const filter = useContactFilter()
useKeptFilter(() => (filter.value = noContactFilter()))
const roles = computed(() => contactRoles.map((value) => ({ value, label: t(`contacts.role_filter.${value}`) })))

// The list waits for a pause in the typing.
const wanted = ref(filter.value.search.trim())
let timer: number | undefined
watch(
  () => filter.value.search,
  (text) => {
    window.clearTimeout(timer)
    timer = window.setTimeout(() => (wanted.value = text.trim()), 300)
  },
)
onBeforeUnmount(() => window.clearTimeout(timer))

const contacts = useCursorList<Contact>(
  (cursor) =>
    canView.value
      ? api.get<ApiPage<Contact>>('/contacts', { query: { cursor, limit: 25, filter: { search: wanted.value, role: filter.value.role, is_archived: String(filter.value.archived) } } })
      : Promise.resolve({ data: [], meta: { next_cursor: null } }),
  { watch: [wanted, () => filter.value.role, () => filter.value.archived] },
)
const isFiltered = computed(() => !!wanted.value || !!filter.value.role)

async function showAll(): Promise<void> {
  filter.value = noContactFilter()
  await nextTick()
  window.clearTimeout(timer)
  wanted.value = ''
  await contacts.reload()
  await giveFocusBack()
}

async function retry(): Promise<void> {
  await contacts.reload()
  await giveFocusBack()
}

async function more(): Promise<void> {
  const shown = contacts.items.value.length
  await contacts.loadMore()
  await nextTick()
  // The button was off meanwhile, or is gone: go on with the first new one.
  if (isFocusLost()) root.value?.querySelectorAll<HTMLElement>('[data-contact-id] a')[shown]?.focus()
}

const formOpen = ref(false)

/** A new one opens: what comes next is there. */
const openContact = (contact: Contact) => navigateTo(localePath(`/app/contacts/${contact.id}`))
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiPageHeader :title="t('contacts.title')">
      <template v-if="canCreate && canView" #actions>
        <UiButton icon="plus" data-testid="add-contact" @click="formOpen = true">{{ t('contacts.add') }}</UiButton>
      </template>
    </UiPageHeader>

    <SettingsNoAccess v-if="!canView" />
    <UiCard v-else as="div">
      <div class="mb-3 flex flex-wrap items-center gap-3" role="group" :aria-label="t('contacts.filter')">
        <div class="min-w-56 flex-1 sm:max-w-md">
          <UiInput v-model="filter.search" type="search" name="search" autocomplete="off" :label="t('contacts.search')" hide-label :placeholder="t('contacts.search')" :maxlength="100" />
        </div>
        <div class="min-w-40 flex-1 sm:max-w-56">
          <UiSelect v-model="filter.role as string" :label="t('contacts.role_filter.label')" hide-label :options="roles" :placeholder="t('contacts.role_filter.all')" name="role" />
        </div>
        <CategoryFilterChip :label="t('contacts.archive.filter')" :pressed="filter.archived" data-testid="show-archived" @click="filter.archived = !filter.archived" />
      </div>
      <p v-if="filter.archived" class="mb-1 text-caption text-muted">{{ t('contacts.archive.about') }}</p>

      <UiAsync :pending="contacts.pending.value" :error="contacts.error.value" :empty="!contacts.items.value.length" :skeleton-count="6" @retry="retry">
        <template #empty>
          <div v-if="isFiltered" class="flex flex-col items-start gap-3 py-2" data-testid="no-match">
            <p role="status" class="text-body text-muted">{{ wanted ? t('contacts.none_match', { query: isolate(wanted) }) : t('contacts.none_of_role') }}</p>
            <UiButton variant="secondary" size="sm" data-testid="show-all" @click="showAll">{{ t('contacts.show_all') }}</UiButton>
          </div>
          <UiEmptyState v-else-if="filter.archived" :message="t('contacts.archive.empty')" />
          <UiEmptyState v-else :message="t(canCreate ? 'contacts.empty_add' : 'contacts.empty')" :action-label="canCreate ? t('contacts.add') : undefined" action-icon="user-plus" @action="formOpen = true" />
        </template>
        <UiList data-testid="contacts">
          <!-- The name keeps some room beside the amounts, which go under it when there is not enough. -->
          <UiListRow v-for="contact in contacts.items.value" :key="contact.id" class="relative [&>:nth-child(2)]:min-w-20" :data-contact-id="contact.id">
            <template #start><UiAvatar :name="contact.name" /></template>
            <template #title>
              <NuxtLink :to="localePath(`/app/contacts/${contact.id}`)" class="after:absolute after:inset-0 after:rounded-nav focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ contact.name }}</bdi></NuxtLink>
            </template>
            <template #caption>{{ labels.list(rolesOf(contact).map((role) => t(`contacts.roles.${role}`))) }}</template>
            <template v-if="contact.balance" #end><ContactOpenAmounts :balance="contact.balance" /></template>
          </UiListRow>
        </UiList>
        <UiLoadMore :has-more="contacts.hasMore.value" :loading="contacts.loadingMore.value" :error="contacts.moreError.value" @more="more" />
      </UiAsync>
    </UiCard>

    <ContactFormDialog v-model:open="formOpen" :role="usualRole(workspace?.persona)" @saved="openContact" @unsure="showAll" />
  </div>
</template>
