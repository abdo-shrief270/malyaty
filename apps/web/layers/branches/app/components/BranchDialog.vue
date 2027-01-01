<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Branch, BranchInput } from '../types/branches'

// Adds a branch, or changes one (`branch`): its name, its code and its accounts. A change sends only what is different.
//
//   branches            all of them, which say where an account is now
//   archive, remove     asked for here, and carried out by <UnitQuestion> of the page
//   behind              something was changed, or no answer came: what the page shows is old
const open = defineModel<boolean>('open', { default: false })
const props = withDefaults(defineProps<{ branch?: Branch | null; branches: Branch[] }>(), { branch: null })
const emit = defineEmits<{ saved: [branch: Branch]; archive: []; remove: []; behind: [] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const { can } = useCapabilities()
const accounts = useAccounts()
const toasts = useToasts()
const form = useFormSubmit()
const stillHere = useStillHere()
const id = useId()

const fieldsOf = (one: Branch | null) => ({ name: one?.name ?? '', code: one?.code ?? '', accounts: one?.accounts.map((account) => account.id).sort() ?? [] })
const draft = reactive(fieldsOf(null))
const filled = shallowRef(fieldsOf(null))
const checked = ref(false)
/** A new one got no answer: it may be there. */
const isUnsure = ref(false)
/** The new one, when it is there and its accounts are not. */
const made = shallowRef<Branch | null>(null)
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    filled.value = fieldsOf(props.branch)
    Object.assign(draft, fieldsOf(props.branch))
    checked.value = isUnsure.value = false
    made.value = null
    form.clear()
    if (can('accounts.view')) void accounts.load()
  },
  { immediate: true },
)

/** Those in use, and the archived ones it has. */
const choices = computed(() =>
  (accounts.list.value ?? [])
    .filter((account) => !account.is_archived || filled.value.accounts.includes(account.id))
    .map((account) => {
      const now = props.branches.find((one) => one.id !== props.branch?.id && one.accounts.some((other) => other.id === account.id))
      return { ...account, hint: now && t('branches.form.in_other', { name: now.name }) }
    }),
)
function choose(account: string, isChosen: boolean): void {
  draft.accounts = (isChosen ? [...draft.accounts, account] : draft.accounts.filter((one) => one !== account)).sort()
}

const input = (): BranchInput => ({ name: draft.name.trim(), code: draft.code.trim() || null })
const accountsChanged = computed(() => draft.accounts.join() !== filled.value.accounts.join())
const isDirty = computed(() => open.value && (draft.name !== filled.value.name || draft.code !== filled.value.code || accountsChanged.value))
const guard = useUnsavedGuard(() => isDirty.value)
const nameProblem = computed(() => (checked.value && !draft.name.trim() ? t('branches.form.missing_name') : form.fieldError('name')))
const accountsProblem = computed(() => Object.keys(form.fieldErrors.value).filter((name) => name.startsWith('account_ids')).map(form.fieldError)[0])
const otherError = computed(() => (nameProblem.value || form.fieldError('code') || accountsProblem.value ? null : form.error.value))

function doubt(cause: unknown): never {
  isUnsure.value = isAnswerLost(cause)
  throw cause
}
async function send(): Promise<Branch> {
  let one = made.value ?? props.branch
  if (!one) one = made.value = (await api.post<ApiData<Branch>>('/branches', input()).catch(doubt)).data
  else {
    const before = { name: filled.value.name, code: filled.value.code || null }
    const changes = changedFields(input(), made.value ? { name: made.value.name, code: made.value.code } : before)
    if (Object.keys(changes).length) one = (await api.patch<ApiData<Branch>>(`/branches/${one.id}`, changes)).data
  }
  if (accountsChanged.value) one = (await api.put<ApiData<Branch>>(`/branches/${one.id}/accounts`, { account_ids: draft.accounts })).data
  return one
}
const element = useTemplateRef<HTMLFormElement>('element')
async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  isUnsure.value = false
  if (draft.name.trim()) {
    const { ok, value } = await form.run(send)
    if (!stillHere()) return
    if (ok) {
      filled.value = { ...draft }
      open.value = false
      toasts.success(t(props.branch ? 'common.saved' : 'branches.form.added', { name: value.name }))
      return emit('saved', value)
    }
    emit('behind')
  }
  await nextTick()
  element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
}
function leaveFor(what: 'archive' | 'remove'): void {
  guard.attempt(() => {
    open.value = false
    if (what === 'archive') emit('archive')
    else emit('remove')
  })
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="branch ? branch.name : t('branches.add')" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form v-if="!branch || branch.can.update" :id="id" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="branch-form" @submit.prevent="save">
      <UiInput v-model="draft.name" name="name" required autocomplete="off" :maxlength="150" :label="t('branches.form.name')" :error="nameProblem" />
      <UiInput v-model="draft.code" name="code" autocomplete="off" :maxlength="20" :label="t('branches.form.code')" :hint="t('branches.form.code_hint')" :error="form.fieldError('code')" />
      <fieldset v-if="choices.length" data-testid="branch-accounts-choice">
        <legend class="text-body font-semibold text-ink">{{ t('branches.form.accounts') }}</legend>
        <p class="text-caption text-muted">{{ t('branches.form.accounts_hint') }}</p>
        <UiCheckbox v-for="account in choices" :key="account.id" :model-value="draft.accounts.includes(account.id)" :label="account.name" :hint="account.hint" :disabled="!account.can.update" :name="`account-${account.id}`" @update:model-value="(isChosen: boolean) => choose(account.id, isChosen)" />
        <p v-if="accountsProblem" role="alert" class="text-caption font-semibold text-danger">{{ accountsProblem }}</p>
      </fieldset>
      <UiNotice v-if="isUnsure" kind="attention" data-testid="branch-unsure">{{ t('branches.form.unsure') }}</UiNotice>
      <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    </form>
    <div v-if="branch" class="flex flex-wrap gap-2 border-line" :class="{ 'border-t pt-4': branch.can.update }">
      <UiButton v-if="branch.can.update && !branch.is_archived" variant="secondary" size="sm" :disabled="form.pending.value" data-testid="branch-archive" @click="leaveFor('archive')">{{ t('branches.archive.action') }}</UiButton>
      <UiButton v-if="branch.can.delete" variant="secondary" size="sm" :disabled="form.pending.value" data-testid="branch-delete" @click="leaveFor('remove')">{{ t('common.delete') }}</UiButton>
    </div>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="branch-cancel" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton v-if="!branch || branch.can.update" type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="branch-save">{{ t(branch ? 'common.save' : 'branches.form.add') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
