<script setup lang="ts">
import type { Card } from '../types/cards'

// One card: what is to pay and by when, its limit, what is paid in instalments, its statements, and what was bought since the last one.
// Without what the bank agreed on there is no statement and no day to pay, so that is asked first.
//
//   reload   asks for the card again
//   stale    the last time that got no answer
const props = defineProps<{ card: Card; stale: boolean; reload: () => Promise<void> }>()
const emit = defineEmits<{ changed: [card: Card] }>()

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const toasts = useToasts()

const id = computed(() => props.card.account.id)
const at = (page: string): string => localePath(`/app/cards/${id.value}/${page}`)
const seesPlans = computed(() => can('scheduled.view'))
const mayDivide = computed(() => props.card.can.buy && seesPlans.value && can('scheduled.create'))
const maySet = computed(() => props.card.can.update && !!props.card.settings && !props.card.account.is_archived)
const bank = computed(() => [props.card.account.institution, props.card.account.last_four && `•••• ${props.card.account.last_four}`].filter(Boolean).map((part) => isolate(part)).join(' · '))

const statements = useTemplateRef<{ refresh: () => Promise<void> }>('statements')
const suggestions = useTemplateRef<{ refresh: () => Promise<void> }>('suggestions')
async function refresh(): Promise<void> {
  await Promise.all([props.reload(), statements.value?.refresh(), suggestions.value?.refresh()])
}
async function onSetUp(card: Card): Promise<void> {
  emit('changed', card)
  toasts.success(t('cards.settings.done'))
  await keepFocusOn('[data-testid="card-pay"]', '[data-testid="card-settings"]')
}
</script>

<template>
  <div class="flex flex-col gap-[22px]" data-testid="card">
    <UiPageHeader :title="card.account.name" class="mb-0!">
      <template v-if="card.can.pay || mayDivide || maySet" #actions>
        <UiButton v-if="card.can.pay" icon="arrow-left-right" :to="at('pay')" data-testid="card-pay">{{ t('cards.actions.pay') }}</UiButton>
        <UiButton v-if="mayDivide" variant="secondary" icon="plus" :to="at('instalments')" data-testid="card-buy">{{ t('cards.actions.buy') }}</UiButton>
        <UiButton v-if="maySet" variant="secondary" icon="settings" :to="at('settings')" data-testid="card-settings">{{ t('cards.actions.settings') }}</UiButton>
      </template>
    </UiPageHeader>
    <div v-if="bank || card.account.visibility === 'private'" class="-mt-4 flex flex-wrap items-center gap-x-3 text-body text-muted" data-testid="card-bank">
      <span v-if="bank">{{ bank }}</span>
      <AccountPrivateMark v-if="card.account.visibility === 'private'" long />
    </div>

    <UiNotice v-if="stale" kind="attention" data-testid="stale">
      {{ t('contacts.stale') }}
      <template #action><UiButton variant="secondary" size="sm" @click="refresh">{{ t('states.retry') }}</UiButton></template>
    </UiNotice>
    <UiNotice v-if="card.account.is_archived" data-testid="card-archived">
      {{ t('cards.archived') }}
      <template v-if="can('accounts.view')" #action><UiButton variant="secondary" size="sm" :to="localePath(`/app/accounts/${id}`)">{{ t('cards.to_account') }}</UiButton></template>
    </UiNotice>

    <template v-if="!card.settings">
      <section data-testid="card-used">
        <h2 class="text-section font-medium text-muted">{{ t('cards.limit.used') }}</h2>
        <AccountFigure v-bind="card.used" />
      </section>
      <template v-if="card.can.update && !card.account.is_archived">
        <p class="max-w-xl text-body text-muted" data-testid="card-set-up">{{ t('cards.settings.first') }}</p>
        <CardSettingsForm :card="card" :reload="reload" @saved="onSetUp" />
      </template>
      <UiNotice v-else data-testid="card-no-settings">{{ t('cards.settings.ask') }}</UiNotice>
      <CardInstalments v-if="seesPlans" :account-id="id" />
    </template>

    <template v-else>
      <CardToPay :card="card" />
      <CardSuggestions v-if="card.can.record_fee" ref="suggestions" :card="card" @recorded="refresh" />
      <CardLimit :card="card" />
      <div class="grid items-start gap-[22px] lg:grid-cols-2">
        <div class="flex min-w-0 flex-col gap-[22px]">
          <CardInstalments v-if="seesPlans" :account-id="id" />
          <CardStatements ref="statements" :account-id="id" :closes-on="card.open_period?.closes_on ?? null" />
        </div>
        <div class="flex min-w-0 flex-col gap-[22px]">
          <CardSpending v-if="card.open_period" :account-id="id" :period="card.open_period" />
          <CardRewards v-if="card.settings.reward_type !== 'none'" :card="card" />
        </div>
      </div>
    </template>
  </div>
</template>
