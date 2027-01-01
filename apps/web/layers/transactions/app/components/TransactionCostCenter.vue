<script setup lang="ts">
import type { DraftLine } from '../utils/entry-draft'

// The car or other thing an expense is for, as <TransactionProject> does it for a project: it belongs to each part of the amount
// and is chosen here for all of them; where the field is off, a record that has one still shows it.
const lines = defineModel<DraftLine[]>({ required: true })
defineProps<{ error?: string }>()

const { t } = useI18n()
const { can, field } = useCapabilities()
const names = useNamesOf()

const isOn = computed(() => field('transaction.cost_center') && can('cost_centers.view'))
const ids = computed(() => [...new Set(lines.value.map((line) => line.costCenter ?? null))])
const isMixed = computed(() => ids.value.length > 1)
const id = computed(() => (isMixed.value ? null : (ids.value[0] ?? null)))

/** The lines carry ids only. */
const known = shallowRef<{ id: string; name: string } | null>(null)
watch(
  id,
  async (now) => {
    if (!now || known.value?.id === now) return
    // The id is there at once, so that nothing takes it for empty.
    known.value = { id: now, name: '' }
    const found = await names.costCenter(now)
    if (id.value === now) known.value = found ?? { id: now, name: t('transactions.form.no_name') }
  },
  { immediate: true },
)
const costCenter = computed({
  get: () => (id.value ? known.value : null),
  set: (value) => {
    known.value = value
    for (const line of lines.value) line.costCenter = value?.id ?? null
  },
})
</script>

<template>
  <CostCenterPicker v-if="isOn" v-model="costCenter" :label="t('transactions.form.cost_center')" :hint="isMixed ? t('transactions.form.cost_centers_mixed') : undefined" :error="error" />
  <div v-else-if="id || isMixed" data-testid="cost-center-kept">
    <p class="text-body font-semibold text-ink">{{ t('transactions.form.cost_center') }}</p>
    <p class="text-body text-muted">{{ isMixed ? t('transactions.form.cost_centers_mixed') : costCenter?.name }}</p>
    <p v-if="error" role="alert" class="text-caption font-semibold text-danger">{{ error }}</p>
  </div>
</template>
