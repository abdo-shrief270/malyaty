<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Due } from '../../../../types/contacts'

// Changes one amount somebody owes. Its `can` decides; one that another record made is changed where that record is.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()

useHead({ title: () => t('dues.form.edit_title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const id = String(route.params.id)
const canView = computed(() => can('dues.view'))
/** A loan whose money moved in an account: a new amount changes neither its transaction nor the balance. Only the loan says so. */
const isRecorded = ref(false)
async function load(): Promise<Due> {
  const { data } = await api.get<ApiData<Due>>(`/dues/${id}`)
  if (data.kind === 'loan' && can('people_ledger.view')) {
    await api.get<ApiData<{ transaction: { status: string | null } | null }>>(`/loans/${id}`).then(
      ({ data: { transaction } }) => (isRecorded.value = !!transaction && transaction.status !== 'void'),
      // The form does without: the API refuses what has to stay.
      () => undefined,
    )
  }
  return data
}
const due = useRecord<Due | null>(async () => (canView.value ? load() : null))
const shown = computed(() => due.data.value)
const back = computed(() => localePath(`/app/dues/${id}`))

async function onSaved(): Promise<void> {
  toasts.success(t('common.saved'))
  await navigateTo(back.value, { replace: true })
}

async function retry(): Promise<void> {
  await due.load()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="shown ? back : localePath('/app/dues')" :label="shown ? shown.title : t('dues.title')" />
    <UiPageHeader :title="t('dues.form.edit_title')" />
    <SettingsNoAccess v-if="!canView" />
    <UiSkeleton v-else-if="due.pending.value" shape="form" :count="5" />
    <ContactRecordError v-else-if="!shown" :error="due.error.value" :gone="t('dues.gone')" @retry="retry" />
    <UiNotice v-else-if="shown.origin" data-testid="due-origin">{{ t('dues.origin.changed_there') }}</UiNotice>
    <UiNotice v-else-if="!shown.can.update" kind="attention" data-testid="no-change">{{ t('dues.no_change') }}</UiNotice>
    <DueForm v-else :due="shown" :recorded="isRecorded" :reload="due.refresh" @saved="onSaved" @cancel="navigateTo(back)" />
  </div>
</template>
