<script setup lang="ts">
import type { DraftLine } from '../utils/entry-draft'

// The project an expense or an income is for. It belongs to each part of the amount, and is chosen here for all of them;
// parts that are for different projects already keep theirs until somebody chooses one. Where the field is off, a record
// that has a project still shows it.
const lines = defineModel<DraftLine[]>({ required: true })
defineProps<{ error?: string }>()

const { t } = useI18n()
const { can, field } = useCapabilities()
const names = useNamesOf()

const isOn = computed(() => field('transaction.project') && can('projects.view'))
const ids = computed(() => [...new Set(lines.value.map((line) => line.project ?? null))])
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
    const found = await names.project(now)
    if (id.value === now) known.value = found ?? { id: now, name: t('transactions.form.no_name') }
  },
  { immediate: true },
)
const project = computed({
  get: () => (id.value ? known.value : null),
  set: (value) => {
    known.value = value
    for (const line of lines.value) line.project = value?.id ?? null
  },
})
</script>

<template>
  <ProjectPicker v-if="isOn" v-model="project" :label="t('transactions.form.project')" :hint="isMixed ? t('transactions.form.projects_mixed') : undefined" :error="error" />
  <div v-else-if="id || isMixed" data-testid="project-kept">
    <p class="text-body font-semibold text-ink">{{ t('transactions.form.project') }}</p>
    <p class="text-body text-muted">{{ isMixed ? t('transactions.form.projects_mixed') : project?.name }}</p>
    <p v-if="error" role="alert" class="text-caption font-semibold text-danger">{{ error }}</p>
  </div>
</template>
