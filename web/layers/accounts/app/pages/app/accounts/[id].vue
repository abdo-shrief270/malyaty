<script setup lang="ts">
import type { Account } from '../../../types/accounts'

// One account: its balance, what is known about it, and what the member may do with it. It is read from the shared list,
// so a change made here shows everywhere. Somebody else's private account does not exist for this page, as for the API.
const { t } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const accounts = useAccounts()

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
const failed = computed(() => (asked.value ? accounts.failure.value : null))

useHead({ title: () => account.value?.name ?? t('accounts.title') })

const state = computed(() => (account.value ? balanceState(account.value.type, account.value.current_balance.amount) : 'plain'))

const formOpen = ref(false)
watch(formOpen, (isOpen) => {
  if (!isOpen) void keepFocusOn('[data-testid="account-edit"]', '[data-testid="back"]')
})

async function remove(id: string): Promise<void> {
  leaving.value = account.value
  try {
    await accounts.remove(id)
  } catch (cause) {
    leaving.value = null
    throw cause
  }
}

async function onRemoved(): Promise<void> {
  await navigateTo(localePath('/app/accounts'), { replace: true })
  void keepFocusOn('[data-testid="add-account"]', '[data-testid="empty-state"] button', '[data-nav-key="accounts"]')
}
</script>

<template>
  <SettingsNoAccess v-if="!accounts.canView.value" />
  <div v-else>
    <AccountBackLink />
    <AccountModulesNotice />
    <AccountsBehindNotice v-if="account" />

    <UiAsync :pending="!account && !asked" :error="account ? null : failed" skeleton="card" @retry="reload">
      <template v-if="account">
        <UiPageHeader :title="account.name">
          <template v-if="account.can.update" #actions>
            <UiButton variant="secondary" data-testid="account-edit" @click="formOpen = true">{{ t('common.edit') }}</UiButton>
          </template>
        </UiPageHeader>

        <section class="mb-[22px] flex flex-col items-start gap-1" data-testid="account-balance">
          <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
            <AccountPrivateMark v-if="account.visibility === 'private'" long />
            <UiStatus v-if="account.is_archived" data-testid="account-archived">{{ t('accounts.archived') }}</UiStatus>
          </div>
          <h2 class="text-section font-medium text-muted">{{ state === 'plain' ? t('accounts.details.balance') : t(`accounts.balance.${state}`) }}</h2>
          <AccountFigure :amount="shownBalance(account.type, account.current_balance.amount)" :currency="account.current_balance.currency" />
          <p v-if="account.holder" class="text-body text-muted">{{ t('accounts.balance.held_by', { name: account.holder.name }) }}</p>
        </section>

        <div class="grid items-start gap-[18px] lg:gap-[22px] xl:grid-cols-2">
          <AccountDetails :account="account" />
          <AccountManage :account="account" :remove="remove" @removed="onRemoved" />
        </div>
        <AccountFormDialog v-model:open="formOpen" :account="account" />
      </template>
      <div v-else class="flex flex-col items-start gap-1 py-2" data-testid="account-missing">
        <h1 class="text-page-title text-ink">{{ t('accounts.missing.title') }}</h1>
        <p class="text-body text-muted">{{ t('accounts.missing.text') }}</p>
      </div>
    </UiAsync>
  </div>
</template>
