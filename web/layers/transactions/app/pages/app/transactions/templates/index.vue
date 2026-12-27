<script setup lang="ts">
import type { TransactionTemplate } from '../../../../types/transactions'

// The templates somebody can record with one tap: their own and the shared ones, favourites first.
const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const accounts = useAccounts()
const back = useTransactionsLink()

useHead({ title: () => t('transactions.templates.title') })

const canView = computed(() => can('transactions.view'))
const canAdd = computed(() => canView.value && can('transactions.create'))
const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const templates = useTemplates()
onMounted(() => void accounts.load())
const addTo = computed(() => localePath('/app/transactions/templates/new'))

async function retry(again: () => Promise<void>): Promise<void> {
  await again()
  await giveFocusBack()
}

/** It moves to its new place, and the button that was pressed with it. */
async function onChanged(template: TransactionTemplate): Promise<void> {
  templates.put(template)
  await keepFocus(`[data-template-id="${template.id}"] [data-testid="template-favourite"]`)
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="back" :label="t('transactions.title')" />
    <UiPageHeader :title="t('transactions.templates.title')">
      <template v-if="canAdd" #actions><UiButton icon="plus" :to="addTo" data-testid="add-template">{{ t('transactions.templates.add') }}</UiButton></template>
    </UiPageHeader>
    <SettingsNoAccess v-if="!canView" />
    <template v-else>
      <UiNotice v-if="templates.stale.value" kind="attention" class="mb-4" data-testid="stale">
        {{ t('transactions.stale') }}
        <template #action><UiButton variant="secondary" size="sm" @click="retry(templates.refresh)">{{ t('states.retry') }}</UiButton></template>
      </UiNotice>
      <UiCard as="div">
        <UiAsync :pending="templates.pending.value" :error="templates.error.value" :empty="!templates.data.value?.length" @retry="retry(templates.load)">
          <template #empty><UiEmptyState :message="t(canAdd ? 'transactions.templates.empty' : 'transactions.templates.empty_viewer')" :action-label="canAdd ? t('transactions.templates.add') : undefined" :action-to="canAdd ? addTo : undefined" /></template>
          <UiList data-testid="templates"><TemplateRow v-for="template in templates.data.value" :key="template.id" :template="template" @changed="onChanged" @removed="templates.drop" @behind="templates.refresh()" /></UiList>
        </UiAsync>
      </UiCard>
    </template>
  </div>
</template>
