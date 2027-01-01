<script setup lang="ts">
import type { useCustomReport } from '../composables/useCustomReport'

// What a report is made of: what to show, by what, which days, and one account or all.
const props = defineProps<{ of: ReturnType<typeof useCustomReport> }>()

const { t } = useI18n()
const { can } = useCapabilities()
const accounts = useAccounts()
const { filters, show, by, from: firstDay, to: lastDay, groups, problem } = props.of

const seesAccounts = computed(() => can('accounts.view'))
onMounted(() => seesAccounts.value && void accounts.load())

const shows = computed(() => (['spending', 'income', 'flow'] as const).map((value) => ({ value, label: t(`reports.make.show.${value}`) })))
const choices = computed(() => (groups.value ?? []).map(({ key, name }) => ({ value: key, label: name })))
/** Archived ones too, after the others: a report is about the past. */
const all = computed(() => [
  { value: '', label: t('reports.make.accounts.all') },
  ...accounts.active.value.map(({ id, name }) => ({ value: id, label: name })),
  ...accounts.archived.value.map(({ id, name }) => ({ value: id, label: t('reports.make.accounts.archived', { name }) })),
])

const from = useTypedDay(() => firstDay.value, (day) => (firstDay.value = day))
const to = useTypedDay(() => lastDay.value, (day) => (lastDay.value = day))
const problemText = computed(() => (problem.value ? t(`reports.period.${problem.value}`, { years: MAX_REPORT_YEARS }) : undefined))
const dayClasses = 'min-h-11 w-full min-w-0 rounded-field border bg-ground px-4 text-body text-ink'
</script>

<template>
  <div class="grid grid-cols-2 items-start gap-3.5 rounded-card bg-surface p-4 sm:grid-cols-3 lg:flex lg:p-[22px] lg:*:min-w-0 lg:*:flex-1" role="group" :aria-label="t('reports.make.choices')" data-testid="custom-bar">
    <UiSelect :model-value="show" :label="t('reports.make.show.label')" :options="shows" name="show" @update:model-value="(value: string) => (filters.show = value)" />
    <UiSelect :model-value="by" :label="t('reports.make.by')" :options="choices" :disabled="!groups" name="by" @update:model-value="(value: string) => (filters.by = value)" />
    <UiField v-slot="{ id, describedBy }" :label="t('reports.make.from')">
      <input :id="id" v-model="from" type="date" name="from" :min="FIRST_ENTRY_DAY" :max="LAST_ENTRY_DAY" :aria-describedby="describedBy" :class="[dayClasses, 'border-muted/70']">
    </UiField>
    <UiField v-slot="{ id, describedBy, invalid }" :label="t('reports.make.to')" :error="problemText">
      <input :id="id" v-model="to" type="date" name="to" :min="FIRST_ENTRY_DAY" :max="LAST_ENTRY_DAY" :aria-describedby="describedBy" :aria-invalid="invalid || undefined" :class="[dayClasses, invalid ? 'border-danger' : 'border-muted/70']">
    </UiField>
    <UiSelect v-if="seesAccounts" class="col-span-2 sm:col-span-1" :model-value="filters.account" :label="t('reports.make.accounts.label')" :options="all" name="account" @update:model-value="(value: string) => (filters.account = value)" />
  </div>
</template>
