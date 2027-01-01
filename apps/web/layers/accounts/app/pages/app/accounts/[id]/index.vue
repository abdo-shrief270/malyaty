<script setup lang="ts">
import type { Account } from '../../../../types/accounts'

// One account: its balance, what is known about it, and what the member may do with it. It is read from the shared list,
// so a change made here shows everywhere. Somebody else's private account does not exist for this page, as for the API.
const { t } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const accounts = useAccounts()
const toasts = useToasts()
const stillHere = useStillHere()

const root = ref<HTMLElement | null>(null)
usePageFocus(root)

/** The newest list was asked for: an account that is not in it now is not there. */
const asked = ref(false)
async function reload(): Promise<void> {
  asked.value = false
  await accounts.refresh()
  asked.value = true
}
onMounted(reload)

// Deleted here, and on the way to the list: it stays on the page until then.
const leaving = shallowRef<Account | null>(null)
const account = computed(() => accounts.find(String(route.params.id)) ?? leaving.value)
watch(account, (now) => {
  // Gone from under an open page: the focus was on something that is not there any more.
  if (!now) void keepFocusOn('[data-testid="back"]')
})

// What was recorded in it, by the layer of transactions: a member who may not see those has no way there.
const { can } = useCapabilities()
const transactionsOf = computed(() => (can('transactions.view') && account.value ? localePath({ path: '/app/transactions', query: { account: account.value.id } }) : null))
const addTo = computed(() => (transactionsOf.value && can('transactions.create') && !account.value?.is_archived ? localePath({ path: '/app/transactions/new', query: { account: account.value!.id } }) : null))
/** What is to pay and by when, by the layer of credit cards. */
const card = computed(() => (can('credit_cards.view') && account.value?.type === 'credit_card' ? localePath(`/app/cards/${account.value.id}`) : null))

const failed = computed(() => (asked.value ? accounts.failure.value : null))

useHead({ title: () => account.value?.name ?? t('accounts.title') })

const state = computed(() => (account.value ? balanceState(account.value.type, account.value.current_balance.amount) : 'plain'))

const formOpen = ref(false)
watch(formOpen, (isOpen) => {
  if (!isOpen) void keepFocusOn('[data-testid="account-edit"]', '[data-testid="back"]')
})

// --- archive, restore, delete, and who sees it ------------------------------------------------------------------------
type Action = 'archive' | 'remove' | 'hide' | 'share'

const send: Record<Action, (id: string) => Promise<unknown>> = {
  archive: accounts.archive,
  remove: accounts.remove,
  hide: (id) => accounts.update(id, { visibility: 'private' }),
  share: (id) => accounts.update(id, { visibility: 'workspace' }),
}

const asking = ref<Action>('archive')
const askOpen = ref(false)
const ask = useFormSubmit()
const restoring = useFormSubmit()
/** No answer came back, and the newest list does not show it done: nobody knows whether it was. */
const unsure = ref(false)
async function sent<T>(work: Promise<T>): Promise<T> {
  unsure.value = false
  try {
    return await work
  } catch (cause) {
    unsure.value = isAnswerLost(cause)
    throw cause
  }
}
const reason = (error: string | null): string | null => (error && unsure.value ? t('accounts.unsure_done') : error)

// What is recorded in an account keeps it from being deleted; archiving does what the person wants.
const inUse = ref(false)
const instead = computed(() => inUse.value && !!account.value?.can.archive && !account.value.is_archived)

const dialog = computed(() => {
  const name = isolate(account.value?.name)
  if (inUse.value) {
    return {
      title: t('accounts.in_use.title', { name }),
      message: t(instead.value ? 'accounts.in_use.text' : account.value?.is_archived ? 'accounts.in_use.archived' : 'accounts.in_use.ask_manager'),
      confirm: t('accounts.archive.action'),
    }
  }
  const what = asking.value
  return { title: t(`accounts.${what}.title`, { name }), message: t(`accounts.${what}.text`), confirm: t(what === 'remove' ? 'common.delete' : `accounts.${what}.action`) }
})

/** The button somebody used goes away with what it did: the one in its place is next. */
const keepNear = (used: string): Promise<void> => keepFocusOn(used, '[data-testid="account-edit"]', '[data-testid="back"]')
const nearArchive = '[data-testid="account-archive"], [data-testid="account-restore"]'
watch(askOpen, (isOpen) => {
  if (!isOpen) void keepNear(['hide', 'share'].includes(asking.value) ? '[data-testid="account-sharing"] button' : nearArchive)
})

function question(action: Action): void {
  asking.value = action
  inUse.value = false
  ask.clear()
  restoring.clear()
  askOpen.value = true
}

async function confirm(): Promise<void> {
  if (!account.value) return
  const { id, name } = account.value
  const action = instead.value ? 'archive' : asking.value
  if (action === 'remove') leaving.value = account.value
  const { ok } = await ask.run(() => sent(send[action](id)))
  if (!stillHere()) return
  if (!ok) {
    leaving.value = null
    if (action === 'remove' && ask.errorCode.value === 'account_in_use') {
      inUse.value = true
      ask.clear()
    }
    return
  }
  askOpen.value = false
  toasts.success(t(`accounts.${action}.done`, { name: isolate(name) }))
  if (action === 'remove') await onRemoved()
}

async function restore(): Promise<void> {
  if (!account.value) return
  const { id, name } = account.value
  const { ok } = await restoring.run(() => sent(accounts.restore(id)))
  if (!stillHere()) return
  if (ok) toasts.success(t('accounts.restore.done', { name: isolate(name) }))
  await keepNear(nearArchive)
}

async function onRemoved(): Promise<void> {
  await navigateTo(localePath('/app/accounts'), { replace: true })
  void keepFocusOn('[data-testid="add-account"]', '[data-testid="empty-state"] button', '[data-nav-key="accounts"]')
}
</script>

<template>
  <SettingsNoAccess v-if="!accounts.canView.value" />
  <div v-else ref="root" tabindex="-1" class="outline-none">
    <AccountBackLink />
    <AccountModulesNotice />
    <AccountsBehindNotice v-if="account" />

    <UiAsync :pending="!account && !asked" :error="account ? null : failed" skeleton="card" @retry="reload">
      <template v-if="account">
        <UiPageHeader :title="account.name">
          <template v-if="account.can.update || account.can.archive || account.can.delete" #actions>
            <UiButton v-if="account.can.update" variant="secondary" size="sm" data-testid="account-edit" @click="formOpen = true">{{ t('common.edit') }}</UiButton>
            <UiButton v-if="account.can.update && account.is_archived" variant="secondary" size="sm" :loading="restoring.pending.value" data-testid="account-restore" @click="restore">{{ t('accounts.restore.action') }}</UiButton>
            <UiButton v-else-if="account.can.archive && !account.is_archived" variant="secondary" size="sm" data-testid="account-archive" @click="question('archive')">{{ t('accounts.archive.action') }}</UiButton>
            <UiButton v-if="account.can.delete" variant="secondary" size="sm" data-testid="account-remove" @click="question('remove')">{{ t('common.delete') }}</UiButton>
          </template>
        </UiPageHeader>

        <UiNotice v-if="restoring.error.value" kind="danger" class="mb-[22px]" data-testid="account-restore-error">{{ reason(restoring.error.value) }}</UiNotice>
        <UiNotice v-if="account.is_archived" class="mb-[22px]" data-testid="account-archived">{{ t('accounts.archive.is') }}</UiNotice>

        <section class="mb-[22px] flex flex-col items-start gap-1" data-testid="account-balance">
          <AccountPrivateMark v-if="account.visibility === 'private'" long />
          <h2 class="text-section font-medium text-muted">{{ state === 'plain' ? t('accounts.details.balance') : t(`accounts.balance.${state}`) }}</h2>
          <AccountFigure :amount="shownBalance(account.type, account.current_balance.amount)" :currency="account.current_balance.currency" />
          <p v-if="account.holder" class="text-body text-muted">{{ t('accounts.balance.held_by', { name: account.holder.name }) }}</p>
          <div v-if="card || transactionsOf || account.can.reconcile" class="mt-2 flex flex-wrap gap-3">
            <UiButton v-if="addTo" size="sm" icon="plus" :to="addTo" data-testid="account-add-transaction">{{ t('accounts.transactions.add') }}</UiButton>
            <UiButton v-if="card" variant="secondary" size="sm" icon="credit-card" :to="card" data-testid="account-card">{{ t('accounts.to_card') }}</UiButton>
            <UiButton v-if="account.can.reconcile" variant="secondary" size="sm" :to="localePath(`/app/accounts/${account.id}/check`)" data-testid="account-check">{{ t('accounts.check.action') }}</UiButton>
            <UiButton v-if="transactionsOf" variant="secondary" size="sm" :to="transactionsOf" data-testid="account-transactions">{{ t('accounts.transactions.see') }}</UiButton>
          </div>
        </section>

        <div class="grid items-start gap-[18px] lg:gap-[22px] xl:grid-cols-2">
          <AccountDetails :account="account" />
          <div class="flex flex-col gap-[18px] lg:gap-[22px]">
            <AccountChecks :key="account.id" :account="account" />
            <AccountSharing v-if="account.can.change_visibility" :account="account" @ask="question" />
          </div>
        </div>
        <AccountFormDialog v-model:open="formOpen" :account="account" />
        <UiConfirmDialog
          v-model:open="askOpen"
          :title="dialog.title"
          :message="dialog.message"
          :confirm-label="dialog.confirm"
          :danger="asking === 'remove' && !inUse"
          :pending="ask.pending.value"
          :error="reason(ask.error.value)"
          :confirm-disabled="inUse && !instead"
          @confirm="confirm"
        />
      </template>
      <div v-else class="flex flex-col items-start gap-1 py-2" data-testid="account-missing">
        <h1 class="text-page-title text-ink">{{ t('accounts.missing.title') }}</h1>
        <p class="text-body text-muted">{{ t('accounts.missing.text') }}</p>
      </div>
    </UiAsync>
  </div>
</template>
