<script setup lang="ts">
import type { DraftLine } from '../utils/entry-draft'

// The department an amount is for, as <TransactionCostCenter> does it for a car: it belongs to each part and is chosen here for all of
// them; where the field is off, a record that has one still shows it.
const lines = defineModel<DraftLine[]>({ required: true })
defineProps<{ error?: string }>()

const { t } = useI18n()
const { can, field } = useCapabilities()
const isOn = computed(() => field('transaction.department') && can('departments.view'))
const ids = computed(() => [...new Set(lines.value.map((line) => line.department ?? null))])
const isMixed = computed(() => ids.value.length > 1)
const department = computed({
  get: () => (isMixed.value ? null : (ids.value[0] ?? null)),
  set: (id) => {
    for (const line of lines.value) line.department = id
  },
})
</script>

<template>
  <DepartmentPicker v-if="isOn" v-model="department" :label="t('transactions.form.department')" :hint="isMixed ? t('transactions.form.departments_mixed') : undefined" :error="error" />
  <div v-else-if="department || isMixed" data-testid="department-kept">
    <p class="text-body font-semibold text-ink">{{ t('transactions.form.department') }}</p>
    <p class="text-body text-muted">{{ t(isMixed ? 'transactions.form.departments_mixed' : 'transactions.form.no_name') }}</p>
    <p v-if="error" role="alert" class="text-caption font-semibold text-danger">{{ error }}</p>
  </div>
</template>
