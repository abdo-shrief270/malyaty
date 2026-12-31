<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { ScheduledItem } from '../../../../types/scheduled'

// Changes what repeats, from now on: what was recorded stays as it is.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()

useHead({ title: () => t('scheduled.form.edit_title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const id = String(route.params.id)
const canView = computed(() => can('scheduled.view'))
const item = useRecord<ScheduledItem | null>(async () => (canView.value ? (await api.get<ApiData<ScheduledItem>>(`/scheduled-items/${id}`)).data : null))
const shown = computed(() => item.data.value)
const back = computed(() => localePath(`/app/scheduled/${id}`))

async function onSaved(): Promise<void> {
  toasts.success(t('common.saved'))
  await navigateTo(back.value, { replace: true })
}
async function retry(): Promise<void> {
  await item.load()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="shown ? back : localePath('/app/scheduled')" :label="shown ? shown.title : t('scheduled.title')" />
    <UiPageHeader :title="t('scheduled.form.edit_title')" />
    <SettingsNoAccess v-if="!canView" />
    <UiSkeleton v-else-if="item.pending.value" shape="form" :count="5" />
    <ContactRecordError v-else-if="!shown" :error="item.error.value" :gone="t('scheduled.gone')" @retry="retry" />
    <UiNotice v-else-if="!shown.can.update" kind="attention" data-testid="no-change">{{ t('scheduled.no_change') }}</UiNotice>
    <template v-else>
      <p class="mb-5 max-w-xl text-body text-muted">{{ t('scheduled.form.edit_text') }}</p>
      <ScheduledForm :item="shown" :reload="item.refresh" @saved="onSaved" @cancel="navigateTo(back)" />
    </template>
  </div>
</template>
