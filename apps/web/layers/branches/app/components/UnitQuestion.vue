<script setup lang="ts">
// "Are you sure?" before a branch or a department is archived or deleted, and the doing of it. One that something belongs to cannot be
// deleted: then archiving it is offered.
//
//   unit     whose words and address it has
//   changed  it was done, or what the page shows is old
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ unit: 'branches' | 'departments'; target: { id: string; name: string; is_archived: boolean; can: { update: boolean; archive?: boolean } } | null; asking: 'archive' | 'remove' }>()
const emit = defineEmits<{ changed: [] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const toasts = useToasts()
const ask = useFormSubmit()
const stillHere = useStillHere()

const inUse = ref(false)
watch(open, (isOpen) => {
  if (!isOpen) return
  inUse.value = false
  ask.clear()
})
const canArchive = computed(() => !!(props.target?.can.archive ?? props.target?.can.update) && !props.target?.is_archived)
const words = computed(() => {
  const at = `${props.unit}.${inUse.value ? 'in_use' : props.asking}`
  const message = !inUse.value ? 'text' : canArchive.value ? 'text' : props.target?.is_archived ? 'archived' : 'ask'
  return { title: t(`${at}.title`, { name: props.target?.name ?? '' }), message: t(`${at}.${message}`), confirm: t(props.asking === 'remove' && !inUse.value ? 'common.delete' : `${props.unit}.archive.action`) }
})

async function confirm(): Promise<void> {
  const { target, unit } = props
  if (!target) return
  const isArchiving = props.asking === 'archive' || inUse.value
  const { ok } = await ask.run(async () => {
    if (isArchiving) return void (await api.patch(`/${unit}/${target.id}`, { is_archived: true }))
    await api.delete(`/${unit}/${target.id}`).catch((cause: unknown) => {
      // Somebody else deleted it: that is what was wanted.
      if (!isGone(cause)) throw cause
    })
  })
  if (!stillHere()) return
  emit('changed')
  if (ok) {
    open.value = false
    toasts.success(t(`${unit}.${isArchiving ? 'archive' : 'remove'}.done`, { name: target.name }))
  } else if (!isArchiving && /^(branch|department)_in_use$/.test(ask.errorCode.value ?? '')) {
    inUse.value = true
    ask.clear()
  }
}
</script>

<template>
  <UiConfirmDialog v-model:open="open" :title="words.title" :message="words.message" :confirm-label="words.confirm" :danger="asking === 'remove' && !inUse" :pending="ask.pending.value" :error="ask.error.value" :confirm-disabled="inUse && !canArchive" @confirm="confirm" />
</template>
