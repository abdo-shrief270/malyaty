<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Card } from '../../../types/cards'

// The credit cards of the workspace. Somebody with one card sees that card at once.
const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const accounts = useAccounts()

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const canView = computed(() => can('credit_cards.view'))
const list = useRecord<Card[]>(async () => (canView.value ? (await api.get<ApiData<Card[]>>('/cards')).data : []))
const cards = computed(() => list.data.value ?? [])
const only = computed(() => (cards.value.length === 1 ? cards.value[0]! : null))
useHead({ title: () => only.value?.account.name ?? t('cards.title') })

async function retry(): Promise<void> {
  await list.load()
  await giveFocusBack()
}
async function refresh(): Promise<void> {
  await list.refresh()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <CardOverview v-if="canView && only" :key="only.account.id" :card="only" :stale="list.stale.value" :reload="refresh" @changed="list.set([$event])" />
    <template v-else>
      <UiPageHeader :title="t('cards.title')" />
      <SettingsNoAccess v-if="!canView" />
      <UiAsync v-else :pending="list.pending.value" :error="list.error.value" :empty="!cards.length" @retry="retry">
        <template #empty>
          <UiEmptyState
            :message="t(accounts.canCreate.value ? 'cards.empty' : 'cards.empty_ask')"
            :action-label="accounts.canCreate.value ? t('accounts.add') : undefined"
            :action-to="accounts.canCreate.value ? localePath('/app/accounts') : undefined"
          />
        </template>
        <UiCard as="div" data-testid="cards">
          <UiList><CardListRow v-for="card in cards" :key="card.account.id" :card="card" /></UiList>
        </UiCard>
      </UiAsync>
    </template>
  </div>
</template>
