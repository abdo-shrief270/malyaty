<script setup lang="ts">
import type { Reconciliation } from '../../../../types/accounts'

// Compares the balance of one account with the real one (POST /accounts/{id}/reconcile). Its `can` decides.
const { t } = useI18n()
const route = useRoute()
const localePath = useLocalePath()
const accounts = useAccounts()
const toasts = useToasts()

useHead({ title: () => t('accounts.check.title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const id = String(route.params.id)
/** The newest list was asked for: an account that is not in it now is not there. */
const asked = ref(false)
async function reload(): Promise<void> {
  asked.value = false
  await accounts.refresh()
  asked.value = true
}
onMounted(reload)
async function retry(): Promise<void> {
  await reload()
  await giveFocusBack()
}

const account = computed(() => accounts.find(id))
const failed = computed(() => (asked.value ? accounts.failure.value : null))
const back = computed(() => localePath(account.value ? `/app/accounts/${id}` : '/app/accounts'))

async function onSaved({ adjustment }: Reconciliation): Promise<void> {
  if (!adjustment) toasts.success(t('accounts.check.done.same'))
  else if (adjustment.status === 'posted') toasts.success(t('accounts.check.done.posted'))
  else toasts.push(t('accounts.check.done.waiting'), 'attention')
  await navigateTo(back.value, { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="back" :label="account?.name ?? t('accounts.all')" />
    <UiPageHeader :title="t('accounts.check.title')" />
    <SettingsNoAccess v-if="!accounts.canView.value" />
    <UiAsync v-else :pending="!account && !asked" :error="account ? null : failed" skeleton="form" @retry="retry">
      <UiErrorState v-if="!account" :message="t('accounts.missing.text')" :retry="false" data-testid="account-missing" />
      <UiNotice v-else-if="account.is_archived" kind="attention" data-testid="no-check">{{ t('accounts.check.archived') }}</UiNotice>
      <UiNotice v-else-if="!account.can.reconcile" kind="attention" data-testid="no-check">{{ t('accounts.check.no_change') }}</UiNotice>
      <AccountCheckForm v-else :key="account.currency" :account="account" @saved="onSaved" @cancel="navigateTo(back)" />
    </UiAsync>
  </div>
</template>
