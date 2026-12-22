<script setup lang="ts">
// The workspace switcher card of the side navigation: the current workspace with the member's role, and a menu
// of the user's other workspaces (GET /me/workspaces) plus "New workspace". Switching refetches capabilities and
// goes home, since the page that was open may not exist in the other workspace.
const { t } = useI18n()
const localePath = useLocalePath()
const workspaces = useWorkspaces()

const open = ref(false)
const root = ref<HTMLElement | null>(null)
const menuId = useId()

async function choose(id: string): Promise<void> {
  open.value = false
  if (id === workspaces.currentId.value) return
  await workspaces.switchTo(id)
  await navigateTo(localePath('/app'))
}

function onDocumentClick(event: MouseEvent): void {
  if (open.value && root.value && !root.value.contains(event.target as Node)) open.value = false
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key !== 'Escape' || !open.value) return
  open.value = false
  root.value?.querySelector<HTMLElement>('[data-switcher-button]')?.focus()
}

onMounted(() => document.addEventListener('click', onDocumentClick))
onBeforeUnmount(() => document.removeEventListener('click', onDocumentClick))
</script>

<template>
  <div ref="root" class="relative" @keydown="onKeydown">
    <button
      type="button"
      data-switcher-button
      data-testid="workspace-switcher"
      class="flex min-h-[60px] w-full items-center gap-3 rounded-button border border-line bg-ground px-3 py-2 text-start"
      :aria-expanded="open"
      :aria-controls="menuId"
      :aria-label="t('workspaces.switcher_label', { name: workspaces.current.value?.name ?? t('workspaces.none') })"
      @click="open = !open"
    >
      <UiAvatar :name="workspaces.current.value?.name" />
      <span class="min-w-0 flex-1">
        <span class="block truncate text-body font-bold text-ink" data-testid="current-workspace">{{ workspaces.current.value?.name ?? t('workspaces.none') }}</span>
        <span v-if="workspaces.current.value" class="block truncate text-caption text-muted">{{ workspaces.current.value.role.name }}</span>
      </span>
      <UiIcon name="chevron-down" :size="20" class="text-muted transition-transform motion-reduce:transition-none" :class="{ 'rotate-180': open }" />
    </button>

    <div v-show="open" :id="menuId" class="absolute inset-x-0 top-full z-30 mt-2 rounded-button border border-line bg-ground p-2" data-testid="workspace-menu">
      <p class="px-2 py-1 text-caption text-muted">{{ t('workspaces.yours') }}</p>
      <ul>
        <li v-for="workspace in workspaces.list.value" :key="workspace.id">
          <button
            type="button"
            class="flex min-h-11 w-full items-center gap-3 rounded-nav px-2 py-1.5 text-start hover:bg-surface"
            :aria-current="workspace.id === workspaces.currentId.value ? 'true' : undefined"
            :data-workspace-id="workspace.id"
            @click="choose(workspace.id)"
          >
            <UiAvatar :name="workspace.name" size="sm" />
            <span class="min-w-0 flex-1">
              <span class="block truncate text-body font-semibold text-ink">{{ workspace.name }}</span>
              <span class="block truncate text-caption text-muted">{{ t(`workspaces.types.${workspace.type}`) }} · {{ workspace.role.name }}</span>
            </span>
            <UiIcon v-if="workspace.id === workspaces.currentId.value" name="check" :size="20" class="text-primary" />
          </button>
        </li>
      </ul>
      <NuxtLink
        :to="localePath('/app/workspaces/new')"
        class="mt-1 flex min-h-11 items-center gap-3 rounded-nav border-t border-line px-2 pt-1 text-body font-semibold text-primary hover:text-primary-strong"
        data-testid="new-workspace"
        @click="open = false"
      >
        <UiIcon name="plus" :size="20" />
        {{ t('workspaces.new') }}
      </NuxtLink>
    </div>
  </div>
</template>
