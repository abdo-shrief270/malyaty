<script setup lang="ts">
import type { Branch, BranchFlow } from '../types/branches'

// One branch in a month: what came in, what went out, and its accounts. Without `flow` the member may not see amounts.
const props = defineProps<{ branch: Branch; flow: BranchFlow | null }>()
defineEmits<{ more: [] }>()

const { t } = useI18n()
const labels = useLabels()
const rows = computed(() => (props.flow ? (['in', 'out', 'net'] as const).map((key) => ({ key, money: props.flow![key] })) : []))
const accounts = computed(() => labels.list(props.branch.accounts.filter((account) => !account.is_archived).map(({ name }) => name)))
</script>

<template>
  <section class="min-w-0 rounded-card bg-surface p-5 lg:p-[22px]" :aria-labelledby="`branch-${branch.id}`" :data-branch-id="branch.id">
    <header class="mb-2.5 flex items-start justify-between gap-4">
      <div class="min-w-0">
        <h2 :id="`branch-${branch.id}`" class="text-section break-words text-ink"><bdi>{{ branch.name }}</bdi></h2>
        <p v-if="branch.is_archived" class="text-caption text-muted">{{ t('branches.archived') }}</p>
      </div>
      <UiIconButton v-if="branch.can.update || branch.can.delete" icon="ellipsis" :label="t('branches.more_of', { name: branch.name })" data-testid="branch-more" @click="$emit('more')" />
    </header>
    <dl v-if="flow">
      <div v-for="row in rows" :key="row.key" class="flex flex-wrap items-baseline justify-between gap-x-3 border-line py-2.5 not-last:border-b" :data-flow="row.key">
        <dt class="text-body" :class="row.key === 'net' ? 'font-semibold text-ink' : 'text-muted'">{{ t(`branches.flow.${row.key}`) }}</dt>
        <dd class="text-amount text-ink"><UiMoney :amount="row.money.amount" :currency="row.money.currency" :plus="row.key === 'in'" /></dd>
      </div>
    </dl>
    <p v-if="accounts" class="text-caption break-words text-muted" data-testid="branch-accounts">{{ t('branches.accounts', { names: accounts }) }}</p>
  </section>
</template>
