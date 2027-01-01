<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { NetWorth, OwedLine, OwnedLine } from '../../../types/holdings'

// All somebody owns less what they owe: the total, how it went in a year, and what it is made of. Each line leads to its record.
const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { money, ownedName, ownedAbout, owedName, owedAbout, changed } = useHoldingText()
useHead({ title: () => t('worth.title') })

const canView = computed(() => can('holdings.view'))
const canAdd = computed(() => canView.value && can('holdings.create'))
const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)

const worth = useRecord<NetWorth | null>(async () => (canView.value ? (await api.get<ApiData<NetWorth>>('/net-worth')).data : null))
const now = computed(() => worth.data.value)
const isNothing = computed(() => !!now.value && !now.value.owns.length && !now.value.owes.length && !now.value.without_price.length && !now.value.missing_currencies.length)
const history = useTemplateRef<{ refresh: () => Promise<void> }>('history')
const refresh = async (): Promise<void> => void (await Promise.all([worth.refresh(), history.value?.refresh()]))
async function retry(): Promise<void> {
  await worth.load()
  await giveFocusBack()
}

const owned = (line: OwnedLine): string | undefined => {
  if (line.kind === 'accounts') return can('accounts.view') ? localePath('/app/accounts') : undefined
  return localePath(line.holding ? `/app/worth/${line.holding.id}` : `/app/worth/list?type=${line.kind}`)
}
/** What is of a kind that is not known here leads nowhere. */
const owed = (line: OwedLine): string | undefined => {
  if (line.kind === 'account') return can('accounts.view') && line.id ? localePath(`/app/accounts/${line.id}`) : undefined
  if (line.kind === 'scheduled') return can('scheduled.view') && line.id ? localePath(`/app/scheduled/${line.id}`) : undefined
  if (!can('dues.view')) return undefined
  return line.kind === 'due' && line.id ? localePath(`/app/dues/${line.id}`) : line.kind === 'more' ? localePath('/app/dues') : undefined
}
const owedIcon = (line: OwedLine): string => (line.kind === 'account' ? (line.account_type === 'credit_card' ? 'credit-card' : 'wallet') : line.kind === 'scheduled' || line.payments_left !== null ? 'credit-card' : 'handshake')

const priceOpen = ref(false)
const afterPrice = (): Promise<void> => keepFocusOn('[data-testid="gap-type-price"]', '[data-testid="add-holding"]')
watch(priceOpen, (isOpen) => {
  if (!isOpen) void afterPrice()
})
async function onPriced(): Promise<void> {
  await refresh()
  // What was said to be missing is gone, and the button in it.
  await afterPrice()
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiPageHeader :title="t('worth.title')">
      <template v-if="canView" #actions>
        <UiButton v-if="canAdd" icon="plus" :to="localePath('/app/worth/new')" data-testid="add-holding">{{ t('worth.add') }}</UiButton>
        <UiButton v-if="can('zakat.view')" variant="secondary" icon="heart-handshake" :to="localePath('/app/zakat')" data-testid="to-zakat">{{ t('worth.to_zakat') }}</UiButton>
      </template>
    </UiPageHeader>
    <SettingsNoAccess v-if="!canView" />
    <UiAsync v-else :pending="worth.pending.value" :error="now ? null : worth.error.value" :empty="isNothing" skeleton="card" @retry="retry">
      <template #empty>
        <UiEmptyState :message="t(canAdd ? 'worth.empty' : 'worth.empty_viewer')" :action-label="canAdd ? t('worth.add') : undefined" :action-to="canAdd ? localePath('/app/worth/new') : undefined" />
        <WorthGaps v-if="now?.leaves_out.length" class="mt-4" :leaves-out="now.leaves_out" />
      </template>
      <div v-if="now" class="flex flex-col gap-[22px]" data-testid="worth">
        <UiNotice v-if="worth.stale.value" kind="attention" data-testid="stale">
          {{ t('contacts.stale') }}
          <template #action><UiButton variant="secondary" size="sm" @click="refresh">{{ t('states.retry') }}</UiButton></template>
        </UiNotice>
        <section aria-live="polite" data-testid="net-worth">
          <h2 class="text-body text-muted">{{ t('worth.net') }}</h2>
          <AccountFigure v-bind="now.net" />
          <p v-if="changed(now.change)" class="text-body text-muted" data-testid="net-worth-change">{{ changed(now.change) }}</p>
        </section>
        <WorthGaps :without-price="now.without_price" :currencies="now.missing_currencies" :leaves-out="now.leaves_out" @type-price="priceOpen = true" />
        <NetWorthChart ref="history" />
        <div class="grid items-start gap-[22px] lg:grid-cols-[minmax(0,6fr)_minmax(0,5fr)]">
          <UiCard :title="t('worth.owns')" data-testid="owns">
            <template #action><span class="text-section text-ink">{{ money(now.assets) }}</span></template>
            <UiList v-if="now.owns.length">
              <WorthRow v-for="line in now.owns" :key="line.holding?.id ?? line.kind" :icon="holdingIcon(line.kind)" :name="ownedName(line)" :about="ownedAbout(line)" :amount="line.amount" :to="owned(line)" :is-private="line.holding?.visibility === 'private'" :data-owned="line.kind" />
            </UiList>
            <p v-else class="text-body text-muted">{{ t('worth.owns_nothing') }}</p>
          </UiCard>
          <UiCard :title="t('worth.owes')" data-testid="owes">
            <template #action><span class="text-section text-ink">{{ money(now.liabilities) }}</span></template>
            <UiList v-if="now.owes.length">
              <WorthRow v-for="line in now.owes" :key="line.id ?? line.kind" :icon="owedIcon(line)" :name="owedName(line)" :about="owedAbout(line)" :amount="line.amount" :to="owed(line)" :data-owed="line.kind" />
            </UiList>
            <p v-else class="text-body text-muted">{{ t('worth.owes_nothing') }}</p>
          </UiCard>
        </div>
      </div>
    </UiAsync>
    <p v-if="canView && now" class="mt-5">
      <NuxtLink :to="localePath('/app/worth/list?show=archived')" class="inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="to-ended">{{ t('worth.list.ended') }}</NuxtLink>
    </p>
    <MetalPriceDialog v-if="canView" v-model:open="priceOpen" @saved="onPriced" />
  </div>
</template>
