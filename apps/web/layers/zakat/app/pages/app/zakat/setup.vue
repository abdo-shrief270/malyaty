<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { ZakatProfile } from '../../../types/zakat'

// The first time, and whenever somebody wants to change what counts for their zakat.
const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const toasts = useToasts()
useHead({ title: () => t('zakat.change') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
const mayChange = computed(() => can('zakat.view') && can('zakat.create'))
const back = computed(() => localePath('/app/zakat'))
const profile = useRecord<ZakatProfile | null>(async () => (mayChange.value ? (await api.get<ApiData<ZakatProfile>>('/zakat/profile')).data : null))
async function retry(): Promise<void> {
  await profile.load()
  await giveFocusBack()
}
async function onSaved(): Promise<void> {
  toasts.success(t('common.saved'))
  await navigateTo(back.value, { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="back" :label="t('zakat.title')" />
    <UiPageHeader :title="t('zakat.change')" />
    <SettingsNoAccess v-if="!mayChange" />
    <UiAsync v-else :pending="profile.pending.value" :error="profile.error.value" :empty="false" skeleton="form" @retry="retry">
      <ZakatProfileForm v-if="profile.data.value" :profile="profile.data.value" @saved="onSaved" @cancel="navigateTo(back)" />
    </UiAsync>
  </div>
</template>
