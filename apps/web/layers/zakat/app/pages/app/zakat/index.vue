<script setup lang="ts">
import type { ApiData, Money } from '~/types/api'
import type { ZakatCalculation, ZakatEstimate, ZakatProfile } from '../../../types/zakat'

// Somebody's own zakat: what it would be today and when it is due, how that is worked out, what was paid of it, and the years before.
// Everything here is an estimate and says so. Nobody else sees it.
const { t } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const { today } = useExchangeRates()
const { money, both } = useZakatText()
const isAlone = useIsAlone()
useHead({ title: () => t('zakat.title') })

const root = ref<HTMLElement | null>(null)
const giveFocusBack = usePageFocus(root)
const canView = computed(() => can('zakat.view'))
const canChange = computed(() => can('zakat.create'))
const canPay = computed(() => canChange.value && can('transactions.create') && can('accounts.view'))

const estimate = useRecord<ZakatEstimate | null>(async () => (canView.value ? (await api.get<ApiData<ZakatEstimate>>('/zakat')).data : null))
const now = computed(() => estimate.data.value)
const fixed = computed(() => (now.value ? fixedZakat(now.value) : null))
const before = useTemplateRef<{ reload: () => Promise<void> }>('before')
async function refresh(): Promise<ZakatCalculation | null> {
  await Promise.all([estimate.refresh(), before.value?.reload()])
  return now.value?.calculation ?? null
}
async function retry(): Promise<void> {
  await estimate.load()
  await giveFocusBack()
}
/** The one shown above, or one that was kept and nothing was paid of: neither is a year before. */
const notBefore = computed(() => fixed.value?.id ?? (now.value?.calculation?.payments.length === 0 ? now.value.calculation.id : null))

const hero = computed(() => (fixed.value && !fixed.value.is_paid ? openZakat(fixed.value) : (fixed.value?.due ?? now.value?.due ?? null)))
const when = computed(() => {
  // What is fixed keeps the day and the calendar it was worked out with.
  const { due_on: on, calendar, due_on_hijri: hijri } = (now.value?.due_on && fixed.value) || now.value || {}
  if (!on || !calendar) return null
  const date = both(on, { calendar, hijri: hijri ?? null })
  return t(on < today.value ? 'zakat.was_due' : 'zakat.due', { date })
})
const story = computed(() => {
  if (!fixed.value) return null
  return fixed.value.is_paid ? t('zakat.all_paid') : t('zakat.some_paid', { paid: money(fixed.value.paid), due: money(fixed.value.due) })
})

// --- nisab -------------------------------------------------------------------------------------------------------------------
/** Only asked for when the price is missing: by gold or by silver. */
const profile = useRecord<ZakatProfile | null>(async () => null)
const metal = computed(() => now.value?.nisab?.basis ?? profile.data.value?.nisab_basis ?? 'gold')
watch(
  () => !!now.value && !now.value.nisab,
  async (isMissing) => {
    if (!isMissing) return
    try {
      profile.set((await api.get<ApiData<ZakatProfile>>('/zakat/profile')).data)
    } catch {
      // Gold is what most go by; the dialog lets somebody choose silver.
    }
  },
  { immediate: true },
)
const nisabText = computed(() => {
  const nisab = now.value?.nisab
  if (!nisab) return t(`zakat.nisab.unknown_${metal.value}`)
  return t(`zakat.nisab.${now.value!.is_due ? 'more' : 'less'}_${nisab.basis}`, { amount: money(nisab.amount) })
})
/** What the API needs first: without it nothing can be kept, and so nothing paid. */
const isBlocked = computed(() => !fixed.value && !!now.value && (!now.value.nisab || now.value.missing_currencies.length > 0 || now.value.without_price.length > 0))
const toPay = computed<Money | null>(() => (fixed.value ? openZakat(fixed.value) : isBlocked.value || !now.value?.is_due ? null : now.value.due))

const priceOpen = ref(false)
const afterPrice = (): Promise<void> => keepFocusOn('[data-testid="nisab-type-price"]', '[data-testid="gap-type-price"]', '[data-testid="zakat-paid"]', '[data-testid="zakat-change"]')
watch(priceOpen, (isOpen) => {
  if (!isOpen) void afterPrice()
})
async function onPriced(): Promise<void> {
  await refresh()
  await afterPrice()
}

// --- paying ------------------------------------------------------------------------------------------------------------------
const payOpen = ref(false)
const part = ref(false)
/** Another year than the one above. */
const paying = shallowRef<ZakatCalculation | null>(null)
const payDue = computed<Money | null>(() => (paying.value ? openZakat(paying.value) : (toPay.value ?? (now.value && { ...now.value.zakatable, amount: 0 }))))
function pay(isPart: boolean, calculation: ZakatCalculation | null): void {
  part.value = isPart
  paying.value = calculation
  payOpen.value = true
}
watch(payOpen, (isOpen) => {
  if (!isOpen) void keepFocusOn('[data-testid="zakat-paid"]', '[data-testid="pay-rest"]', '[data-testid="zakat-change"]')
})
async function onPaid(): Promise<void> {
  await refresh()
  await keepFocusOn('[data-testid="zakat-paid"]', '[data-testid="zakat-change"]')
}
</script>

<template>
  <div ref="root" tabindex="-1" class="outline-none">
    <UiPageHeader :title="t('zakat.title')">
      <template v-if="canView && canChange" #actions>
        <UiButton variant="secondary" icon="pencil" :to="localePath('/app/zakat/setup')" data-testid="zakat-change">{{ t('zakat.change') }}</UiButton>
      </template>
    </UiPageHeader>
    <SettingsNoAccess v-if="!canView" />
    <UiAsync v-else :pending="estimate.pending.value" :error="now ? null : estimate.error.value" :empty="false" skeleton="card" @retry="retry">
      <div v-if="now" class="flex flex-col gap-[22px]" data-testid="zakat">
        <UiNotice v-if="estimate.stale.value" kind="attention" data-testid="stale">
          {{ t('contacts.stale') }}
          <template #action><UiButton variant="secondary" size="sm" @click="refresh">{{ t('states.retry') }}</UiButton></template>
        </UiNotice>
        <section aria-live="polite" data-testid="zakat-hero">
          <h2 class="text-body text-muted">{{ t(fixed && !fixed.is_paid ? 'zakat.hero_left' : 'zakat.hero') }}</h2>
          <AccountFigure v-if="hero" v-bind="hero" />
          <p v-else class="text-section text-ink">{{ t('zakat.no_figure') }}</p>
          <p v-if="story" class="text-body text-ink" data-testid="zakat-story">{{ story }}</p>
          <p v-if="when" class="text-body text-muted" data-testid="zakat-when">{{ when }}</p>
        </section>
        <UiNotice v-if="!now.has_profile || !now.due_on" data-testid="zakat-first">
          {{ t(canChange ? 'zakat.first' : 'zakat.first_viewer') }}
          <template v-if="canChange" #action><UiButton variant="secondary" size="sm" class="bg-ground!" :to="localePath('/app/zakat/setup')" data-testid="zakat-start">{{ t('zakat.start') }}</UiButton></template>
        </UiNotice>
        <WorthGaps v-if="!fixed" :without-price="now.nisab ? now.without_price : []" :currencies="now.missing_currencies" @type-price="priceOpen = true" />
        <div class="grid items-start gap-[22px] lg:grid-cols-[minmax(0,6fr)_minmax(0,5fr)]">
          <ZakatBreakdown :estimate="now" :fixed="fixed" />
          <div class="flex flex-col gap-[22px]">
            <UiCard :title="t('zakat.nisab.title')" data-testid="nisab">
              <p class="text-body text-ink">{{ nisabText }}</p>
              <UiButton v-if="!now.nisab && can('holdings.manage')" variant="secondary" class="mt-4 bg-ground!" data-testid="nisab-type-price" @click="priceOpen = true">{{ t(`worth.price.type_${metal}`) }}</UiButton>
              <p v-else-if="!now.nisab" class="mt-1 text-body text-muted">{{ t('worth.missing.price_ask') }}</p>
              <p v-else-if="isBlocked && now.is_due && canPay" class="mt-2 text-caption text-muted" data-testid="zakat-blocked">{{ t('zakat.blocked') }}</p>
              <div v-if="canPay && toPay?.amount" class="mt-4 flex flex-wrap gap-2.5">
                <UiButton icon="check" data-testid="zakat-paid" @click="pay(false, fixed)">{{ t(fixed ? 'zakat.paid_rest' : 'zakat.paid') }}</UiButton>
                <UiButton variant="secondary" class="bg-ground!" data-testid="zakat-part" @click="pay(true, fixed)">{{ t('zakat.paid_part') }}</UiButton>
              </div>
            </UiCard>
            <UiCard v-if="fixed" :title="t('zakat.payments')" data-testid="zakat-payments"><ZakatPayments :payments="fixed.payments" /></UiCard>
            <div class="flex flex-col gap-2 px-1 text-caption text-muted">
              <p class="flex items-start gap-3"><UiIcon name="info" :size="20" class="shrink-0" />{{ t('zakat.ask') }}</p>
              <p v-if="!isAlone" class="flex items-start gap-3" data-testid="zakat-private"><UiIcon name="lock" :size="20" class="shrink-0" />{{ t('zakat.only_you') }}</p>
            </div>
            <ZakatBefore ref="before" :without="notBefore" :can-pay="canPay" @pay="pay(false, $event)" />
          </div>
        </div>
      </div>
    </UiAsync>
    <MetalPriceDialog v-if="canView" v-model:open="priceOpen" :metal="metal" :karat="NISAB_METALS[metal].karat" @saved="onPriced" />
    <ZakatPaymentDialog v-if="payDue" v-model:open="payOpen" :calculation="paying" :due="payDue" :part="part" :reload="refresh" @saved="onPaid" @changed="estimate.refresh()" />
  </div>
</template>
