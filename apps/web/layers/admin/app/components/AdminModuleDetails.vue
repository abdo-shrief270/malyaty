<script setup lang="ts">
import type { AdminModule } from '#layers/admin/app/types/admin'

// The second line of a feature, which opens to what else there is to know: its plans, who it is for, what needs what.
const props = defineProps<{ module: AdminModule; /** The keys of every plan there is. */ plans: string[]; /** Open workspaces. */ total: number; /** The keys of every feature. What else one needs is there for everybody, and is not told. */ features: string[] }>()

const { t } = useI18n()
const labels = useAdminLabels()

const plans = computed(() => labels.list(props.module.plans.map(isolate)))
const line = computed(() => {
  const { core, pause, plans: inPlans } = props.module
  if (pause) return t('admin.modules.paused_since', { when: labels.recent(pause.since) })
  if (core) return t('admin.modules.core')
  if (!inPlans.length) return t('admin.modules.no_plan')
  return props.plans.every((plan) => inPlans.includes(plan)) ? t('admin.modules.all_plans') : t('admin.modules.in_plans', { plans: plans.value })
})
const facts = computed(() => [
  { key: 'enabled', label: t('admin.modules.columns.enabled'), text: t('admin.modules.enabled_of', { count: labels.count(props.module.workspaces_enabled), total: labels.count(props.total) }) },
  { key: 'plans', label: t('admin.nav.plans'), text: plans.value || t('admin.modules.no_plan') },
  { key: 'types', label: t('admin.modules.columns.types'), text: labels.workspaceTypes(props.module.workspace_types) },
  { key: 'requires', label: t('admin.modules.needs'), text: labels.moduleNames(props.module.requires.filter((key) => props.features.includes(key))) },
  { key: 'required_by', label: t('admin.modules.needed_by'), text: labels.moduleNames(props.module.required_by) },
].filter((fact) => fact.text))
</script>

<template>
  <details class="group text-caption">
    <summary class="touch-area inline-flex min-h-6 cursor-pointer list-none items-center gap-1 rounded-nav hover:text-ink" :class="module.pause ? 'font-semibold text-attention' : 'text-muted'" data-testid="module-line">
      {{ line }}<span class="sr-only">. {{ t('admin.modules.more', { name: labels.moduleName(module.key) }) }}</span>
      <UiIcon name="chevron-down" :size="16" class="shrink-0 transition-transform group-open:rotate-180 motion-reduce:transition-none" />
    </summary>
    <dl class="mt-1 flex flex-col gap-1 text-muted">
      <div v-for="fact in facts" :key="fact.key"><dt class="inline">{{ fact.label }}: </dt><dd class="inline text-ink" :data-fact="fact.key">{{ fact.text }}</dd></div>
      <div><dt class="inline">{{ t('admin.modules.key') }}: </dt><dd class="inline text-ink"><span class="ltr-run">{{ module.key }}</span></dd></div>
    </dl>
  </details>
</template>
