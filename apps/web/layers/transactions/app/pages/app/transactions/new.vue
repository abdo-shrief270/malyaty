<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Transaction, TransactionStatus, TransactionTemplate } from '../../../types/transactions'

// Records an expense, an income or a transfer. In the address: `type` (the quick actions), `account`, `contact`,
// `project` and `cost_center` (what the page before was about), `template` (one that needs something before it can be used). Files are
// chosen before it is saved and sent after it; when some do not arrive, nothing is saved again: the page goes on with the files alone.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can, field } = useCapabilities()
const accounts = useAccounts()
const names = useNamesOf()
const recorded = useRecorded()
const stillHere = useStillHere()
const back = useTransactionsLink()

useHead({ title: () => t('transactions.form.add_title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const mayAdd = computed(() => can('transactions.view') && can('transactions.create'))
const mayAttach = computed(() => can('attachments.create') && can('transactions.update'))
const asked = (name: string): string => (typeof route.query[name] === 'string' ? route.query[name] : '')

const start = useLoad(async () => {
  if (!mayAdd.value) return null
  await accounts.load()
  if (asked('template')) {
    const { data: template } = await api.get<ApiData<TransactionTemplate>>(`/templates/${encodeURIComponent(asked('template'))}`)
    const [contact, tags] = await Promise.all([names.contact(template.payload.contact_id), names.tags(template.payload.tag_ids)])
    const draft = draftOfTemplate(template.payload, contact, tags)
    // What a feature that is off now has in it: the API takes nothing new for that.
    if (!field('transaction.branch')) draft.branch = null
    for (const line of draft.lines) {
      if (!field('transaction.project')) delete line.project
      if (!field('transaction.cost_center')) delete line.costCenter
      if (!field('transaction.department')) delete line.department
    }
    return { template, draft }
  }
  const draft = emptyDraft(oneOf(asked('type'), transactionTypes) ?? 'expense')
  const account = accounts.find(asked('account'))
  if (account && !account.is_archived) draft.account = account.id
  // Without it the form is just as good: the person chooses.
  if (can('contacts.view')) draft.contact = await names.contact(asked('contact'))
  if (field('transaction.project') && can('projects.view') && draft.type !== 'transfer') {
    const project = await names.project(asked('project'))
    if (project) for (const line of draft.lines) line.project = project.id
  }
  if (field('transaction.cost_center') && can('cost_centers.view') && draft.type === 'expense') {
    const costCenter = await names.costCenter(asked('cost_center'))
    if (costCenter) for (const line of draft.lines) line.costCenter = costCenter.id
  }
  return { template: null, draft }
})
const hasNoAccount = computed(() => accounts.list.value !== null && !accounts.active.value.length)

const files = useAttachmentUploads()
/** The transaction, once it is saved and files are on their way to it. */
const saved = shallowRef<Transaction | null>(null)
const left = computed(() => (saved.value ? files.drafts.value.filter((draft) => draft.status !== 'refused').length : 0))
const guard = useUnsavedGuard(() => left.value > 0)

async function onSaved(transaction: Transaction, status: TransactionStatus): Promise<void> {
  recorded.tell(transaction, status)
  if (!files.sendable.value || !transaction.can.update) return void navigateTo(back.value, { replace: true })
  saved.value = transaction
  await giveFocusBack()
  // Rejects when the page is left, which is nobody's concern then.
  await files.upload({ type: 'transaction', id: transaction.id }).catch(() => undefined)
  if (stillHere()) goOn()
}

/** Everything arrived, here or with "Try again". */
function goOn(): void {
  if (saved.value && !left.value) void navigateTo(back.value, { replace: true })
}
watch(left, goOn)

const attachments = computed({ get: () => saved.value?.attachments ?? [], set: (list) => saved.value && (saved.value = { ...saved.value, attachments: list }) })
const loadFiles = async () => (await api.get<ApiData<Transaction>>(`/transactions/${saved.value!.id}`)).data.attachments

async function retry(): Promise<void> {
  await start.reload()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="back" :label="t('transactions.title')" />
    <UiPageHeader :title="start.data.value?.template?.name ?? t('transactions.form.add_title')" />
    <SettingsNoAccess v-if="!mayAdd" />
    <UiSkeleton v-else-if="start.pending.value" shape="form" :count="5" />
    <ContactRecordError v-else-if="!start.data.value" :error="start.error.value" :gone="t('transactions.templates.gone')" @retry="retry" />
    <div v-else-if="saved" class="flex max-w-2xl flex-col gap-[22px]" data-testid="transaction-files">
      <UiNotice kind="positive">{{ t('transactions.form.saved_with_files') }}</UiNotice>
      <AttachmentsPanel v-model:attachments="attachments" type="transaction" :record-id="saved.id" :can="saved.can" :load="loadFiles" :uploads="files" />
      <div><UiButton :to="back" data-testid="files-done">{{ t('transactions.form.to_list') }}</UiButton></div>
      <UnsavedQuestion :guard="guard" :message="t('transactions.form.files_left')" :stay="t('transactions.form.files_stay')" />
    </div>
    <template v-else-if="hasNoAccount">
      <UiEmptyState v-if="accounts.canCreate.value" :message="t('transactions.form.no_account')" :action-label="t('accounts.add')" :action-to="localePath('/app/accounts')" data-testid="no-account" />
      <UiEmptyState v-else :message="t('transactions.form.no_account_ask')" data-testid="no-account" />
    </template>
    <TransactionForm v-else :start="start.data.value.draft" :template="start.data.value.template" :uploads="mayAttach ? files : undefined" @saved="onSaved" @cancel="navigateTo(back)" />
  </div>
</template>
