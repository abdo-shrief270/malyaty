<script setup lang="ts">
import type { AdminPlan, AdminPlanInput, AdminPlanOptions } from '#layers/admin/app/types/admin'

// The form of a plan, built from what a plan can be made of (GET /admin/plan-options): this file names no metric
// and no module.
//
// `limits` replaces every limit of the plan, and a metric left out would silently become unlimited. So every metric
// is always sent, and each one is an explicit choice: "no limit" (null) or a number, where 0 means none.
const props = defineProps<{
  options: AdminPlanOptions
  /** The plan to change; without it the form makes a new one. */
  plan?: AdminPlan
  pending?: boolean
  error?: string | null
  fieldErrors?: Record<string, string[]>
}>()

const emit = defineEmits<{ save: [input: AdminPlanInput] }>()

const { t } = useI18n()
const labels = useAdminLabels()

const name = ref(props.plan?.name ?? '')
const key = ref(props.plan?.key ?? '')
const isDefault = ref(props.plan?.is_default ?? false)

// --- modules --------------------------------------------------------------------------------------------------------
const choosable = computed(() => props.options.modules.filter((module) => !module.core))
const core = computed(() => props.options.modules.filter((module) => module.core).map((module) => module.key))
/** The features among them. What else one needs is there for everybody. */
const needs = (keys: string[]): string[] => keys.filter((key) => props.options.modules.some((module) => module.key === key))
const scope = ref<'all' | 'chosen'>(props.plan && !props.plan.all_modules ? 'chosen' : 'all')
const chosen = ref<string[]>(props.plan?.modules ?? [])

/** Chosen modules that need one the plan does not have: they could never be switched on. */
const incomplete = computed(() =>
  choosable.value
    .filter((module) => chosen.value.includes(module.key))
    .map((module) => ({ key: module.key, missing: module.requires.filter((required) => choosable.value.some((item) => item.key === required) && !chosen.value.includes(required)) }))
    .filter((module) => module.missing.length > 0),
)

function choose(module: string, on: boolean): void {
  chosen.value = on ? [...chosen.value, module] : chosen.value.filter((item) => item !== module)
}
function addMissing(): void {
  chosen.value = [...new Set([...chosen.value, ...incomplete.value.flatMap((module) => module.missing)])]
}

// --- limits ---------------------------------------------------------------------------------------------------------
interface LimitField {
  unlimited: boolean
  text: string
  unit: SizeUnit
}

const limits = reactive<Record<string, LimitField>>({})
for (const { key: metric } of props.options.metrics) {
  const saved = props.plan?.limits[metric]
  // A new plan starts with nothing chosen: neither "no limit" nor a number is a safe guess.
  limits[metric] = {
    unlimited: !!props.plan && (saved === null || saved === undefined),
    ...(typeof saved === 'number' ? (labels.isSize(metric) ? splitSize(saved) : { text: String(saved), unit: 'byte' as const }) : { text: '', unit: 'gigabyte' as const }),
  }
}

/** The limit as the API takes it: null for "no limit", a whole number, or undefined while it is not a valid choice. */
function limitOf(metric: string): number | null | undefined {
  const field = limits[metric]
  if (!field) return undefined
  if (field.unlimited) return null
  return (labels.isSize(metric) ? parseSize(field.text, field.unit) : parseCount(field.text)) ?? undefined
}

const unitOptions = computed(() => SIZE_UNITS.map((unit) => ({ value: unit, label: t(`admin.units.${unit}`) })))

// --- saving ---------------------------------------------------------------------------------------------------------
const checked = ref(false)
const form = ref<HTMLFormElement | null>(null)
const nameValid = computed(() => name.value.trim() !== '')
const keyValid = computed(() => !!props.plan || /^[a-z][a-z0-9_]*$/.test(key.value.trim()))
const nameError = computed(() => (checked.value && !nameValid.value ? t('admin.required') : props.fieldErrors?.name?.[0]))
const keyError = computed(() => (checked.value && !keyValid.value ? t('admin.plans.key_invalid') : props.fieldErrors?.key?.[0]))
const limitError = (metric: string): string | undefined => {
  if (checked.value && limitOf(metric) === undefined) return t(labels.isSize(metric) ? 'admin.limits.size_invalid' : 'admin.limits.invalid')
  return props.fieldErrors?.[`limits.${metric}`]?.[0]
}
const modulesError = computed(() => Object.entries(props.fieldErrors ?? {}).find(([field]) => field === 'modules' || field.startsWith('modules.'))?.[1][0])

async function save(): Promise<void> {
  checked.value = true
  if (!nameValid.value || !keyValid.value || props.options.metrics.some(({ key: metric }) => limitOf(metric) === undefined)) {
    await nextTick()
    form.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
    return
  }
  emit('save', {
    ...(props.plan ? {} : { key: key.value.trim() }),
    name: name.value.trim(),
    is_default: isDefault.value,
    all_modules: scope.value === 'all',
    // Only modules that still exist: the API refuses a key it does not know.
    modules: scope.value === 'all' ? [] : choosable.value.map((module) => module.key).filter((item) => chosen.value.includes(item)),
    limits: Object.fromEntries(props.options.metrics.map(({ key: metric }) => [metric, limitOf(metric) ?? null])),
  })
}
</script>

<template>
  <form ref="form" class="flex flex-col gap-[22px]" novalidate data-testid="plan-form" @submit.prevent="save">
    <UiCard :title="t('admin.plans.about')">
      <div class="grid max-w-3xl gap-5 sm:grid-cols-2">
        <UiInput v-model="name" :label="t('admin.plans.name')" name="name" dir="auto" :maxlength="100" required :error="nameError" />
        <UiInput v-model="key" :label="t('admin.plans.key')" name="key" dir="ltr" :maxlength="64" :required="!plan" :readonly="!!plan" :hint="plan ? t('admin.plans.key_fixed') : t('admin.plans.key_hint')" :error="keyError" />
      </div>
      <UiCheckbox v-model="isDefault" class="mt-4" name="is_default" :label="t('admin.plans.is_default')" :hint="plan?.is_default ? t('admin.plans.is_default_fixed') : t('admin.plans.is_default_hint')" :disabled="plan?.is_default" />
      <p v-if="fieldErrors?.is_default" class="text-caption font-semibold text-danger" role="alert">{{ fieldErrors.is_default[0] }}</p>
    </UiCard>

    <UiCard :title="t('admin.nav.modules')" :description="t('admin.plans.modules_text')">
      <fieldset class="flex flex-col">
        <legend class="sr-only">{{ t('admin.nav.modules') }}</legend>
        <label v-for="value in (['all', 'chosen'] as const)" :key="value" class="flex min-h-11 items-start gap-3 py-2">
          <input v-model="scope" type="radio" name="scope" :value="value" class="mt-0.5 size-5 shrink-0 accent-primary">
          <span class="flex flex-col">
            <span class="text-body text-ink">{{ t(`admin.plans.scope.${value}`) }}</span>
            <span class="text-caption text-muted">{{ t(`admin.plans.scope.${value}_hint`) }}</span>
          </span>
        </label>
      </fieldset>
      <div v-if="scope === 'chosen'" class="mt-3 border-t border-line pt-3" data-testid="module-choices">
        <p v-if="!choosable.length" class="text-body text-muted">{{ t('admin.modules.empty') }}</p>
        <div class="grid gap-x-6 sm:grid-cols-2 xl:grid-cols-3">
          <UiCheckbox
            v-for="module in choosable"
            :key="module.key"
            :model-value="chosen.includes(module.key)"
            :name="`module-${module.key}`"
            :label="labels.moduleName(module.key)"
            :hint="[labels.workspaceTypes(module.workspace_types), needs(module.requires).length ? t('features.requires', { modules: labels.moduleNames(needs(module.requires)) }) : ''].filter(Boolean).join(' · ')"
            @update:model-value="(on: boolean) => choose(module.key, on)"
          />
        </div>
        <UiNotice v-if="incomplete.length" kind="attention" class="mt-3" :title="t('admin.plans.incomplete_title')" data-testid="modules-incomplete">
          <ul>
            <li v-for="module in incomplete" :key="module.key">{{ t('admin.plans.incomplete', { module: labels.moduleName(module.key), missing: labels.moduleNames(module.missing) }) }}</li>
          </ul>
          <template #action><UiButton variant="secondary" size="sm" data-testid="add-missing" @click="addMissing">{{ t('admin.plans.add_missing') }}</UiButton></template>
        </UiNotice>
      </div>
      <p v-if="core.length" class="mt-3 text-caption text-muted">{{ t('admin.plans.core', { modules: labels.moduleNames(core) }) }}</p>
      <p v-if="modulesError" class="mt-2 text-caption font-semibold text-danger" role="alert">{{ modulesError }}</p>
    </UiCard>

    <UiCard :title="t('admin.limits.title')" :description="t('admin.limits.text')">
      <ul class="divide-y divide-line">
        <li v-for="metric in options.metrics" :key="metric.key" class="flex flex-wrap items-start gap-x-6 gap-y-2 py-4" :data-metric="metric.key">
          <template v-if="limits[metric.key]">
            <div class="flex max-w-lg min-w-0 flex-1 basis-72 items-start gap-3">
              <UiInput
                v-model="limits[metric.key]!.text"
                class="min-w-0 flex-1"
                :label="labels.metricName(metric.key)"
                :name="`limit-${metric.key}`"
                :inputmode="labels.isSize(metric.key) ? 'decimal' : 'numeric'"
                dir="ltr"
                :hint="t(`admin.limits.periods.${metric.period}`)"
                :disabled="limits[metric.key]!.unlimited"
                :error="limitError(metric.key)"
              />
              <UiSelect v-if="labels.isSize(metric.key)" v-model="limits[metric.key]!.unit" class="w-32 shrink-0" :label="t('admin.limits.unit')" :name="`unit-${metric.key}`" :options="unitOptions" :disabled="limits[metric.key]!.unlimited" />
            </div>
            <div class="basis-56 sm:pt-8">
              <UiCheckbox v-model="limits[metric.key]!.unlimited" :label="t('admin.limits.unlimited')" :context="labels.metricName(metric.key)" :name="`unlimited-${metric.key}`" />
              <p v-if="limitOf(metric.key) === 0" class="text-caption font-semibold text-attention" data-testid="zero-note">{{ t('admin.limits.zero') }}</p>
            </div>
          </template>
        </li>
      </ul>
    </UiCard>

    <UiNotice v-if="error" kind="danger" data-testid="form-error">{{ error }}</UiNotice>
    <div class="flex flex-wrap gap-3">
      <UiButton type="submit" :loading="pending" data-testid="save-plan">{{ plan ? t('common.save') : t('admin.plans.create') }}</UiButton>
    </div>
  </form>
</template>
