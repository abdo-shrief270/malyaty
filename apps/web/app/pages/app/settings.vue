<script setup lang="ts">
// The parent of the settings pages: a second navigation beside the page. Its sections come from the settings
// registry (the shell's own in plugins/shell.ts, a layer's through registerSettingsSections()), each shown only
// to members who hold its permission in capabilities.
const { t } = useI18n()
const nav = useSettingsNav()
const workspaces = useWorkspaces()
</script>

<template>
  <div>
    <UiPageHeader :title="t('settings.title')" />
    <div class="flex flex-col gap-[22px] lg:flex-row lg:items-start">
      <nav class="lg:w-56 lg:shrink-0" :aria-label="t('settings.nav_label')" data-testid="settings-nav">
        <p class="px-3 pb-1 text-caption text-muted">{{ t('settings.groups.account') }}</p>
        <ul class="flex flex-wrap gap-1 lg:flex-col">
          <li v-for="item in nav.account.value" :key="item.key">
            <ShellNavItem :to="item.to" :label="item.label" :data-settings-key="item.key" />
          </li>
        </ul>
        <template v-if="workspaces.current.value && nav.workspace.value.length">
          <p class="px-3 pt-4 pb-1 text-caption break-words text-muted">{{ workspaces.current.value.name }}</p>
          <ul class="flex flex-wrap gap-1 lg:flex-col">
            <li v-for="item in nav.workspace.value" :key="item.key">
              <ShellNavItem :to="item.to" :label="item.label" :data-settings-key="item.key" />
            </li>
          </ul>
        </template>
      </nav>
      <div class="min-w-0 flex-1">
        <NuxtPage />
      </div>
    </div>
  </div>
</template>
