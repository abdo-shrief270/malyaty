<script setup lang="ts">
import type { CostCenter } from '../../../types/cost-centers'

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const toasts = useToasts()
useHead({ title: () => t('cost_centers.add') })

const root = ref<HTMLElement | null>(null)
usePageFocus(root)
const mayAdd = computed(() => can('cost_centers.view') && can('cost_centers.create'))
const back = computed(() => localePath('/app/assets'))

async function onSaved(one: CostCenter): Promise<void> {
  toasts.success(t('cost_centers.added', { name: isolate(one.name) }))
  await navigateTo(localePath(`/app/assets/${one.id}`), { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="back" :label="t('cost_centers.title')" />
    <UiPageHeader :title="t('cost_centers.add')" />
    <SettingsNoAccess v-if="!mayAdd" />
    <AssetForm v-else @saved="onSaved" @cancel="navigateTo(back)" />
  </div>
</template>
