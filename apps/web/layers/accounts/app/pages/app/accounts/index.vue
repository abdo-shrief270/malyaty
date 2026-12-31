<script setup lang="ts">
import type { Account } from '../../../types/accounts'

// The accounts of the workspace (packages/contracts/openapi/accounts.yaml): what they come to, then each with its balance in its
// own currency, in groups; the archive apart. Reading needs `accounts.view`, adding `accounts.create`.
const { t } = useI18n()
const id = useId()
const accounts = useAccounts()

useHead({ title: () => t('accounts.title') })

// Another screen may have loaded the list: show it, and ask for the newest behind it.
onMounted(() => void accounts.refresh())

const groups = computed(() => groupAccounts(accounts.active.value))
const archived = computed(() => accounts.archived.value)
const hasPrivate = computed(() => accounts.active.value.some((account) => account.visibility === 'private'))
const showArchive = ref(false)

// --- add ------------------------------------------------------------------------------------------------------------
const formOpen = ref(false)
/** What gets the focus when the form closes: the button that opened it can be gone with the empty list. */
let next = ''

function add(): void {
  next = '[data-testid="add-account"]'
  formOpen.value = true
}

function onSaved(account: Account): void {
  next = `[data-account-id="${account.id}"] a`
}

watch(formOpen, (isOpen) => {
  if (!isOpen) void keepFocus(next)
})
</script>

<template>
  <SettingsNoAccess v-if="!accounts.canView.value" />
  <div v-else>
    <UiPageHeader :title="t('accounts.title')">
      <template v-if="accounts.canCreate.value && accounts.list.value?.length" #actions>
        <UiButton icon="plus" data-testid="add-account" @click="add">{{ t('accounts.add') }}</UiButton>
      </template>
    </UiPageHeader>
    <AccountModulesNotice />
    <AccountsBehindNotice />

    <UiAsync :pending="accounts.pending.value" :error="accounts.error.value" :skeleton-count="6" @retry="accounts.refresh()">
      <template v-if="groups.length">
        <AccountsTotal v-if="accounts.totals.value" :totals="accounts.totals.value" :has-total="accounts.hasTotal.value" :has-private="hasPrivate" />
        <!-- Columns and not a grid: the groups are of very different heights. -->
        <div class="gap-[22px] [&>*+*]:mt-[18px] xl:[&>*+*]:mt-0" :class="{ 'xl:columns-2': groups.length > 1 }" data-testid="accounts">
          <UiCard v-for="group in groups" :key="group.key" :title="t(`accounts.groups.${group.key}`)" class="break-inside-avoid xl:mb-[22px]" :data-group="group.key">
            <ul class="divide-y divide-line">
              <AccountRow v-for="account in group.accounts" :key="account.id" :account="account" />
            </ul>
          </UiCard>
        </div>
      </template>
      <UiEmptyState
        v-else
        :message="t(archived.length ? 'accounts.empty_active' : accounts.canCreate.value ? 'accounts.empty' : 'accounts.empty_viewer')"
        :action-label="accounts.canCreate.value && !archived.length ? t('accounts.add') : undefined"
        @action="add"
      />

      <div v-if="archived.length" class="mt-[22px]">
        <UiButton variant="secondary" size="sm" :aria-expanded="showArchive" :aria-controls="showArchive ? id : undefined" data-testid="archive-toggle" @click="showArchive = !showArchive">
          {{ t('accounts.archive_list.show', { count: archived.length }) }}
          <UiIcon name="chevron-down" :size="20" class="transition-transform motion-reduce:transition-none" :class="{ 'rotate-180': showArchive }" />
        </UiButton>
        <UiCard v-if="showArchive" :id="id" :title="t('accounts.archive_list.title')" :description="t('accounts.archive_list.text')" class="mt-3" data-testid="archive">
          <ul class="divide-y divide-line">
            <AccountRow v-for="account in archived" :key="account.id" :account="account" />
          </ul>
        </UiCard>
      </div>
    </UiAsync>

    <AccountFormDialog v-model:open="formOpen" @saved="onSaved" />
  </div>
</template>
