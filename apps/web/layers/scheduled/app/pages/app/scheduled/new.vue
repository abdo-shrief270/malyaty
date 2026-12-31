<script setup lang="ts">
import type { ScheduledItem } from '../../../types/scheduled'

// Adds something that repeats. Without an account there is nothing it could be recorded in.
const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const accounts = useAccounts()
const toasts = useToasts()

useHead({ title: () => t('scheduled.form.add_title') })

const root = ref<HTMLElement | null>(null)
usePageFocus(root)
onMounted(() => void accounts.load())

const mayAdd = computed(() => can('scheduled.view') && can('scheduled.create') && can('transactions.create'))
const hasNoAccount = computed(() => accounts.list.value !== null && !accounts.active.value.length)
const back = computed(() => localePath('/app/scheduled'))

async function onSaved(item: ScheduledItem): Promise<void> {
  toasts.success(t('scheduled.added'))
  await navigateTo(localePath(`/app/scheduled/${item.id}`), { replace: true })
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="back" :label="t('scheduled.title')" />
    <UiPageHeader :title="t('scheduled.form.add_title')" />
    <SettingsNoAccess v-if="!mayAdd" />
    <template v-else-if="hasNoAccount">
      <UiEmptyState v-if="accounts.canCreate.value" :message="t('transactions.form.no_account')" :action-label="t('accounts.add')" :action-to="localePath('/app/accounts')" data-testid="no-account" />
      <UiEmptyState v-else :message="t('transactions.form.no_account_ask')" data-testid="no-account" />
    </template>
    <ScheduledForm v-else @saved="onSaved" @cancel="navigateTo(back)" />
  </div>
</template>
