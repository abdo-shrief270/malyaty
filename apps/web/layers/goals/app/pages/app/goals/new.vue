<script setup lang="ts">
import type { Goal } from '../../../types/goals'

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const toasts = useToasts()
useHead({ title: () => t('goals.add') })

const root = ref<HTMLElement | null>(null)
usePageFocus(root)
const mayAdd = computed(() => can('goals.view') && can('goals.create'))
const back = computed(() => localePath('/app/goals'))

async function onSaved(goal: Goal): Promise<void> {
  toasts.success(t('goals.added'))
  await navigateTo(localePath(`/app/goals/${goal.id}`), { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="back" :label="t('goals.title')" />
    <UiPageHeader :title="t('goals.add')" />
    <SettingsNoAccess v-if="!mayAdd" />
    <GoalForm v-else @saved="onSaved" @cancel="navigateTo(back)" />
  </div>
</template>
