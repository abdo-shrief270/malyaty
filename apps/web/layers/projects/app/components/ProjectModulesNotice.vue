<script setup lang="ts">
// What the first project by the hour switched on for the workspace, with a way back for who may switch modules.
const emit = defineEmits<{ answered: [] }>()

const { t } = useI18n()
const { can } = useCapabilities()
const labels = useLabels()
const toasts = useToasts()
const stillHere = useStillHere()
const modules = useProjectModules()
const form = useFormSubmit()

const names = computed(() => labels.list(modules.switchedOn.value.map(labels.moduleName)))

function dismiss(): void {
  modules.switchedOn.value = []
  emit('answered')
}
async function undo(): Promise<void> {
  const name = names.value
  const { ok } = await form.run(modules.undo)
  if (!ok || !stillHere()) return
  toasts.success(t('features.switched_off', { name }))
  emit('answered')
}
</script>

<template>
  <UiNotice v-if="modules.switchedOn.value.length" :title="t('projects.modules.title')" data-testid="modules-notice">
    <p>{{ t('projects.modules.text', { modules: names }) }}</p>
    <p v-if="form.error.value" role="alert" class="text-caption font-semibold text-danger">{{ form.error.value }}</p>
    <template #action>
      <UiButton v-if="can('entitlements.manage')" variant="secondary" size="sm" :loading="form.pending.value" data-testid="modules-undo" @click="undo">{{ t('projects.modules.undo') }}</UiButton>
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="modules-dismiss" @click="dismiss">{{ t('common.dismiss') }}</UiButton>
    </template>
  </UiNotice>
</template>
