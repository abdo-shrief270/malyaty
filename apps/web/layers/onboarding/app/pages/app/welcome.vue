<script setup lang="ts">
import type { OnboardingStep, Purpose } from '../../types/onboarding'

// The first minute (docs/04-modules-and-onboarding.md section 4): one question at a time, a tap or a sentence of one's
// own, and one approval at the end. A tap asks nothing of the API. A sentence goes to Claude, after the user agreed to
// that, and may answer several questions. The question on the screen is in the address, so the phone's own way back works.
definePageMeta({ layout: 'welcome', middleware: ['newcomer'] })

const { t } = useI18n()
const localePath = useLocalePath()
const route = useRoute()
const router = useRouter()
const session = useSession()
const toasts = useToasts()
const describe = useApiErrorMessage()
const claude = useClaude()
const currencies = useCurrencies()
const { draft, steps, open, usual, nameOf, choosePurpose, toggle, chooseCurrency, interpret } = useOnboarding()

onMounted(() => {
  void claude.load()
  void currencies.load()
})

// --- which question -------------------------------------------------------------------------------------------------
const step = computed<OnboardingStep>(() => {
  const wanted = route.query.step as OnboardingStep
  return canShow(draft.value, wanted) ? wanted : route.query.step ? open.value : 'purpose'
})
const at = computed(() => steps.value.indexOf(step.value))
const isDone = ref(false)

const addressOf = (next: OnboardingStep) => ({ path: localePath('/app/welcome'), query: next === 'purpose' ? {} : { step: next } })
async function show(next: OnboardingStep): Promise<void> {
  if (next !== step.value) await router.push(addressOf(next))
}
const goOn = () => show(open.value)
function goBack(): void {
  const before = steps.value.slice(0, at.value).reverse().find((name) => canShow(draft.value, name)) ?? 'purpose'
  void router.replace(addressOf(before))
}

const title = computed(() => t(`onboarding.${step.value}.title`))
const text = computed(() => (step.value === 'review' && draft.value.wasTyped ? t('onboarding.review.typed') : t(`onboarding.${step.value}.text`)))
useHead({ title })

const heading = useTemplateRef<HTMLElement>('heading')
watch(step, async () => {
  await nextTick()
  window.scrollTo({ top: 0 })
  heading.value?.focus({ preventScroll: true })
})

// --- the answers ----------------------------------------------------------------------------------------------------
const purposes: { key: Purpose; icon: string }[] = [
  { key: 'personal', icon: 'circle-user' },
  { key: 'freelance', icon: 'laptop' },
  { key: 'business', icon: 'building' },
]
function pickPurpose(purpose: Purpose): void {
  choosePurpose(purpose)
  void goOn()
}

const nameMissing = ref(false)
function saveName(): void {
  nameMissing.value = !draft.value.name.trim()
  if (!nameMissing.value) void goOn()
}

const namesOf = (tile: AccountTile): string =>
  draft.value.accounts
    .filter((account) => tileOf(account) === tile && account.name)
    .map(nameOf)
    .join(', ')
const hintOf = (tile: AccountTile): string | undefined => namesOf(tile) || (tile === 'wallet' ? t('onboarding.accounts.wallet_hint') : tile === 'foreign' ? t('onboarding.accounts.foreign_hint') : undefined)
function saveAccounts(): void {
  draft.value.accountsAsked = true
  void goOn()
}

const likelyCurrencies = ['EGP', 'SAR', 'AED', 'KWD', 'USD', 'EUR']
const marked = computed(() => draft.value.currency ?? usual.value)
const otherCurrency = computed(() => (draft.value.currency && !likelyCurrencies.includes(draft.value.currency) ? draft.value.currency : null))
function pickCurrency(code: string | null): void {
  if (!code) return
  chooseCurrency(code)
  void goOn()
}

// --- in one's own words ---------------------------------------------------------------------------------------------
const typed = ref('')
/** What was sent and is being read, or waits for the agreement. */
const sent = ref<string | null>(null)
const isReading = ref(false)
const failure = ref<string | null>(null)
const canType = computed(() => claude.isAvailable.value && (step.value === 'purpose' || step.value === 'accounts'))

function send(words: string): void {
  sent.value = words
  failure.value = null
  if (claude.hasAgreed.value) void read()
}
function takeBack(): void {
  typed.value = sent.value ?? typed.value
  sent.value = null
}
async function read(): Promise<void> {
  const question = step.value
  isReading.value = true
  try {
    await interpret(question, sent.value!)
    typed.value = ''
    sent.value = null
    await goOn()
  } catch (cause) {
    if (isApiError(cause) && cause.code === 'ai_consent_required') return claude.forget()
    if (isApiError(cause) && cause.code === 'ai_paused') claude.pause()
    else failure.value = describe(cause)
    takeBack()
  } finally {
    isReading.value = false
  }
}
// Back, or forward, while Claude asks for the agreement: the words wait in their box.
watch(step, () => {
  if (!isReading.value) takeBack()
})

// --- the end --------------------------------------------------------------------------------------------------------
async function finish(): Promise<void> {
  isDone.value = true
  await navigateTo(localePath('/app'), { replace: true })
  draft.value = newOnboardingDraft()
}

const isLeaving = ref(false)
async function signOut(): Promise<void> {
  isLeaving.value = true
  try {
    await session.logout()
  } catch (cause) {
    toasts.error(describe(cause))
  } finally {
    isLeaving.value = false
  }
}
</script>

<template>
  <div class="flex flex-1 flex-col gap-[18px]" data-testid="welcome" :data-step="step">
    <header class="flex min-h-11 items-center justify-between gap-3">
      <button v-if="at > 0" type="button" class="inline-flex size-11 items-center justify-center rounded-full bg-surface text-ink hover:bg-line" :aria-label="t('common.back')" :title="t('common.back')" data-testid="back" @click="goBack">
        <UiIcon name="arrow-left" :size="20" directional />
      </button>
      <ShellLogo v-else />
      <ShellLocaleSwitcher />
    </header>

    <div class="flex flex-1 flex-col gap-[18px] lg:gap-7 lg:pt-16">
      <div class="flex items-center gap-3">
        <div class="flex flex-1 gap-[5px]" aria-hidden="true"><span v-for="(name, index) in steps" :key="name" class="h-[5px] flex-1 rounded-full" :class="index <= at ? 'bg-primary' : 'bg-line'" /></div>
        <span class="text-caption text-muted" data-testid="progress">{{ t('onboarding.progress', { at: at + 1, of: steps.length }) }}</span>
      </div>

      <div class="flex flex-col gap-1">
        <h1 ref="heading" tabindex="-1" class="text-page-title outline-none">{{ title }}</h1>
        <p class="text-body text-muted">{{ text }}</p>
      </div>

      <template v-if="sent !== null">
        <ClaudeBubble :text="sent" />
        <ClaudeThinking v-if="isReading" :text="t('onboarding.reading')" />
        <ClaudeConsent v-else :agree-label="t('onboarding.agree')" :refuse-label="t('onboarding.use_buttons')" @agreed="read" @refused="takeBack" />
      </template>

      <template v-else>
        <div v-if="step === 'purpose'" class="grid gap-2.5 sm:grid-cols-3 sm:gap-3.5">
          <OnboardingTile v-for="purpose in purposes" :key="purpose.key" tall :icon="purpose.icon" :title="t(`onboarding.purpose.${purpose.key}`)" :text="t(`onboarding.purpose.${purpose.key}_text`)" :data-testid="`purpose-${purpose.key}`" @click="pickPurpose(purpose.key)" />
        </div>

        <form v-else-if="step === 'name'" class="flex flex-1 flex-col gap-5 sm:flex-none" novalidate @submit.prevent="saveName">
          <UiInput v-model="draft.name" :label="t('onboarding.name.label')" name="organization" autocomplete="organization" :maxlength="100" dir="auto" required :error="nameMissing && !draft.name.trim() ? t('onboarding.name.missing') : undefined" />
          <UiButton type="submit" class="mt-auto max-sm:w-full sm:mt-0 sm:self-start" data-testid="next">{{ t('onboarding.next') }}</UiButton>
        </form>

        <template v-else-if="step === 'accounts'">
          <div class="grid gap-2.5 sm:grid-cols-2" role="group" :aria-label="title">
            <OnboardingTile v-for="tile in accountTiles" :key="tile.key" :icon="tile.icon" :title="t(`onboarding.accounts.${tile.key}`)" :text="hintOf(tile.key)" :pressed="draft.accounts.some((account) => tileOf(account) === tile.key)" :data-testid="`account-${tile.key}`" @click="toggle(tile.key)" />
          </div>
          <UiButton :variant="draft.accounts.length ? 'primary' : 'secondary'" class="mt-auto max-sm:w-full sm:mt-0 sm:self-start" data-testid="next" @click="saveAccounts">{{ t(draft.accounts.length ? 'onboarding.next' : 'onboarding.accounts.none') }}</UiButton>
        </template>

        <template v-else-if="step === 'currency'">
          <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-3">
            <button
              v-for="code in likelyCurrencies"
              :key="code"
              type="button"
              class="flex min-h-[76px] flex-col justify-center rounded-tile px-4 py-2.5 text-start"
              :class="code === marked ? 'bg-primary-soft' : 'bg-surface hover:bg-line'"
              :data-testid="`currency-${code}`"
              @click="pickCurrency(code)"
            >
              <span class="text-section">{{ code }}</span>
              <span class="text-caption text-muted">{{ currencies.nameOf(code) }}</span>
            </button>
          </div>
          <CurrencyPicker :model-value="otherCurrency" :label="t('onboarding.currency.other')" :exclude="likelyCurrencies" @update:model-value="pickCurrency" />
        </template>

        <OnboardingBalances v-else-if="step === 'balances'" class="sm:flex-none" @next="goOn" />
        <OnboardingReview v-else-if="!isDone" class="sm:flex-none" @change="show" @done="finish" />

        <ClaudePaused v-if="canType && claude.isPaused.value" :unsent="typed.trim() || undefined" :class="{ 'mt-auto sm:mt-0': step === 'purpose' }" />
        <div v-else-if="canType" class="flex flex-col gap-2.5" :class="{ 'mt-auto sm:mt-0': step === 'purpose' }">
          <UiNotice v-if="failure" kind="danger" data-testid="typed-error">{{ failure }}</UiNotice>
          <p v-if="step === 'purpose'" class="text-caption font-semibold text-muted">{{ t('onboarding.purpose.or') }}</p>
          <ClaudeBox v-model="typed" :placeholder="t(`onboarding.${step}.placeholder`)" :label="t('onboarding.purpose.or')" :maxlength="1000" @send="send" />
        </div>
      </template>
    </div>

    <UiButton v-if="at === 0" variant="link" class="self-center" :loading="isLeaving" data-testid="sign-out" @click="signOut">{{ t('auth.sign_out') }}</UiButton>
  </div>
</template>
