<script setup lang="ts">
import type { AdminUserDetail } from '#layers/admin/app/types/admin'
import type { ApiData } from '~/types/api'

// What admins keep about a user for the next time they write (PUT /admin/users/{id}/note). The user never sees it. Saving it
// empty removes it.
const props = defineProps<{ user: AdminUserDetail; refresh: () => Promise<unknown> }>()
const emit = defineEmits<{ changed: [user: AdminUserDetail] }>()

const MAX = 2000

const { t } = useI18n()
const api = useAdminApi()
const labels = useAdminLabels()
const toasts = useToasts()
const change = useAdminChange(() => props.refresh())

const saved = computed(() => props.user.support_note?.note ?? '')
const note = ref(saved.value)
// What is there now goes into the field, unless something of one's own is in it.
watch(saved, (now, before) => {
  if (note.value.trim() === before) note.value = now
})
const isDirty = computed(() => note.value.trim() !== saved.value)
const guard = useUnsavedGuard(() => isDirty.value)

async function save(): Promise<void> {
  const text = note.value.trim()
  const { ok, value } = await change.run(() => api.put<ApiData<AdminUserDetail>>(`/users/${encodeURIComponent(props.user.id)}/note`, { note: text || null }), t('admin.users.note.about', { name: isolate(props.user.name) }))
  if (!ok) return
  emit('changed', value.data)
  await nextTick()
  // Unless it was typed on while it was saved.
  if (note.value.trim() === text) note.value = saved.value
  toasts.success(t(text ? 'admin.users.note.saved' : 'admin.users.note.removed'))
}
</script>

<template>
  <UiCard :title="t('admin.users.note.title')" data-testid="support-note">
    <form class="flex flex-col items-start gap-3.5" novalidate @submit.prevent="save">
      <AdminTextarea v-model="note" class="w-full" name="note" :rows="3" :maxlength="MAX" :label="t('admin.users.note.label')" :hint="saved ? t('admin.users.note.empty_hint') : undefined" :error="change.fieldError('note')" />
      <p v-if="user.support_note" class="text-caption text-muted" data-testid="note-by">
        {{ user.support_note.updated_by ? t('admin.users.note.by', { name: isolate(user.support_note.updated_by.name), when: labels.recent(user.support_note.updated_at) }) : labels.recent(user.support_note.updated_at) }}
      </p>
      <UiNotice v-if="change.error.value" kind="danger" class="w-full bg-ground!" data-testid="note-error">{{ change.error.value }}</UiNotice>
      <UiButton type="submit" variant="secondary" class="bg-ground!" :loading="change.pending.value" :disabled="!isDirty" data-testid="save-note">{{ t('admin.users.note.save') }}</UiButton>
    </form>
    <UnsavedQuestion :guard="guard" />
  </UiCard>
</template>
