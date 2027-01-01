<script setup lang="ts">
import type { Card } from '../../../../types/cards'

// What the bank agreed on for a card.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const toasts = useToasts()
useHead({ title: () => t('cards.settings.title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
const id = String(route.params.id)
const record = useCardRecord(id)
const { card, canView } = record
const back = computed(() => localePath(`/app/cards/${id}`))

async function onSaved(now: Card): Promise<void> {
  record.set(now)
  toasts.success(t('cards.settings.done'))
  await navigateTo(back.value, { replace: true })
}
async function retry(): Promise<void> {
  await record.load()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink :to="card ? back : localePath('/app/cards')" :label="card ? card.account.name : t('cards.title')" />
    <UiPageHeader :title="t('cards.settings.title')" />
    <SettingsNoAccess v-if="!canView" />
    <UiSkeleton v-else-if="record.pending.value" shape="form" :count="5" />
    <ContactRecordError v-else-if="!card" :error="record.error.value" :gone="t('cards.gone')" @retry="retry" />
    <UiNotice v-else-if="!card.can.update || card.account.is_archived" kind="attention" data-testid="no-change">{{ t(card.account.is_archived ? 'cards.archived' : 'cards.no_change') }}</UiNotice>
    <CardSettingsForm v-else :card="card" :reload="record.refresh" cancels @saved="onSaved" @cancel="navigateTo(back)" />
  </div>
</template>
