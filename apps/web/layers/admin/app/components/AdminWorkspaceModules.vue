<script setup lang="ts">
import type { AdminWorkspaceDetail, AdminWorkspaceModule } from '#layers/admin/app/types/admin'
import type { ApiData } from '~/types/api'

// The feature modules of one workspace with their switch (PATCH /admin/workspaces/{id}/modules/{key}). The API has
// the rules: what a module requires comes on with it, one that others need cannot go off, and the plan and the type
// of workspace decide what is possible. A switch moves only when the API agreed.
const props = defineProps<{ workspace: AdminWorkspaceDetail; /** The last day of each module in this workspace; one that is not in it was never used. Null when that is not known. */ lastUsed?: Record<string, string> | null; /** Asks for the workspace again behind the page, when a change got no answer. */ refresh: () => Promise<unknown> }>()
const emit = defineEmits<{ changed: [workspace: AdminWorkspaceDetail] }>()

const { t } = useI18n()
const api = useAdminApi()
const labels = useAdminLabels()
const toasts = useToasts()
const turnOn = useAdminChange(() => props.refresh())
const turnOff = useAdminChange(() => props.refresh())

const busy = ref<string | null>(null)
const target = ref<AdminWorkspaceModule | null>(null)
const offOpen = ref(false)

const byKey = computed(() => new Map(props.workspace.modules.map((module) => [module.key, module])))
/** The features it needs. What else it needs is there for everybody. */
const needs = (module: AdminWorkspaceModule): string[] => module.requires.filter((key) => byKey.value.has(key))
/** What would come on together with it, for the hint under a module that is off: everything it needs, and what that needs. */
function missing(module: AdminWorkspaceModule): string[] {
  const found = new Set<string>()
  const visit = (keys: string[]): void => {
    for (const key of keys) {
      const needed = byKey.value.get(key)
      if (!needed || needed.core || needed.switched_on || key === module.key || found.has(key)) continue
      found.add(key)
      visit(needed.requires)
    }
  }
  visit(module.requires)
  return [...found]
}

const send = (key: string, enabled: boolean) =>
  api.patch<ApiData<AdminWorkspaceDetail> & { meta: { changed: string[] } }>(`/workspaces/${props.workspace.id}/modules/${encodeURIComponent(key)}`, { enabled })

async function toggle(module: AdminWorkspaceModule, enabled: boolean): Promise<void> {
  if (busy.value) return
  turnOn.clear()
  if (!enabled) {
    // Every member loses it at once, so it is asked first.
    target.value = module
    turnOff.clear()
    offOpen.value = true
    return
  }
  busy.value = module.key
  const { ok, value } = await turnOn.run(() => send(module.key, true), t('admin.workspaces.modules.switch', { name: labels.moduleName(module.key) }))
  busy.value = null
  if (!ok) return
  emit('changed', value.data)
  const others = value.meta.changed.filter((key) => key !== module.key)
  const name = labels.moduleName(module.key)
  toasts.success(others.length ? t('features.switched_on_with', { name, others: labels.moduleNames(others) }) : t('features.switched_on', { name }))
}

async function confirmOff(): Promise<void> {
  const module = target.value
  if (!module) return
  const { ok, value } = await turnOff.run(() => send(module.key, false), t('admin.workspaces.modules.off_title', { module: labels.moduleName(module.key), name: isolate(props.workspace.name) }))
  if (!ok) return
  offOpen.value = false
  emit('changed', value.data)
  toasts.success(t('features.switched_off', { name: labels.moduleName(module.key) }))
}

function used(key: string): string {
  const day = props.lastUsed?.[key]
  return day ? t('admin.workspaces.modules.last_used', { day: labels.recentDay(day) }) : t('admin.workspaces.modules.never_used')
}

function state(module: AdminWorkspaceModule): string {
  if (module.core) return t('features.state.core')
  if (module.state === 'unavailable') return t(`admin.workspaces.modules.unavailable_${module.reason ?? 'other'}`)
  return t(`features.state.${module.state}`)
}
</script>

<template>
  <div>
    <UiNotice v-if="turnOn.error.value" kind="danger" class="mb-3" data-testid="module-error">{{ turnOn.error.value }}</UiNotice>
    <UiEmptyState v-if="!workspace.modules.length" :message="t('admin.modules.empty')" />
    <ul v-else class="divide-y divide-line" data-testid="modules">
      <li v-for="module in workspace.modules" :key="module.key" class="flex flex-wrap items-center gap-x-4 gap-y-2 py-4" :data-module="module.key">
        <div class="min-w-0 flex-1 basis-52">
          <p class="text-row text-ink">{{ labels.moduleName(module.key) }}</p>
          <p><UiStatus :kind="module.state === 'enabled' ? 'positive' : module.state === 'unavailable' ? 'attention' : 'neutral'">{{ state(module) }}</UiStatus></p>
          <p v-if="lastUsed" class="text-caption text-muted" data-testid="last-used">{{ used(module.key) }}</p>
          <p v-if="module.state === 'unavailable' && module.switched_on" class="text-caption text-muted">{{ t('admin.workspaces.modules.comes_back') }}</p>
          <p v-if="needs(module).length" class="text-caption text-muted">{{ t('features.requires', { modules: labels.moduleNames(needs(module)) }) }}</p>
          <p v-if="!module.switched_on && module.state === 'available' && missing(module).length" class="text-caption text-muted">{{ t('admin.workspaces.modules.also_on', { modules: labels.moduleNames(missing(module)) }) }}</p>
          <p v-if="module.required_by.length" class="text-caption text-muted">{{ t('features.required_by', { modules: labels.moduleNames(module.required_by) }) }}</p>
        </div>
        <UiSwitch
          v-if="!module.core"
          :model-value="module.switched_on"
          :label="t('admin.workspaces.modules.switch', { name: labels.moduleName(module.key) })"
          hide-label
          :loading="busy === module.key"
          :disabled="module.state === 'unavailable' && !module.switched_on"
          :data-testid="`switch-${module.key}`"
          @toggle="(enabled: boolean) => toggle(module, enabled)"
        />
      </li>
    </ul>

    <UiConfirmDialog
      v-model:open="offOpen"
      :title="t('admin.workspaces.modules.off_title', { module: target ? labels.moduleName(target.key) : '', name: isolate(workspace.name) })"
      :message="t('admin.workspaces.modules.off_text')"
      :confirm-label="t('admin.workspaces.modules.off_action')"
      danger
      :pending="turnOff.pending.value"
      :error="turnOff.error.value"
      @confirm="confirmOff"
    />
  </div>
</template>
