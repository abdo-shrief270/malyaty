<script setup lang="ts">
import type { ApiPage, Money } from '~/types/api'
import type { Transaction } from '#layers/transactions/app/types/transactions'

// The newest expenses of a project, as far as somebody may see them. A new one can be added where an expense takes a project.
const props = defineProps<{ projectId: string }>()

const { t, locale } = useI18n()
const localePath = useLocalePath()
const api = useWorkspaceApi()
const { can, field } = useCapabilities()

const takesProject = computed(() => field('transaction.project'))
const spent = useRecord(async () => (await api.get<ApiPage<Transaction>>('/transactions', { query: { limit: 3, filter: { project_id: props.projectId, type: 'expense', status: 'posted' } } })).data)

/** Of a split one only the lines for this project. */
const partOf = ({ amount, lines }: Transaction): Money => ({ ...amount, amount: lines.filter((line) => line.project_id === props.projectId).reduce((sum, line) => sum + line.amount.amount, 0) })
</script>

<template>
  <UiCard :title="t('projects.spent.title')" data-testid="project-spending">
    <template v-if="takesProject" #action>
      <div class="flex flex-wrap gap-3">
        <NuxtLink v-if="spent.data.value?.length" :to="localePath(`/app/transactions?project=${projectId}`)" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="see-all-spending">{{ t('work.see_all') }}</NuxtLink>
        <NuxtLink v-if="can('transactions.create')" :to="localePath(`/app/transactions/new?type=expense&project=${projectId}`)" class="-my-2 inline-flex min-h-11 items-center text-button text-primary hover:text-primary-strong" data-testid="add-spending">{{ t('projects.spent.add') }}</NuxtLink>
      </div>
    </template>
    <UiAsync :pending="spent.pending.value" :error="spent.error.value" :empty="!spent.data.value?.length" :empty-message="t('projects.spent.empty')" @retry="spent.load()">
      <UiList>
        <UiListRow v-for="item in spent.data.value" :key="item.id">
          <template #title>
            <NuxtLink :to="localePath(`/app/transactions/${item.id}`)" class="-my-2 inline-flex min-h-11 items-center hover:text-primary"><bdi>{{ item.description || item.lines[0]?.category?.name || t('projects.spent.no_name') }}</bdi></NuxtLink>
          </template>
          <template #caption>{{ formatDate(item.occurred_on, locale) }} · <bdi>{{ item.account.name }}</bdi></template>
          <template #end><UiMoney v-bind="partOf(item)" class="text-amount text-ink" /></template>
        </UiListRow>
      </UiList>
    </UiAsync>
  </UiCard>
</template>
