<script setup lang="ts">
// Pays something in instalments on a card: the form of what repeats, about this card. Each payment goes on the card on the day of a
// statement, so the next of those is where it starts.
const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const { can } = useCapabilities()
const { today } = useExchangeRates()
const accounts = useAccounts()
const toasts = useToasts()
useHead({ title: () => t('cards.actions.buy') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
const id = String(route.params.id)
const record = useCardRecord(id)
const { card, canView } = record
const back = computed(() => localePath(`/app/cards/${id}`))
const mayAdd = computed(() => can('scheduled.view') && can('scheduled.create') && (!card.value || card.value.can.buy))

// The form takes the currency of the card from the accounts.
const isReady = ref(false)
onMounted(async () => {
  await accounts.load()
  isReady.value = true
})

async function onSaved(): Promise<void> {
  void accounts.balancesChanged()
  toasts.success(t('cards.instalments.added'))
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
    <UiPageHeader :title="t('cards.actions.buy')" />
    <SettingsNoAccess v-if="!canView || !mayAdd" />
    <UiSkeleton v-else-if="record.pending.value || (card && !isReady)" shape="form" :count="5" />
    <ContactRecordError v-else-if="!card" :error="record.error.value" :gone="t('cards.gone')" @retry="retry" />
    <ScheduledForm v-else :card="{ id, firstDay: card.open_period?.closes_on ?? today }" @saved="onSaved" @cancel="navigateTo(back)" />
  </div>
</template>
