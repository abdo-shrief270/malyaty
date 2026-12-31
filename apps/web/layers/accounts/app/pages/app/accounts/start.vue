<script setup lang="ts">
import type { AccountType } from '../../../types/accounts'

// The first accounts of a new workspace, a few at once: tick what you use and write what is in it. Everything else an
// account can have is on its own form. What was added stays added when a later one fails, and is not sent again.
const { t } = useI18n()
const localePath = useLocalePath()
const accounts = useAccounts()
const { current: workspace } = useWorkspaces()
const stillHere = useStillHere()
const toasts = useToasts()
const form = useFormSubmit()
const element = useTemplateRef<HTMLFormElement>('element')

useHead({ title: () => t('accounts.start.title') })

interface Row {
  key: string
  type: AccountType
  chosen: boolean
  name: string
  currency: string | null
  amount: number | null
  invalid: boolean
  added: boolean
}

const base = workspace.value?.base_currency ?? 'EGP'
const row = (key: string, type: AccountType, chosen = false, currency = base): Row => ({ key, type, chosen, name: t(`accounts.start.names.${key}`), currency, amount: null, invalid: false, added: false })
const isFreelancer = workspace.value?.persona === 'freelancer'
const rows = reactive<Row[]>([
  row('cash', 'cash', true),
  row('bank', 'bank'),
  row('wallet', 'wallet'),
  // Many are paid from abroad.
  ...(isFreelancer ? [row('foreign', 'bank', false, base === 'USD' ? 'EUR' : 'USD')] : []),
])
const chosen = computed(() => rows.filter((item) => item.chosen))

// Somebody who has accounts already does not start here, and who may not add one neither.
const ready = ref(false)
onMounted(async () => {
  if (!accounts.canCreate.value) return void navigateTo(localePath('/app'), { replace: true })
  await accounts.load()
  if (!stillHere()) return
  if (accounts.list.value?.length) return void navigateTo(localePath('/app/accounts'), { replace: true })
  ready.value = true
})

const checked = ref(false)
const nameError = (item: Row): string | undefined => (checked.value && !item.name.trim() ? t('accounts.form.problems.name') : undefined)
const currencyError = (item: Row): string | undefined => (checked.value && !item.currency ? t('accounts.form.problems.currency') : undefined)

const saved = ref(false)
const guard = useUnsavedGuard(() => !saved.value && rows.some((item) => item.chosen && !item.added && (item.amount !== null || item.invalid)))

/** No answer came back: whether it is there all the same. */
async function arrived(item: Row): Promise<boolean> {
  await accounts.refresh()
  return !accounts.isBehind.value && accounts.active.value.some((account) => account.name === item.name.trim() && account.type === item.type && account.currency === item.currency)
}

async function add(item: Row): Promise<void> {
  const currency = item.currency!
  try {
    await accounts.create({ type: item.type, name: item.name.trim(), currency, opening_balance: { amount: item.amount ?? 0, currency } })
  } catch (cause) {
    if (!isAnswerLost(cause) || !(await arrived(item))) throw cause
  }
  item.added = true
}

async function save(): Promise<void> {
  checked.value = true
  if (chosen.value.some((item) => !item.added && (item.invalid || !item.name.trim() || !item.currency))) {
    await nextTick()
    return element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
  }
  const { ok } = await form.run(async () => {
    for (const item of chosen.value) if (!item.added && stillHere()) await add(item)
  })
  if (!ok || !stillHere()) return
  saved.value = true
  if (chosen.value.length) toasts.success(t('accounts.start.done'))
  await navigateTo(localePath('/app'))
}
</script>

<template>
  <UiSkeleton v-if="!ready" shape="form" :count="3" />
  <div v-else class="max-w-2xl">
    <UiPageHeader :title="t('accounts.start.title')" />
    <p class="mb-5 text-body text-muted">{{ t('accounts.start.text') }}</p>

    <form ref="element" class="flex flex-col gap-3" novalidate data-testid="start-form" @submit.prevent="save">
      <UiNotice v-if="form.error.value" kind="danger" data-testid="form-error">{{ form.error.value }}</UiNotice>
      <div v-for="item in rows" :key="item.key" class="rounded-tile bg-surface px-[18px] py-2" :data-row="item.key">
        <div class="flex items-center gap-3">
          <UiCheckbox v-model="item.chosen" class="flex-1" :label="t(`accounts.start.rows.${item.key}`)" :hint="t(`accounts.start.hints.${item.key}`)" :disabled="item.added || form.pending.value" />
          <AccountIcon :type="item.type" />
        </div>
        <p v-if="item.added" class="pb-2 text-caption font-semibold text-positive" data-testid="row-added">{{ t('accounts.added', { name: item.name }) }}</p>
        <div v-else-if="item.chosen" class="grid gap-4 pt-1 pb-3 sm:grid-cols-2">
          <UiInput v-model="item.name" :label="t('accounts.form.name')" :name="`${item.key}-name`" :maxlength="100" required autocomplete="off" :error="nameError(item)" />
          <CurrencyPicker v-if="item.key === 'foreign'" v-model="item.currency" :label="t('accounts.form.currency')" :name="`${item.key}-currency`" required :error="currencyError(item)" />
          <MoneyInput
            v-model="item.amount"
            v-model:invalid="item.invalid"
            :currency="item.currency ?? base"
            :label="t(`accounts.form.opening.${item.type}`)"
            :hint="t('accounts.form.opening_hint')"
            :name="`${item.key}-amount`"
            :negative="item.type === 'bank'"
          />
        </div>
      </div>
      <div class="mt-3 flex flex-wrap gap-3">
        <UiButton type="submit" :loading="form.pending.value" :disabled="!chosen.length" data-testid="submit">{{ t('accounts.start.submit') }}</UiButton>
        <UiButton variant="secondary" :to="localePath('/app')" data-testid="later">{{ t('accounts.start.later') }}</UiButton>
      </div>
    </form>
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
