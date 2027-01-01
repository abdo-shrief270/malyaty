<script setup lang="ts">
import type { Holding } from '../../../types/holdings'

// Adds something that is owned. `?type=` opens it with that kind.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const { can } = useCapabilities()
const toasts = useToasts()
useHead({ title: () => t('worth.form.new_title') })

const root = ref<HTMLElement | null>(null)
usePageFocus(root)
const mayAdd = computed(() => can('holdings.view') && can('holdings.create'))
const back = computed(() => localePath('/app/worth'))
const asked = String(route.query.type ?? '')
const start = isHoldingType(asked) ? asked : 'gold'

async function onSaved(holding: Holding): Promise<void> {
  toasts.success(t('worth.form.added'))
  await navigateTo(localePath(`/app/worth/${holding.id}`), { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="back" :label="t('worth.title')" />
    <UiPageHeader :title="t('worth.form.new_title')" />
    <SettingsNoAccess v-if="!mayAdd" />
    <HoldingForm v-else :start="start" @saved="onSaved" @cancel="navigateTo(back)" />
  </div>
</template>
