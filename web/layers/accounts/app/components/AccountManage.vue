<script setup lang="ts">
import type { Account } from '../types/accounts'

// What the member may do with an account (`can` of the API), each with one sentence that says what happens, before it
// happens. Everything but bringing it back is asked again.
// `remove` is the page's: the account goes from the list, and the page has to stay until it has led on.
const props = defineProps<{ account: Account; remove: (id: string) => Promise<void> }>()
const emit = defineEmits<{ removed: [] }>()

type Action = 'archive' | 'restore' | 'hide' | 'share' | 'remove'

const { t } = useI18n()
const accounts = useAccounts()
const toasts = useToasts()

const actions = computed<Action[]>(() => {
  const { can, is_archived: isArchived, visibility } = props.account
  return [
    ...(isArchived && can.update ? (['restore'] as const) : []),
    ...(can.change_visibility ? [visibility === 'private' ? ('share' as const) : ('hide' as const)] : []),
    ...(!isArchived && can.archive ? (['archive'] as const) : []),
    ...(can.delete ? (['remove'] as const) : []),
  ]
})

const send: Record<Action, (id: string) => Promise<unknown>> = {
  archive: accounts.archive,
  restore: accounts.restore,
  hide: (id) => accounts.update(id, { visibility: 'private' }),
  share: (id) => accounts.update(id, { visibility: 'workspace' }),
  remove: (id) => props.remove(id),
}

const asking = ref<Action>('archive')
const askOpen = ref(false)
const ask = useFormSubmit()
const restoring = useFormSubmit()

// What is recorded in an account keeps it from being deleted; the archive does what the person wants.
const inUse = ref(false)
const instead = computed(() => inUse.value && props.account.can.archive && !props.account.is_archived)

const dialog = computed(() => {
  const { name } = props.account
  if (!inUse.value) return { title: t(`accounts.${asking.value === 'restore' ? 'archive' : asking.value}.title`, { name }), message: t(`accounts.${asking.value}.text`), confirm: t(`accounts.${asking.value}.action`) }
  return {
    title: t('accounts.in_use.title', { name }),
    message: t(instead.value ? 'accounts.in_use.text' : props.account.is_archived ? 'accounts.in_use.archived' : 'accounts.in_use.ask_manager'),
    confirm: t('accounts.in_use.action'),
  }
})

/** The button that was used goes away with what it did. */
const keepNear = (): Promise<void> => keepFocusOn('[data-testid="account-actions"] button', '[data-testid="account-edit"]', '[data-testid="back"]')
watch(askOpen, (isOpen) => {
  if (!isOpen) void keepNear()
})

function start(action: Action): void {
  if (action === 'restore') return void restore()
  asking.value = action
  inUse.value = false
  ask.clear()
  restoring.clear()
  askOpen.value = true
}

async function restore(): Promise<void> {
  const { id, name } = props.account
  const here = accounts.here()
  const { ok } = await restoring.run(() => accounts.restore(id))
  if (!here()) return
  if (ok) toasts.success(t('accounts.restore.done', { name }))
  void keepNear()
}

async function confirm(): Promise<void> {
  const { id, name } = props.account
  const action = instead.value ? 'archive' : asking.value
  const here = accounts.here()
  const { ok } = await ask.run(() => send[action](id))
  if (!here()) return
  if (!ok) {
    if (action === 'remove' && ask.errorCode.value === 'account_in_use') {
      inUse.value = true
      ask.clear()
    }
    return
  }
  askOpen.value = false
  toasts.success(t(`accounts.${action}.done`, { name }))
  if (action === 'remove') emit('removed')
}
</script>

<template>
  <UiCard v-if="actions.length" :title="t('accounts.manage.title')">
    <ul class="divide-y divide-line" data-testid="account-actions">
      <li v-for="action in actions" :key="action" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 py-3.5">
        <p :id="`account-${action}-text`" class="min-w-0 flex-1 basis-60 text-body text-ink">{{ t(`accounts.${action}.text`) }}</p>
        <UiButton variant="secondary" size="sm" :loading="action === 'restore' && restoring.pending.value" :aria-describedby="`account-${action}-text`" :data-testid="`account-${action}`" @click="start(action)">{{ t(`accounts.${action}.action`) }}</UiButton>
        <p v-if="action === 'restore' && restoring.error.value" role="alert" class="w-full text-caption font-semibold text-danger" data-testid="account-restore-error">{{ restoring.error.value }}</p>
      </li>
    </ul>

    <UiConfirmDialog
      v-model:open="askOpen"
      :title="dialog.title"
      :message="dialog.message"
      :confirm-label="dialog.confirm"
      :danger="asking === 'remove' && !inUse"
      :pending="ask.pending.value"
      :error="ask.error.value"
      :confirm-disabled="inUse && !instead"
      @confirm="confirm"
    />
  </UiCard>
</template>
