<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Contact, Due, DueDirection } from '../../../types/contacts'

// Notes an amount somebody owes. `contact` and `direction` in the address are what the page before was about. Files are
// chosen before the amount is saved and sent after it; when some do not arrive, the amount is not saved again: the
// page goes on with the files alone.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
const stillHere = useStillHere()

useHead({ title: () => t('dues.form.add_title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const mayAdd = computed(() => can('dues.view') && can('dues.create') && can('contacts.view'))
// A file goes on an amount its owner may change.
const mayAttach = computed(() => can('attachments.create') && can('dues.update'))
const direction = computed(() => (['receivable', 'payable'] as DueDirection[]).find((item) => item === route.query.direction) ?? null)
const from = typeof route.query.contact === 'string' ? route.query.contact : null

// Without them the form is just as good: the person chooses.
const contact = useLoad(async () => {
  if (!from || !mayAdd.value) return null
  const found = await api.get<ApiData<Contact>>(`/contacts/${encodeURIComponent(from)}`).then(
    ({ data }) => data,
    () => null,
  )
  return found && !found.is_archived ? { id: found.id, name: found.name } : null
})

const files = useAttachmentUploads()
/** The amount, once it is saved and files are on their way to it. */
const saved = shallowRef<Due | null>(null)
const left = computed(() => (saved.value ? files.drafts.value.filter((draft) => draft.status !== 'refused').length : 0))
const guard = useUnsavedGuard(() => left.value > 0)

const openDue = (due: Due) => navigateTo(localePath(`/app/dues/${due.id}`), { replace: true })

async function onSaved(due: Due): Promise<void> {
  toasts.success(t('dues.added'))
  if (!files.sendable.value || !due.can.update) return void openDue(due)
  saved.value = due
  await giveFocusBack()
  // Rejects when the page is left, which is nobody's concern then.
  await files.upload({ type: 'due', id: due.id }).catch(() => undefined)
  if (stillHere()) goOn()
}

/** Everything arrived, here or with "Try again". */
function goOn(): void {
  if (saved.value && !left.value) void openDue(saved.value)
}
watch(left, goOn)

const attachments = computed({ get: () => saved.value?.attachments ?? [], set: (list) => saved.value && (saved.value = { ...saved.value, attachments: list }) })
const loadFiles = async () => (await api.get<ApiData<Due>>(`/dues/${saved.value!.id}`)).data.attachments

const back = computed(() => localePath(from && contact.data.value ? `/app/contacts/${from}` : '/app/dues'))
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="back" :label="from && contact.data.value ? contact.data.value.name : t('dues.title')" />
    <UiPageHeader :title="saved ? saved.title : t('dues.form.add_title')" />
    <SettingsNoAccess v-if="!mayAdd" />
    <UiSkeleton v-else-if="contact.pending.value" shape="form" :count="5" />
    <div v-else-if="saved" class="flex max-w-2xl flex-col gap-[22px]" data-testid="due-files">
      <UiNotice kind="positive">{{ t('dues.form.saved_with_files') }}</UiNotice>
      <AttachmentsPanel v-model:attachments="attachments" type="due" :record-id="saved.id" :can="saved.can" :load="loadFiles" :uploads="files" />
      <div><UiButton data-testid="due-open" @click="openDue(saved)">{{ t('dues.form.open') }}</UiButton></div>
      <UnsavedQuestion :guard="guard" :message="t('dues.form.files_left')" :stay="t('dues.form.files_stay')" />
    </div>
    <DueForm v-else :contact="contact.data.value" :direction="direction" :uploads="mayAttach ? files : undefined" @saved="onSaved" @cancel="navigateTo(back)" />
  </div>
</template>
