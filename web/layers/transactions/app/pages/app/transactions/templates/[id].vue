<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Transaction, TransactionTemplate } from '../../../../types/transactions'

// Makes a template (`new`, with `?from=` out of a transaction) or changes one.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const accounts = useAccounts()
const names = useNamesOf()
const toasts = useToasts()

const id = String(route.params.id)
const isNew = id === 'new'
const from = isNew && typeof route.query.from === 'string' ? route.query.from : null
const title = computed(() => t(isNew ? 'transactions.templates.add_title' : 'transactions.templates.edit_title'))
useHead({ title })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
const mayOpen = computed(() => can('transactions.view') && (!isNew || can('transactions.create')))
const list = computed(() => localePath('/app/transactions/templates'))

const record = useRecord(async () => {
  if (!mayOpen.value) return null
  await accounts.load()
  if (from) {
    const { data } = await api.get<ApiData<Transaction>>(`/transactions/${encodeURIComponent(from)}`)
    // Its lines are of the transaction; those of the template are new.
    const draft = draftOf(data)
    return { template: null, name: data.description ?? '', draft: { ...draft, lines: draft.lines.map(({ category, amount, note }) => newLine({ category, amount, note })) } }
  }
  if (isNew) return { template: null, name: '', draft: emptyDraft('expense') }
  const { data: template } = await api.get<ApiData<TransactionTemplate>>(`/templates/${encodeURIComponent(id)}`)
  const [contact, tags] = await Promise.all([names.contact(template.payload.contact_id), names.tags(template.payload.tag_ids)])
  return { template, name: template.name, draft: draftOfTemplate(template.payload, contact, tags) }
})
const shown = computed(() => record.data.value)

async function onSaved(): Promise<void> {
  toasts.success(t(isNew ? 'transactions.templates.added' : 'common.saved'))
  await navigateTo(list.value, { replace: true })
}

async function retry(): Promise<void> {
  await record.load()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="list" :label="t('transactions.templates.title')" />
    <UiPageHeader :title="title" />
    <SettingsNoAccess v-if="!mayOpen" />
    <UiSkeleton v-else-if="record.pending.value" shape="form" :count="5" />
    <ContactRecordError v-else-if="!shown" :error="record.error.value" :gone="t(from ? 'transactions.gone' : 'transactions.templates.gone')" @retry="retry" />
    <UiNotice v-else-if="shown.template && !shown.template.can.update" kind="attention" data-testid="no-change">{{ t('transactions.templates.no_change') }}</UiNotice>
    <TemplateForm v-else :template="shown.template" :start="shown.draft" :name="shown.name" :reload="record.refresh" @saved="onSaved" @cancel="navigateTo(list)" />
  </div>
</template>
