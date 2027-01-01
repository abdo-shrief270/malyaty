<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { SharedExpense } from '../../../../types/splits'

// Changes who pays what of a cost. `can.update` decides.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()

useHead({ title: () => t('splits.form.edit_title') })
const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const id = String(route.params.id)
const canView = computed(() => ['shared_expenses.view', 'transactions.view', 'dues.view'].every(can))
const split = useRecord<SharedExpense | null>(async () => (canView.value ? (await api.get<ApiData<SharedExpense>>(`/shared-expenses/${encodeURIComponent(id)}`)).data : null))
const shown = computed(() => split.data.value)
const back = computed(() => localePath(`/app/shared-expenses/${id}`))

async function retry(): Promise<void> {
  await split.load()
  await giveFocusBack()
}
async function onSaved(): Promise<void> {
  toasts.success(t('common.saved'))
  await navigateTo(back.value, { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="shown ? back : localePath('/app/shared-expenses')" :label="shown?.title ?? t('splits.title')" />
    <UiPageHeader :title="t('splits.form.edit_title')" />
    <SettingsNoAccess v-if="!canView" />
    <UiSkeleton v-else-if="split.pending.value" shape="form" :count="4" />
    <ContactRecordError v-else-if="!shown" :error="split.error.value" :gone="t('splits.gone')" @retry="retry" />
    <UiNotice v-else-if="!shown.can.update" kind="attention" data-testid="no-change">{{ t('splits.no_change') }}</UiNotice>
    <SplitForm v-else :split="shown" :reload="split.refresh" @saved="onSaved" @cancel="navigateTo(back)" />
  </div>
</template>
