<script setup lang="ts">
import type { Account, AccountChanges, AccountInput, AccountType, AccountVisibility } from '../types/accounts'

// Add an account, or change one (`account`). A change sends only what is different. The type and who holds a custody are
// chosen once; hiding and sharing are actions of the account's page, with their own question.
//
//   <AccountFormDialog v-model:open="open" @saved="(account) => ..." />
//
// What is owed on a credit card is typed as a positive number and sent as the negative balance the API keeps. A card or
// account number that is typed by mistake is refused here and never sent.
const open = defineModel<boolean>('open', { default: false })

const props = withDefaults(defineProps<{ account?: Account | null }>(), { account: null })

const emit = defineEmits<{ saved: [account: Account] }>()

const { t } = useI18n()
const accounts = useAccounts()
const { current: workspace } = useWorkspaces()
const holders = useAccountHolders()
const toasts = useToasts()
const form = useFormSubmit()
const formId = useId()

const FIRST_DAY = '1900-01-01'
const today = computed(() => todayIn(workspace.value?.timezone))

// --- what is typed ------------------------------------------------------------------------------------------------
const blank = () => ({
  type: null as AccountType | null,
  name: '',
  currency: (workspace.value?.base_currency ?? null) as string | null,
  /** What the field shows: on a credit card what is owed, above zero. */
  amount: null as number | null,
  day: today.value,
  institution: '',
  lastFour: '',
  holder: '',
  visibility: 'workspace' as AccountVisibility,
  spend: true,
})
const draft = reactive(blank())
/** The fields as the form opened, to know what the person changed. */
let start = blank()
/** The account as the form opened: a newer one behind the form must not look like a change the person made. */
const original = shallowRef<Account | null>(null)
const amountInvalid = ref(false)
const spendChosen = ref(false)
/** Somebody pressed Save: say what is missing. */
const checked = ref(false)
/** The name of a new one no answer came back for: it may be there, and trying again could add a second. */
const unsure = ref<string | null>(null)
/** "Close without saving?" is asked. */
const discarding = ref(false)
// The fields start afresh each time the form opens.
const opened = ref(0)

const onScreen = (type: AccountType, balance: number): number => (type === 'credit_card' && balance ? -balance : balance)

watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    const from = props.account
    original.value = from
    form.clear()
    Object.assign(draft, blank())
    if (from) {
      Object.assign(draft, {
        type: from.type,
        name: from.name,
        currency: from.currency,
        amount: onScreen(from.type, from.opening_balance.amount),
        day: from.opening_on,
        institution: from.institution ?? '',
        lastFour: from.last_four ?? '',
        spend: from.include_in_safe_to_spend,
      })
    }
    start = { ...draft }
    amountInvalid.value = false
    spendChosen.value = false
    checked.value = false
    unsure.value = null
    discarding.value = false
    opened.value += 1
  },
  { immediate: true },
)

// --- what the type asks for -----------------------------------------------------------------------------------------
const types = computed<AccountType[]>(() => ['cash', 'bank', 'wallet', 'credit_card', ...(workspace.value?.type === 'business' ? (['custody'] as const) : [])])
const isCard = computed(() => draft.type === 'credit_card')
const isCustody = computed(() => draft.type === 'custody')
/** Cash and a custody have no bank; a record that names one keeps the field. */
const hasBank = computed(() => ['bank', 'wallet', 'credit_card'].includes(draft.type ?? ''))
const asksInstitution = computed(() => hasBank.value || !!original.value?.institution)
const asksLastFour = computed(() => hasBank.value || !!original.value?.last_four)
// The money field takes a minus only where it can be true, since that needs the full keyboard of a phone.
const canBeBelow = computed(() => ['bank', 'custody'].includes(draft.type ?? '') || (!isCard.value && start.amount !== null && start.amount < 0))

watch(
  () => draft.type,
  (type) => {
    if (original.value || !type) return
    // The API's own defaults, until the person chooses.
    if (!spendChosen.value) draft.spend = ['cash', 'bank', 'wallet'].includes(type)
    if (type === 'custody' && !holders.data.value) {
      void holders.reload().then(() => {
        if (holders.onlySelf.value) draft.holder = holders.data.value?.[0]?.value ?? ''
      })
    }
  },
)

const amountHint = computed(() => {
  if (original.value) return t('accounts.form.opening_hint_edit')
  return t(isCard.value ? 'accounts.form.opening_hint_card' : draft.type === 'bank' ? 'accounts.form.opening_hint_bank' : 'accounts.form.opening_hint')
})
const amountLabel = computed(() => {
  if (original.value) return t(isCard.value ? 'accounts.details.opening_owed' : 'accounts.details.opening')
  return t(`accounts.form.opening.${draft.type}`)
})
const visibilities = computed(() => (['workspace', 'private'] as const).map((value) => ({ value, label: t(`accounts.form.visibility_${value}`) })))

// --- what is wrong with it ------------------------------------------------------------------------------------------
type Field = 'type' | 'name' | 'currency' | 'amount' | 'day' | 'institution' | 'last_four' | 'holder'

const problems = computed<Partial<Record<Field, string>>>(() => {
  const found: Partial<Record<Field, boolean>> = {
    type: !draft.type,
    name: !draft.name.trim(),
    currency: !draft.currency,
    amount: amountInvalid.value || (!!original.value && draft.amount === null),
    day: !draft.day || draft.day < FIRST_DAY || (draft.day > today.value && draft.day !== original.value?.opening_on),
    institution: asksInstitution.value && holdsAccountNumber(draft.institution),
    last_four: asksLastFour.value && !!draft.lastFour.trim() && !readLastFour(draft.lastFour),
    holder: isCustody.value && !original.value && !draft.holder,
  }
  return Object.fromEntries(Object.entries(found).flatMap(([field, wrong]) => (wrong ? [[field, t(`accounts.form.problems.${field}`)]] : [])))
})
// A number that does not belong here is said while it is typed; what is missing only after Save.
const atOnce = computed<Record<string, boolean>>(() => ({ institution: true, last_four: draft.lastFour.trim().length > 4 }))
const names: Partial<Record<Field, string>> = { amount: 'opening_balance', day: 'opening_on', holder: 'holder_user_id' }
const errorOf = (field: Field): string | undefined => {
  // <MoneyInput> says itself what is wrong with an amount.
  const own = field === 'amount' && amountInvalid.value ? undefined : problems.value[field]
  return ((checked.value || atOnce.value[field]) && own) || form.fieldError(names[field] ?? field)
}
const currencyError = computed(() => (form.errorCode.value === 'account_in_use' ? t('accounts.form.currency_in_use') : errorOf('currency')))
/** The sentence over the form, unless it is said at a field. */
const failure = computed(() => {
  if (!form.error.value || form.errorCode.value === 'account_in_use') return null
  const shown = ['type', 'name', 'currency', 'opening_balance', 'opening_on', 'institution', 'last_four', 'holder_user_id', 'visibility', 'include_in_safe_to_spend']
  return Object.keys(form.fieldErrors.value).some((field) => shown.includes(field)) ? null : form.error.value
})

/** The form is longer than a phone: go to what is wrong with it. */
async function showProblem(): Promise<void> {
  await nextTick()
  const element = document.getElementById(formId)
  const field = element?.querySelector<HTMLElement>('[aria-invalid="true"]')
  if (field) field.focus()
  else element?.querySelector('[data-over-form]')?.scrollIntoView?.({ block: 'center' })
}

// --- save -----------------------------------------------------------------------------------------------------------
function input(type: AccountType, currency: string): AccountChanges {
  return {
    name: draft.name.trim(),
    currency,
    opening_balance: { amount: onScreen(type, draft.amount ?? 0), currency },
    opening_on: draft.day,
    institution: (asksInstitution.value && draft.institution.trim()) || null,
    last_four: asksLastFour.value ? readLastFour(draft.lastFour) : null,
    visibility: draft.visibility,
    include_in_safe_to_spend: draft.spend,
  }
}

function added(type: AccountType, currency: string): AccountInput {
  const { visibility, opening_on: day, ...rest } = input(type, currency)
  return {
    type,
    ...rest,
    // Today is the API's to say: around midnight the clock of this device can be a day ahead.
    ...(day === start.day ? {} : { opening_on: day }),
    ...(isCustody.value ? { holder_user_id: draft.holder } : { visibility }),
  }
}

function changes(before: Account, now: Account): Partial<AccountChanges> {
  const { visibility: _elsewhere, ...wanted } = input(before.type, draft.currency ?? before.currency)
  const same = (account: Account, key: keyof typeof wanted): boolean => JSON.stringify(account[key]) === JSON.stringify(wanted[key])
  const changed = (Object.keys(wanted) as (keyof typeof wanted)[]).filter((key) => {
    // `opening_balance` is compared field by field, whatever their order in the answer.
    if (key === 'opening_balance') return [before, now].every(({ opening_balance: money }) => money.amount !== wanted[key].amount || money.currency !== wanted[key].currency)
    return !same(before, key) && !same(now, key)
  })
  return Object.fromEntries(changed.map((key) => [key, wanted[key]]))
}

async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  unsure.value = null
  form.clear()
  if (Object.keys(problems.value).length || !draft.type || !draft.currency) return void showProblem()
  const { type, currency } = draft
  const before = original.value
  const here = accounts.here()
  const { ok, value } = await form.run(async () => {
    if (!before) {
      const account = added(type, currency)
      return accounts.create(account).catch((cause: unknown) => {
        if (isAnswerLost(cause)) unsure.value = account.name
        throw cause
      })
    }
    const changed = changes(before, accounts.find(before.id) ?? before)
    return Object.keys(changed).length ? accounts.update(before.id, changed) : before
  })
  if (!here()) return
  if (!ok) return void showProblem()
  open.value = false
  toasts.success(before ? t('common.saved') : t('accounts.added', { name: value.name }))
  emit('saved', value)
}

// --- closing without saving -------------------------------------------------------------------------------------------
const isTyped = computed(() => {
  // Choosing a type alone is not worth a question.
  const chosen = original.value ? {} : { type: draft.type, holder: draft.holder, ...(spendChosen.value ? {} : { spend: draft.spend }) }
  return opened.value > 0 && (amountInvalid.value || JSON.stringify({ ...draft }) !== JSON.stringify({ ...start, ...chosen }))
})
const locked = computed(() => form.pending.value || isTyped.value)
watch(isTyped, (typed) => {
  if (!typed) discarding.value = false
})

function askToClose(): void {
  if (form.pending.value) return
  if (!isTyped.value) {
    open.value = false
    return
  }
  discarding.value = true
  void nextTick(() => document.querySelector<HTMLElement>('[data-testid="discard-no"]')?.focus())
}

// The ground around the dialog is the dialog element itself. Without typed text the dialog closes by itself.
function onGround(event: MouseEvent): void {
  if (event.target === event.currentTarget && locked.value) askToClose()
}

function keepWriting(): void {
  discarding.value = false
  void nextTick(() => document.getElementById(formId)?.querySelector<HTMLElement>('input[name="name"]')?.focus())
}
</script>

<template>
  <UiDialog v-model:open="open" :title="account ? t('accounts.form.edit_title', { name: account.name }) : t('accounts.form.add_title')" :locked="locked" @cancel="locked && askToClose()" @click="onGround">
    <form :id="formId" :key="opened" class="flex flex-col gap-4" novalidate data-testid="account-form" @submit.prevent="save">
      <UiNotice v-if="unsure" kind="attention" data-over-form data-testid="account-unsure">{{ t('accounts.unsure', { name: unsure }) }}</UiNotice>
      <UiNotice v-else-if="failure" kind="danger" data-over-form data-testid="account-form-error">{{ failure }}</UiNotice>

      <div v-if="original" class="flex items-center gap-3 rounded-tile bg-surface p-3" data-testid="type-fixed">
        <AccountIcon :type="original.type" />
        <div class="min-w-0">
          <p class="text-body font-semibold text-ink">{{ t(`accounts.types.${original.type}`) }}<template v-if="original.holder"> · {{ t('accounts.balance.held_by', { name: original.holder.name }) }}</template></p>
          <p class="text-caption text-muted">{{ t(original.holder ? 'accounts.form.type_holder_fixed' : 'accounts.form.type_fixed') }}</p>
        </div>
      </div>
      <AccountTypeChoice v-else v-model="draft.type" :types="types" :error="errorOf('type')" />

      <template v-if="draft.type">
        <UiInput v-model="draft.name" :label="t('accounts.form.name')" name="name" :maxlength="100" required autocomplete="off" :error="errorOf('name')" />
        <template v-if="isCustody && !original">
          <UiErrorState v-if="holders.error.value" :error="holders.error.value" @retry="holders.reload()" />
          <UiSelect
            v-else
            v-model="draft.holder"
            :label="t('accounts.form.holder')"
            :options="holders.data.value ?? []"
            :placeholder="t(holders.pending.value ? 'states.loading' : 'accounts.form.holder_choose')"
            :hint="t(holders.onlySelf.value ? 'accounts.form.holder_self' : 'accounts.form.holder_hint')"
            name="holder_user_id"
            required
            :error="errorOf('holder')"
          />
        </template>
        <CurrencyPicker v-model="draft.currency" :label="t('accounts.form.currency')" name="currency" required :error="currencyError" />
        <MoneyInput
          v-model="draft.amount"
          v-model:invalid="amountInvalid"
          :currency="draft.currency ?? workspace?.base_currency ?? ''"
          :label="amountLabel"
          :hint="amountHint"
          name="opening_balance"
          :negative="canBeBelow"
          :required="!!original"
          :error="errorOf('amount')"
        />
        <UiField v-slot="{ id, describedBy, invalid }" :label="t('accounts.form.opening_on')" :error="errorOf('day')">
          <input
            :id="id"
            v-model="draft.day"
            type="date"
            name="opening_on"
            :min="FIRST_DAY"
            :max="today"
            :aria-describedby="describedBy"
            :aria-invalid="invalid || undefined"
            class="min-h-12 w-full rounded-button border bg-ground px-4 text-body text-ink"
            :class="invalid ? 'border-danger' : 'border-muted/70'"
            data-testid="opening-on"
          >
        </UiField>
        <UiInput
          v-if="asksInstitution"
          v-model="draft.institution"
          :label="t(draft.type === 'wallet' ? 'accounts.form.institution_wallet' : 'accounts.form.institution_bank')"
          :hint="t('accounts.form.institution_hint')"
          name="institution"
          :maxlength="100"
          autocomplete="off"
          :error="errorOf('institution')"
        />
        <!-- No length limit: it would cut a whole card number to four digits and look as if that were welcome. -->
        <UiInput
          v-if="asksLastFour"
          v-model="draft.lastFour"
          :label="t('accounts.form.last_four')"
          :hint="t('accounts.form.last_four_hint')"
          name="last_four"
          inputmode="numeric"
          dir="ltr"
          autocomplete="off"
          :error="errorOf('last_four')"
        />
        <UiSelect
          v-if="!original && !isCustody"
          v-model="draft.visibility"
          :label="t('accounts.form.visibility')"
          :options="visibilities"
          :hint="t(`accounts.form.visibility_hint_${draft.visibility}`)"
          name="visibility"
          :error="form.fieldError('visibility')"
        />
        <UiCheckbox
          v-model="draft.spend"
          :label="t('accounts.form.spend')"
          :hint="t(isCard ? 'accounts.form.spend_hint_card' : 'accounts.form.spend_hint')"
          name="include_in_safe_to_spend"
          @update:model-value="spendChosen = true"
        />
      </template>
    </form>
    <div v-if="discarding" role="alert" class="rounded-tile bg-surface p-4 text-body text-ink" data-testid="discard">{{ t('accounts.form.discard') }}</div>
    <template #actions>
      <template v-if="discarding">
        <UiButton variant="danger" size="sm" data-testid="discard-yes" @click="open = false">{{ t('accounts.form.discard_yes') }}</UiButton>
        <UiButton size="sm" data-testid="discard-no" @click="keepWriting">{{ t('accounts.form.discard_no') }}</UiButton>
      </template>
      <template v-else>
        <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="account-cancel" @click="askToClose">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" :form="formId" size="sm" :loading="form.pending.value" data-testid="account-save">{{ original ? t('common.save') : t('accounts.form.add') }}</UiButton>
      </template>
    </template>
  </UiDialog>
</template>
