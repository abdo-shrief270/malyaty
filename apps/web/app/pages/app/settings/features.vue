<script setup lang="ts">
import type { ApiData, Module, ModuleSwitchResult, UiPrefs } from '~/types/api'

// The features page (docs/04, section 5): every module with its description and state.
//   - members who hold `entitlements.manage` switch a module on or off for the workspace (PATCH /modules/{key});
//     switching on also switches on what it requires, and switching off is refused while a module that is on
//     needs it (`409 module_required`, with the dependants)
//   - any member hides a module for themself (PUT /me/ui-prefs, cosmetic only)
// The list is GET /modules for members who hold `entitlements.view`; everybody else gets what their capabilities
// say, including the modules that are off, since the faded "More" entries lead here. Which modules exist is always
// the API's answer.
const { t } = useI18n()
const api = useWorkspaceApi()
const workspaces = useWorkspaces()
const { can, capabilities, refresh: refreshCapabilities } = useCapabilities()
const labels = useLabels()
const toasts = useToasts()
const describe = useApiErrorMessage()

useHead({ title: () => t('settings.sections.features') })

const canView = computed(() => can('entitlements.view'))
const canManage = computed(() => can('entitlements.manage'))

function fromCapabilities(): Module[] {
  return Object.entries(capabilities.value?.modules ?? {})
    .filter(([, module]) => module.state !== 'unavailable' || module.reason === 'paused')
    .map(([key, module]) => ({
      key,
      core: false,
      requires: [],
      required_by: [],
      workspace_types: [],
      state: module.state,
      reason: module.reason ?? null,
      message: module.message ?? null,
      enabled: module.state !== 'available',
      enabled_via: null,
      hidden: module.state === 'hidden',
    }))
}

const modules = useLoad(async () => (canView.value ? (await api.get<ApiData<Module[]>>('/modules')).data : fromCapabilities()))

// A faded navigation entry links to its module here (`#module-<key>`); the rows exist only once the list loaded.
const route = useRoute()
watch([() => modules.pending.value, () => route.hash], async ([pending, hash]) => {
  if (pending || !hash) return
  await nextTick()
  document.getElementById(decodeURIComponent(hash.slice(1)))?.scrollIntoView({ block: 'center' })
}, { immediate: true })

const busy = ref<string | null>(null)
const rowErrors = ref<Record<string, string>>({})

function clearError(key: string): void {
  const { [key]: _cleared, ...rest } = rowErrors.value
  rowErrors.value = rest
}

function stateOf(module: Module): { kind: 'positive' | 'neutral' | 'attention'; text: string } {
  if (module.core) return { kind: 'positive', text: t('features.state.core') }
  if (module.state === 'unavailable') return { kind: 'attention', text: t(`features.unavailable.${module.reason ?? 'other'}`) }
  if (module.state === 'hidden') return { kind: 'neutral', text: t('features.state.hidden') }
  return module.enabled ? { kind: 'positive', text: t('features.state.enabled') } : { kind: 'neutral', text: t('features.state.available') }
}

/** The features it needs. What else it needs is there for everybody. */
const needs = (module: Module): string[] => module.requires.filter((key) => modules.data.value?.some((other) => other.key === key))

const switchable = (module: Module): boolean => canManage.value && !module.core && module.state !== 'unavailable'
const hideable = (module: Module): boolean => !module.core && module.enabled && module.state !== 'unavailable'

async function switchModule(module: Module, enabled: boolean): Promise<void> {
  busy.value = module.key
  clearError(module.key)
  try {
    const result = await api.patch<ModuleSwitchResult>(`/modules/${encodeURIComponent(module.key)}`, { enabled })
    modules.data.value = result.data
    const others = result.meta.changed.filter((key) => key !== module.key).map(labels.moduleName)
    const name = labels.moduleName(module.key)
    if (!enabled) toasts.success(t('features.switched_off', { name }))
    else if (others.length) toasts.success(t('features.switched_on_with', { name, others: labels.list(others) }))
    else toasts.success(t('features.switched_on', { name }))
    // Navigation, widgets and quick actions follow the modules.
    await refreshCapabilities({ fresh: true })
  } catch (error) {
    rowErrors.value = { ...rowErrors.value, [module.key]: describe(error) }
  } finally {
    busy.value = null
  }
}

async function hideModule(module: Module, hidden: boolean): Promise<void> {
  busy.value = module.key
  clearError(module.key)
  // One arrangement is read, changed and written back: all of it in this workspace, whichever is open by then.
  const workspaceId = workspaces.currentId.value
  try {
    // PUT replaces the whole arrangement, and whatever is left out goes back to the default: send it all back.
    const { data: prefs } = await api.get<ApiData<UiPrefs>>('/me/ui-prefs', { workspaceId })
    const hiddenModules = new Set(prefs.hidden_modules)
    if (hidden) hiddenModules.add(module.key)
    else hiddenModules.delete(module.key)
    await api.put<ApiData<UiPrefs>>('/me/ui-prefs', { ...prefs, hidden_modules: [...hiddenModules] }, { workspaceId })
    await refreshCapabilities({ fresh: true })
    if (canView.value) modules.data.value = (await api.get<ApiData<Module[]>>('/modules', { workspaceId })).data
    else modules.data.value = fromCapabilities()
    toasts.success(hidden ? t('features.hidden_for_you', { name: labels.moduleName(module.key) }) : t('features.shown_for_you', { name: labels.moduleName(module.key) }))
  } catch (error) {
    rowErrors.value = { ...rowErrors.value, [module.key]: describe(error) }
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <UiCard :title="t('settings.sections.features')" :description="canManage ? t('features.text_manage') : t('features.text')">
    <UiAsync :pending="modules.pending.value" :error="modules.error.value" :empty="!modules.data.value?.length" :empty-message="t('features.empty')" @retry="modules.reload()">
      <ul class="divide-y divide-line" data-testid="features">
        <li v-for="module in modules.data.value ?? []" :id="`module-${module.key}`" :key="module.key" class="flex flex-col gap-2 py-4" :data-module="module.key">
          <div class="flex flex-wrap items-start justify-between gap-x-6 gap-y-2">
            <div class="min-w-0 flex-1 basis-64">
              <p class="text-row text-ink">{{ labels.moduleName(module.key) }}</p>
              <p v-if="labels.moduleDescription(module.key)" class="text-caption text-muted">{{ labels.moduleDescription(module.key) }}</p>
              <p class="mt-1"><UiStatus :kind="stateOf(module).kind" :data-testid="`module-state-${module.key}`">{{ stateOf(module).text }}</UiStatus></p>
              <p v-if="module.reason === 'paused' && module.message" class="text-caption text-ink" dir="auto">{{ module.message }}</p>
              <p v-if="needs(module).length" class="text-caption text-muted">{{ t('features.requires', { modules: labels.list(needs(module).map(labels.moduleName)) }) }}</p>
              <p v-if="module.required_by.length" class="text-caption text-muted">{{ t('features.required_by', { modules: labels.list(module.required_by.map(labels.moduleName)) }) }}</p>
            </div>
            <div class="flex flex-col items-start gap-1">
              <UiSwitch
                v-if="switchable(module)"
                :model-value="module.enabled"
                :label="t('features.switch_workspace')"
                :loading="busy === module.key"
                :disabled="busy !== null && busy !== module.key"
                :data-testid="`module-switch-${module.key}`"
                @toggle="(value: boolean) => switchModule(module, value)"
              />
              <UiSwitch
                v-if="hideable(module)"
                :model-value="module.hidden"
                :label="t('features.switch_hide')"
                :loading="busy === module.key"
                :disabled="busy !== null && busy !== module.key"
                :data-testid="`module-hide-${module.key}`"
                @toggle="(value: boolean) => hideModule(module, value)"
              />
            </div>
          </div>
          <UiNotice v-if="rowErrors[module.key]" kind="danger" :data-testid="`module-error-${module.key}`">{{ rowErrors[module.key] }}</UiNotice>
        </li>
      </ul>
    </UiAsync>
  </UiCard>
</template>
