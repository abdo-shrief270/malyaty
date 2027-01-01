<script setup lang="ts">
// The branches or departments that are put away, to bring them back or to delete one that nothing belongs to.
const props = defineProps<{ unit: 'branches' | 'departments'; items: { id: string; name: string; can: { update: boolean; delete: boolean } }[] }>()
const emit = defineEmits<{ changed: []; remove: [id: string] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const toasts = useToasts()
const form = useFormSubmit()
const stillHere = useStillHere()
const at = ref<string | null>(null)

async function restore({ id, name }: { id: string; name: string }): Promise<void> {
  if (form.pending.value) return
  at.value = id
  const { ok } = await form.run(() => api.patch(`/${props.unit}/${id}`, { is_archived: false }))
  if (!stillHere()) return
  emit('changed')
  if (ok) toasts.success(t(`${props.unit}.restore.done`, { name }))
}
</script>

<template>
  <UiCard v-if="items.length" :title="t(`${unit}.restore.title`)" :description="t(`${unit}.restore.text`)" data-testid="unit-archive">
    <ul class="divide-y divide-line">
      <li v-for="one in items" :key="one.id" class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2.5" :data-archived-id="one.id">
        <p class="min-w-0 flex-1 text-row break-words text-ink"><bdi>{{ one.name }}</bdi></p>
        <div class="flex flex-wrap gap-2">
          <UiButton v-if="one.can.update" variant="secondary" size="sm" :loading="form.pending.value && at === one.id" :aria-label="t('branches.restore.of', { name: one.name })" data-testid="unit-restore" @click="restore(one)">{{ t('branches.restore.action') }}</UiButton>
          <UiButton v-if="one.can.delete" variant="secondary" size="sm" :aria-label="t('branches.remove.of', { name: one.name })" data-testid="unit-delete" @click="$emit('remove', one.id)">{{ t('common.delete') }}</UiButton>
        </div>
        <p v-if="at === one.id && form.error.value" role="alert" class="w-full text-caption font-semibold text-danger">{{ form.error.value }}</p>
      </li>
    </ul>
  </UiCard>
</template>
