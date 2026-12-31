<script setup lang="ts">
import type { ProjectWithMilestones } from '../../../types/projects'

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const toasts = useToasts()

useHead({ title: () => t('projects.form.add_title') })

const root = ref<HTMLElement | null>(null)
usePageFocus(root)
const mayAdd = computed(() => can('projects.view') && can('projects.create'))
const back = computed(() => localePath('/app/projects'))

async function onSaved(project: ProjectWithMilestones): Promise<void> {
  toasts.success(t('projects.added'))
  await navigateTo(localePath(`/app/projects/${project.id}`), { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="back" :label="t('projects.title')" />
    <UiPageHeader :title="t('projects.form.add_title')" />
    <SettingsNoAccess v-if="!mayAdd" />
    <ProjectForm v-else @saved="onSaved" @cancel="navigateTo(back)" />
  </div>
</template>
