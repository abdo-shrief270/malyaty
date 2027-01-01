<script setup lang="ts">
// One card. An archived one is here too, and is not in the list.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
const record = useCardRecord(String(route.params.id))
const { card, canView, hasList } = record
useHead({ title: () => card.value?.account.name ?? t('cards.title') })

async function retry(): Promise<void> {
  await record.load()
  await giveFocusBack()
}
async function refresh(): Promise<void> {
  await record.refresh()
  await giveFocusBack()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <ContactsBackLink v-if="canView && (hasList || (!record.pending.value && !card))" :to="localePath('/app/cards')" :label="t('cards.title')" />
    <template v-if="!canView">
      <UiPageHeader :title="t('cards.title')" />
      <SettingsNoAccess />
    </template>
    <UiSkeleton v-else-if="record.pending.value" shape="card" />
    <ContactRecordError v-else-if="!card" :error="record.error.value" :gone="t('cards.gone')" @retry="retry" />
    <CardOverview v-else :card="card" :stale="record.stale.value" :reload="refresh" @changed="record.set" />
  </div>
</template>
