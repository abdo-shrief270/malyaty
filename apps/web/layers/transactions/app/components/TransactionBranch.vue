<script setup lang="ts">
import type { EntryDraft } from '../utils/entry-draft'

// The branch all of an entry belongs to, also a transfer. A new one (`propose`) has the branch of the chosen account until somebody
// chooses another one here, or none. Where the field is off, a record that has one still shows it.
const draft = defineModel<EntryDraft>('draft', { required: true })
const props = defineProps<{ propose: boolean; error?: string }>()

const { t } = useI18n()
const { can, field } = useCapabilities()
const isOn = computed(() => field('transaction.branch') && can('branches.view'))
const list = useBranchChoices()

watch(
  [() => draft.value.account, list.data],
  () => {
    if (props.propose && isOn.value) draft.value.proposedBranch = list.data.value?.find((one) => !one.is_archived && one.accounts.some(({ id }) => id === draft.value.account))?.id
  },
  { immediate: true },
)
const branch = computed({ get: () => (draft.value.branch === undefined ? (draft.value.proposedBranch ?? null) : draft.value.branch), set: (id) => (draft.value.branch = id) })
const isProposed = computed(() => draft.value.branch === undefined && !!draft.value.proposedBranch)
</script>

<template>
  <BranchPicker v-if="isOn" v-model="branch" :list="list" :label="t('transactions.form.branch')" :hint="isProposed ? t('transactions.form.branch_hint') : undefined" :error="error" />
  <div v-else-if="branch" data-testid="branch-kept">
    <p class="text-body font-semibold text-ink">{{ t('transactions.form.branch') }}</p>
    <p class="text-body text-muted">{{ list.data.value?.find((one) => one.id === branch)?.name ?? t('transactions.form.no_name') }}</p>
    <p v-if="error" role="alert" class="text-caption font-semibold text-danger">{{ error }}</p>
  </div>
</template>
